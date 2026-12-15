// ---------------------------------------------------------------
// SYNCHRONISATION CLIENT → API (contrat JSON)
// ---------------------------------------------------------------
//   POST `${sync.url()}index.php?c=sync&action=push`
//   Content-Type: application/json
//   Body  : { <table>: [ <enregistrements audits…>, … ], … }
//          (ne contient QUE sync_status ∈ {pending_insert,pending_update} ;
//          deleted=true = suppression logique à transmettre)
//
//   Réponse 200 (succès) :
//     { ok:true, confirmed: { <table>: [ids…], … } }   // marqués 'synced'
//   Réponse d'échec réseau/serveur :
//     { ok:false, error:"…" }                         // on NE marque RIEN
//
//   GET `${sync.url()}index.php?c=sync&action=pull`
//   Réponse 200 (succès) :
//     { ok:true, data: { <table>: [ <enregistrements serveur…>, … ], … } }
//     Tables de référence : provinces, zones_sante, aires_sante, ess,
//     menaces, piliers, exigences, questions.
//     (pull n'écrase JAMAIS une ligne locale en attente)
//
//   Contract : les enregistrements restent dans IndexedDB ; seul
//   sync_status change. Les suppressions sont TOUJOURS logiques (deleted=true)
//   côté client, l'API les confirme => deleted=false + sync_status='synced'.
//
//   PILOTAGE (deux niveaux) :
//     1. Au lancement/rechargement : PULL UNIQUEMENT, attendu avant que
//        l'interface soit fonctionnelle (voir boot.js#initialPull).
//     2. Ensuite : un cycle push+pull toutes les 120 s (voir startSyncScheduler).
//     Chaque requête est abandonnée après 45 s si la connexion est instable,
//     puis le prochain cycle est reprogrammé 120 s plus tard.
// ---------------------------------------------------------------
import { ref } from 'vue'
import { db, SYNC_ONLY } from './db'
import { t } from './i18n'

// Le lien de synchronisation provient de l'objet `sync` déclaré dans index.html
// (sync.url()) ; repli sur /api/ si absent.
const syncConfig = typeof sync !== 'undefined' ? sync : null

export const syncApiUrl = () => {
  const configured = syncConfig && typeof syncConfig.url === 'function' ? syncConfig.url() : ''
  return configured || '/api/'
}

// Intervalle (ms) entre deux cycles push/pull une fois l'application active ;
// déclaré dans index.html (sync.interval), défaut 120 s.
export const syncInterval = () => (syncConfig && syncConfig.interval) || 120000

// Délai maximum (ms) accordé à UNE requête réseau. Au-delà, on abandonne
// (AbortController) : déclaré dans index.html (sync.timeout), défaut 45 s.
export const syncTimeout = () => (syncConfig && syncConfig.timeout) || 45000

// Jeton de session joint aux routes protégées (sync, export admin). La
// clé est celle de authApi.js ; on la lit directement ici pour éviter un
// import circulaire (authApi importe déjà syncApiUrl/syncTimeout).
const TOKEN_KEY = 'prep-urgences.token'

const authHeaders = (headers = {}) => {
  try {
    const token = localStorage.getItem(TOKEN_KEY)
    if (token) headers.Authorization = `Bearer ${token}`
  } catch { /* stockage indisponible : la requête sera refusée proprement */ }
  return headers
}

// ---------------------------------------------------------------
// REQUÊTES BORNÉES DANS LE TEMPS
// Le timer couvre la totalité de l'échange (connexion + lecture du corps) :
// un serveur qui envoie lentement son JSON ne peut pas bloquer indéfiniment.
// ---------------------------------------------------------------
class SyncTimeoutError extends Error {
    constructor (ms) {
        super(t('errors.syncTimeout', { seconds: Math.round(ms / 1000) }))
        this.name = 'SyncTimeoutError'
        this.timeout = true
    }
}

export const isSyncTimeout = err => err instanceof SyncTimeoutError || err?.timeout === true

const fetchJson = async (url, options = {}, timeoutMs = syncTimeout()) => {
    const controller = new AbortController()
    const timer = setTimeout(() => controller.abort(), timeoutMs)
    try {
        const res = await fetch(url, { ...options, signal: controller.signal })
        if (!res.ok) throw new Error(`HTTP ${res.status} ${res.statusText}`)
        const text = await res.text()
        try { return JSON.parse(text) } catch { throw new Error(t('errors.nonJson')) }
    } catch (err) {
        if (controller.signal.aborted) throw new SyncTimeoutError(timeoutMs)
        throw err
    } finally {
        clearTimeout(timer)
    }
}

