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
//     menaces, piliers, exigences.
//     (pull n'écrase JAMAIS une ligne locale en attente)
//
//   Contract : les enregistrements restent dans IndexedDB ; seul
//   sync_status change. Les suppressions sont TOUJOURS logiques (deleted=true)
//   côté client, l'API les confirme => deleted=false + sync_status='synced'.
// ---------------------------------------------------------------
import { db, SYNC_ONLY } from './db'

// Le lien de synchronisation provient de l'objet `sync` déclaré dans index.html
// (sync.url()) ; repli sur /api/ si absent.
const syncConfig = typeof sync !== 'undefined' ? sync : null

export const syncApiUrl = () => {
  const configured = syncConfig && typeof syncConfig.url === 'function' ? syncConfig.url() : ''
  return configured || '/api/'
}

// Intervalle (ms) de synchronisation en arrière-plan ; déclaré dans index.html
// (sync.interval), défaut 30 s.
export const syncInterval = () => (syncConfig && syncConfig.interval) || 30000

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
  let res
  try {
    res = await fetch(`${syncApiUrl()}index.php?c=admin&action=${action}`, {
      method: 'POST',
      headers: { Accept: 'application/json' }
    })
  } catch (err) {
    return { ok: false, error: `réseau indisponible : ${err}` }
  }
  if (!res.ok) return { ok: false, error: `HTTP ${res.status} ${res.statusText}` }

  const text = await res.text()
  let json
  try { json = JSON.parse(text) } catch {
    return { ok: false, error: 'réponse non-JSON (dossier /api/ non déployé ?)' }
  }
  if (!json || json.ok !== true) return { ok: false, error: json?.error || 'purge serveur refusée' }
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
  'menaces', 'piliers', 'exigences', 'evaluations',
  'evaluation_piliers', 'evaluation_exigences'
]

// Tables rapatriées depuis le serveur (pull) : les référentiels + les évaluations
// pour permettre la synchronisation entre différents terminaux/navigateurs.
// Ordre : parents avant enfants (hiérarchie sanitaire puis référentiel puis évaluations).
export const REFERENCE_PULL = ['provinces', 'zones_sante', 'aires_sante', 'ess', 'menaces', 'piliers', 'exigences', 'evaluations', 'evaluation_piliers', 'evaluation_exigences']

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

// Envoie le paquet complet vers l'API. Retourne { ok, error?, confirmed? }.
export const push = async () => {
  const payload = await collectPending()
  const hasData = Object.values(payload).some(list => list.length)
  if (!hasData) return { ok: true, sent: 0 }

  const url = `${syncApiUrl()}index.php?c=sync&action=push`
  let res
  try {
    res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
      body: JSON.stringify(payload)
    })
  } catch (err) {
    return { ok: false, sent: 0, error: `réseau indisponible : ${err}` }
  }
  if (!res.ok) return { ok: false, sent: 0, error: `HTTP ${res.status} ${res.statusText}` }

  let json
  try { json = await res.json() } catch { return { ok: false, sent: 0, error: 'réponse hors contrat (non-JSON)' } }
  if (!json || json.ok !== true) return { ok: false, sent: 0, error: json?.error || 'l\u2019API a refusé le paquet' }

  const confirmed = json.confirmed || {}
  for (const name of Object.keys(payload)) {
    const ids = confirmed[name]
    if (Array.isArray(ids) && ids.length) await markSynced(name, ids, payload[name])
  }

  return { ok: true, sent: { count: Object.values(payload).reduce((n, l) => n + l.length, 0), ...confirmed } }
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

export const pull = async () => {
  const url = `${syncApiUrl()}index.php?c=sync&action=pull`
  let res
  try {
    res = await fetch(url, { headers: { 'Accept': 'application/json' }, cache: 'no-store' })
  } catch (err) {
    return { ok: false, error: `réseau indisponible : ${err}` }
  }
  if (!res.ok) return { ok: false, error: `HTTP ${res.status} ${res.statusText}` }

  let json
  try { json = await res.json() } catch { return { ok: false, error: 'réponse hors contrat (non-JSON)' } }
  if (!json || json.ok !== true) return { ok: false, error: json?.error || 'l\u2019API a refusé le pull' }

  const applied = {}
  for (const table of REFERENCE_PULL) {
    const rows = (json.data && json.data[table]) || []
    if (!Array.isArray(rows)) { applied[table] = 0; continue }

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

      const serverUpdateAt = String(row.update_at ?? '')
      const localUpdateAt = String(local.update_at ?? '')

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

  return { ok: true, applied }
}