// ---------------------------------------------------------------
// DERNIER PUSH RÉUSSI — horodatage UTC (ISO) persisté dans localStorage.
// Mis à jour UNIQUEMENT quand l'API confirme un push ayant réellement
// transmis des données ; un simple contrôle « rien à envoyer » ne compte pas.
// ---------------------------------------------------------------
const LAST_PUSH_KEY = 'prep-urgences.lastSuccessfulPush'

const readLastPush = () => {
    try { return localStorage.getItem(LAST_PUSH_KEY) || null } catch { return null }
}

// Ref réactive : l'horodatage se met à jour dès qu'un push automatique réussit.
export const lastSuccessfulPush = ref(readLastPush())
export const getLastSuccessfulPush = () => lastSuccessfulPush.value

const recordSuccessfulPush = () => {
    const iso = new Date().toISOString()
    lastSuccessfulPush.value = iso
    try { localStorage.setItem(LAST_PUSH_KEY, iso) } catch { /* non bloquant */ }
}

// ---------------------------------------------------------------
// SIGNAL DE RAFAÎCHISSEMENT APRÈS PULL
//   Seuls les écrans qui le consomment (dashboard + liste des
//   évaluations) se rechargent instantanément quand le pull a réellement
//   écrit des lignes en IndexedDB. Les autres pages continuent de lire
//   leurs données au montage (cf. RouterView keyé par route.path).
// ---------------------------------------------------------------
export const dataRevision = ref(0)
export const lastPull = ref({ at: null, applied: {} })

// ---------------------------------------------------------------
// ORDONNANCEUR — cycles push/pull récurrents (niveau 2).
// Le prochain cycle est programmé APRÈS la fin du cycle courant : en cas
// d'échec ou de timeout, on patiente donc bien 120 s avant la tentative
// suivante, conformément au cahier des charges.
// ---------------------------------------------------------------
let schedulerTimer = null
let schedulerActive = false

export const startSyncScheduler = (run, intervalMs = syncInterval()) => {
    if (schedulerActive) return
    schedulerActive = true
    const tick = async () => {
        if (!schedulerActive) return
        try { await run() } catch (err) { console.error('[sync] cycle échoué :', err) }
        if (schedulerActive) schedulerTimer = setTimeout(tick, intervalMs)
    }
    schedulerTimer = setTimeout(tick, intervalMs)
}

export const stopSyncScheduler = () => {
    schedulerActive = false
    if (schedulerTimer) clearTimeout(schedulerTimer)
    schedulerTimer = null
}

// ---------------------------------------------------------------
// PURGE SERVEUR — vidage physique des tables d'évaluation.
// La demande est mémorisée dans localStorage : si l'API est indisponible,
// elle est rejouée au prochain cycle, avant tout push/pull. Le pull est
// suspendu tant que la purge n'a pas abouti, sinon les évaluations encore
// présentes sur le serveur seraient rapatriées localement.
// ---------------------------------------------------------------
const PENDING_PURGE_KEY = 'prep-urgences.pendingPurge'

const readPendingPurge = () => {
  try { return localStorage.getItem(PENDING_PURGE_KEY) || '' } catch { return '' }
}

const writePendingPurge = scope => {
  try {
    if (scope) localStorage.setItem(PENDING_PURGE_KEY, scope)
    else localStorage.removeItem(PENDING_PURGE_KEY)
  } catch { /* stockage indisponible : non bloquant */ }
}

export const purgeServer = async scope => {
  const action = scope === 'base' ? 'purge' : 'purge_evaluations'
  let json
  try {
    json = await fetchJson(`${syncApiUrl()}index.php?c=admin&action=${action}`, {
      method: 'POST',
      headers: authHeaders({ Accept: 'application/json' })
    })
  } catch (err) {
    return { ok: false, error: err.message }
  }
  if (!json || json.ok !== true) return { ok: false, error: json?.error || t('errors.purgeRefused') }
  return { ok: true, purged: json.purged || {} }
}

export const flushPendingPurge = async () => {
  const scope = readPendingPurge()
  if (!scope) return { ok: true, skipped: true }
  const result = await purgeServer(scope)
  if (result.ok) writePendingPurge('')
  return { ...result, scope }
}

export const requestServerPurge = async scope => {
  writePendingPurge(scope)
  return flushPendingPurge()
}

// Tables auditées transmises au serveur (push) et surveillées pour l'état d'attente.
export const AUDIT_TABLES = [
  'provinces', 'zones_sante', 'aires_sante', 'ess',
  'menaces', 'piliers', 'exigences', 'questions', 'evaluations',
  'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions'
]

// Tables rapatriées depuis le serveur (pull) : les référentiels + les évaluations
// pour permettre la synchronisation entre différents terminaux/navigateurs.
// Ordre : parents avant enfants (hiérarchie sanitaire puis référentiel puis évaluations).
export const REFERENCE_PULL = ['provinces', 'zones_sante', 'aires_sante', 'ess', 'menaces', 'piliers', 'exigences', 'questions', 'evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions']

// Tables à NE PAS rapatrier tant qu'une purge serveur est en attente : les
// réimporter annulerait la suppression demandée. Le reste continue de se
// synchroniser normalement (contrairement à l'ancien blocage total).
export const purgeExcludedTables = scope => {
  if (scope === 'base') return new Set(REFERENCE_PULL)
  if (scope === 'evaluations') return new Set(['evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions'])
  return new Set()
}

// Collecte TOUT ce qui est à transmettre, table par table.
export const collectPending = async () => {
  const payload = {}
  for (const name of AUDIT_TABLES) {
    const rows = await db.table(name)
      .filter(r => r.sync_status === 'pending_insert' || r.sync_status === 'pending_update')
      .toArray()
    if (rows.length) payload[name] = rows
  }
  return payload
}

// Après confirmation API : marque les IDs comme synchronisés.
// On NE touche JAMAIS à `deleted` : une tombstone confirmée par le serveur doit
// rester supprimée en local (sinon elle réapparaîtrait dans les listes).
// On NE touche PAS non plus à `update_at` (marqueur SYNC_ONLY) : sinon la
// ligne locale devenait plus récente que la ligne serveur et le pull suivant
// la réécrivait, en boucle.
// `sentRows` = lignes réellement envoyées : si une ligne a été modifiée
// pendant l'aller-retour HTTP (update_at différent), on ne la marque pas
// « synced » — sa modification serait sinon perdue (jamais repoussée).
export const markSynced = async (table, ids, sentRows = []) => {
  if (!ids || !ids.length) return
  const sentById = new Map(sentRows.map(row => [String(row.id), row]))
  const current = await db.table(table).bulkGet(ids.map(String))
  const changes = []
  current.forEach(row => {
    if (!row) return
    const sent = sentById.get(String(row.id))
    if (sent && String(row.update_at ?? '') !== String(sent.update_at ?? '')) return
    changes.push({ key: row.id, changes: { sync_status: 'synced', [SYNC_ONLY]: true } })
  })
  if (changes.length) await db.table(table).bulkUpdate(changes)
}

// Découpage des envois : un push complet pèserait ~9 Mo (22 865 ESS + aires
// + exigences). Un seul POST dépasserait le post_max_size PHP (souvent 8 Mo)
// et le timeout de 45 s. On envoie donc des lots de 500 lignes MAX ou 512 Ko
// MAX, chacun avec son propre délai d'attente et sa propre confirmation.
const PUSH_MAX_ROWS = 500
const PUSH_MAX_BYTES = 512 * 1024

const splitRows = rows => {
  const chunks = []
  let current = []
  let bytes = 0
  for (const row of rows) {
    const size = JSON.stringify(row).length
    if (current.length && (bytes + size > PUSH_MAX_BYTES || current.length >= PUSH_MAX_ROWS)) {
      chunks.push(current)
      current = []
      bytes = 0
    }
    current.push(row)
    bytes += size
  }
  if (current.length) chunks.push(current)
  return chunks
}

// Envoie les attentes PAR LOTS et retourne { ok, sent, error?, timeout?, unconfirmed? }.
// `sent` garde la forme { count, <table>: [ids…] } attendue par Remote.vue.
export const push = async () => {
  const payload = await collectPending()
  const hasData = Object.values(payload).some(list => list.length)
  if (!hasData) return { ok: true, sent: 0 }

  const url = `${syncApiUrl()}index.php?c=sync&action=push`
  const confirmed = {}
  let count = 0

  for (const name of Object.keys(payload)) {
    for (const rows of splitRows(payload[name])) {
      let json
      try {
        json = await fetchJson(url, {
          method: 'POST',
          headers: authHeaders({ 'Content-Type': 'application/json', 'Accept': 'application/json' }),
          body: JSON.stringify({ [name]: rows })
        })
      } catch (err) {
        return { ok: false, sent: { count, ...confirmed }, timeout: isSyncTimeout(err), error: err.message }
      }
      if (!json || json.ok !== true) {
        return { ok: false, sent: { count, ...confirmed }, error: json?.error || t('errors.packageRefused') }
      }

      // Chaque lot confirmé est une réussite : on mémorise l'horodatage et on
      // marque ses lignes immédiatement, même si un lot suivant échoue.
      recordSuccessfulPush()
      const ids = Array.isArray(json.confirmed?.[name]) ? json.confirmed[name] : []
      if (ids.length) {
        confirmed[name] = [...(confirmed[name] || []), ...ids]
        await markSynced(name, ids, rows)
      }
      count += rows.length
    }
  }

  const confirmedCount = Object.values(confirmed).reduce((n, ids) => n + ids.length, 0)
  // Un écart signifie que le serveur a écarté des lignes (id manquant, INSERT
  // refusé) : on le signale au lieu de laisser la synchro paraître réussie.
  const result = { ok: true, sent: { count, ...confirmed } }
  if (confirmedCount < count) result.unconfirmed = count - confirmedCount
  return result
}

// Déclenche une synchronisation ponctuelle ; relève silencieusement les erreurs
// (appelé par exemple au montage de l'application / à la perte du focus).
// `pushPending` est le push immédiat SANS verrou : il ne doit être appelé que
// depuis l'intérieur d'un `withSyncLock` (sinon interblocage).
let pushInProgress = null

const pushOnce = () => {
  if (pushInProgress) return pushInProgress
  pushInProgress = push()
    .catch(err => ({ ok: false, sent: 0, error: String(err) }))
    .finally(() => { pushInProgress = null })
  return pushInProgress
}

export const pushPending = pushOnce

// Sérialise une opération destructive (purge, suppression locale) avec la
// synchronisation d'arrière-plan : on attend le cycle en cours, puis on bloque
// les suivants jusqu'à la fin de l'opération. Sans cela, un push/pull lancé
// avant la suppression pouvait réécrire les lignes ou les rapatrier.
let syncLock = Promise.resolve()

export const withSyncLock = task => {
  const run = syncLock.then(() => task())
  syncLock = run.then(() => {}, () => {})
  return run
}

// Push ponctuel sérialisé avec le cycle complet. À utiliser DEPUIS L'EXTÉRIEUR
// du verrou (sauvegarde d'une évaluation par exemple) : un push ne peut ainsi
// pas chevaucher le pull de la synchronisation d'arrière-plan.
let syncNowInFlight = null

export const syncNow = () => {
  if (syncNowInFlight) return syncNowInFlight
  syncNowInFlight = withSyncLock(pushOnce)
    .catch(err => ({ ok: false, sent: 0, error: String(err) }))
    .finally(() => { syncNowInFlight = null })
  return syncNowInFlight
}

// ---------------------------------------------------------------
// PULL — réception des nouvelles données des tables de référence.
// ---------------------------------------------------------------
//   GET sync/action=pull → { ok:true, data: { <table>: [rows…], … } }
//
//   Règles de fusion :
//     - tables de référence + évaluations sont rapatriées pour synchronisation multi-terminal ;
//     - une tombstone serveur (deleted=true) fait foi, y compris sur une ligne
//       locale en attente : une suppression distante ne doit jamais être
//       « ressuscitée » par un push local ;
//     - une ligne locale en attente (pending_insert/pending_update) n'est
//       JAMAIS écrasée par une ligne serveur vivante : elle sera prioritaire
//       au prochain push ;
//     - si la ligne n'existe pas localement -> on importe depuis le serveur en 'synced' ;
//     - si update_at serveur >= local -> le serveur fait foi ;
//     - si la ligne locale est plus récente et diffère, elle est reprogrammée
//       en pending_update pour être (re)poussée (pas d'écrasement par une
//       version serveur plus ancienne) ;
//     - `update_at` et `create_at` serveur sont CONSERVÉS (pas de réécriture
//       locale) : sans cela chaque pull réécrivait toutes les lignes.
// ---------------------------------------------------------------
const AUDIT_FIELDS = new Set(['create_at', 'update_at', 'sync_date', 'sync_status', 'deleted'])

const numeric = value => {
  if (typeof value === 'number') return value
  if (typeof value === 'string' && value.trim() !== '') {
    const n = Number(value)
    return Number.isNaN(n) ? null : n
  }
  return null
}

const sameScalar = (a, b) => {
  if (a === b) return true
  if (a == null && b == null) return true
  if (a == null || b == null) return false
  const na = numeric(a)
  const nb = numeric(b)
  if (na !== null && nb !== null) return na === nb
  return String(a) === String(b)
}

// `deleted` peut arriver en booléen (IndexedDB) ou en 0/1 (MySQL).
const isDeleted = value => value === true || value === 1 || value === '1' || value === 'true'

// Compare les données métier uniquement (les champs d'audit et l'ordre des
// colonnes ne doivent pas déclencher de réécriture).
const sameBusinessData = (a, b) => {
  const keys = new Set([...Object.keys(a || {}), ...Object.keys(b || {})])
  for (const key of keys) {
    if (AUDIT_FIELDS.has(key)) continue
    if (!sameScalar(a?.[key], b?.[key])) return false
  }
  return true
}

// Horodatages comparables : MySQL renvoie parfois '2026-11-18 12:00:00'
// (espace, sans Z) alors que le client écrit '…T12:00:00Z'. Une comparaison
// de chaînes déclarerait alors la ligne locale toujours plus récente et la
// remettrait en attente à chaque pull (boucle de repush infinie).
const timestampValue = value => {
  if (value == null || value === '') return 0
  let text = String(value).trim().replace(' ', 'T')
  if (!/(?:Z|[+-]\d{2}:?\d{2})$/i.test(text)) text += 'Z'
  const time = Date.parse(text)
  return Number.isNaN(time) ? 0 : time
}

// `excludeTables` : tables laissées de côté tant qu'une purge serveur est en
// attente (voir purgeExcludedTables). Le pull des autres tables continue.
export const pull = async ({ excludeTables } = {}) => {
  const url = `${syncApiUrl()}index.php?c=sync&action=pull`
  let json
  try {
    json = await fetchJson(url, { headers: authHeaders({ 'Accept': 'application/json' }), cache: 'no-store' })
  } catch (err) {
    return { ok: false, timeout: isSyncTimeout(err), error: err.message }
  }
  if (!json || json.ok !== true) return { ok: false, error: json?.error || t('errors.pullRefused') }

  const excluded = excludeTables || new Set()
  const applied = {}
  for (const table of REFERENCE_PULL) {
    if (excluded.has(table)) { applied[table] = 0; continue }
    const rows = (json.data && json.data[table]) || []
    if (!Array.isArray(rows)) {
      console.warn(`[sync] pull : table « ${table} » absente ou invalide dans la réponse`)
      applied[table] = 0
      continue
    }

    const pendingRows = await db.table(table)
      .filter(r => r.sync_status === 'pending_insert' || r.sync_status === 'pending_update')
      .toArray()
    const pending = new Set(pendingRows.map(r => String(r.id)))

    const serverRows = rows.filter(row => row && row.id != null)
    const keys = serverRows.map(row => String(row.id))
    const locals = keys.length ? await db.table(table).bulkGet(keys) : []
    const localById = new Map(keys.map((key, index) => [key, locals[index]]))

    const writes = []
    const repush = []

    for (const row of serverRows) {
      const key = String(row.id)
      const local = localById.get(key)
      const serverDeleted = isDeleted(row.deleted)
      const localDeleted = isDeleted(local?.deleted)
      const payload = { ...row, sync_status: 'synced', deleted: serverDeleted }

      // Tombstone serveur : prioritaire, même sur une modification locale.
      if (serverDeleted && !localDeleted) {
        writes.push(payload)
        continue
      }

      // Ligne locale en attente : le serveur (vivant) ne l'écrase pas.
      if (pending.has(key)) continue

      if (!local) {
        writes.push(payload)
        continue
      }

      const dataChanged = !sameBusinessData(row, local)
      const deletedChanged = serverDeleted !== localDeleted
      if (!dataChanged && !deletedChanged) continue

      const serverUpdateAt = timestampValue(row.update_at)
      const localUpdateAt = timestampValue(local.update_at)

      // Serveur plus récent (ou horodatages absents/égaux) : il fait foi.
      if (serverUpdateAt >= localUpdateAt) {
        writes.push(payload)
        continue
      }

      // Local plus récent : ne pas l'écraser par une version serveur plus
      // ancienne ; on le reprogramme pour qu'il soit poussé.
      repush.push(key)
    }

    if (writes.length) await db.table(table).bulkPut(writes)
    if (repush.length) {
      await db.table(table).bulkUpdate(repush.map(key => ({
        key,
        changes: { sync_status: 'pending_update', [SYNC_ONLY]: true }
      })))
    }
    applied[table] = writes.length
  }

  // Un pull sans aucune écriture ne doit pas provoquer de rechargement.
  if (Object.values(applied).some(count => count > 0)) {
    dataRevision.value++
    lastPull.value = { at: new Date().toISOString(), applied: { ...applied } }
  }

  return { ok: true, applied }
}
