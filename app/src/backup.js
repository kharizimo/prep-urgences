// ---------------------------------------------------------------
// SAUVEGARDE / RESTAURATION JSON — export et import de IndexedDB.
// ---------------------------------------------------------------
//  L'export existe déjà côté page « Remote » ; ce module mutualise les
//  deux sens (téléchargement + réintégration) pour que la page reste
//  mince et que la logique soit testable et réutilisable.
//
//  FORMAT DU FICHIER
//    {
//      format: 'prep-urgences-backup',   // permet de rejeter un JSON étranger
//      version: 1,
//      exportedAt: '2026-09-28T…Z',      // horodatage ISO complet
//      tables: { 'evaluations': [ … ], 'evaluation_piliers': [ … ], … }
//    }
//
//  Les fichiers produits avant l'introduction de `format` (page Remote)
//  contiennent `{ exportedAt, origine, local }` : ils restent acceptés.
//
//  CONTRAT D'AUDIT — la restauration ne doit ni réécrire l'historique
//  ni déclencher une suppression côté serveur :
//    * `create_at` / `update_at` du fichier sont restaurés tels quels ;
//    * les lignes en attente locale ne sont JAMAIS écrasées par un import
//      (même règle que `pull`, voir src/sync.js) ;
//    * les tombstones (`deleted: true`) sont ignorées par défaut ;
//    * le `sync_status` final est choisi explicitement par l'appelant
//      ('synced' = copie locale, 'pending_update' = à republier).
//
//  Les hooks d'audit de src/db.js réécrivent `update_at` et `sync_status`
//  à l'écriture ; on les corrime donc en deux passes, comme le fait
//  déjà `pull()` (voir src/sync.js).
// ---------------------------------------------------------------
import { db, ensureAiresLoaded, ensureEssLoaded } from './db'
import { AUDIT_TABLES } from './sync'
import { nowUTCISO } from './datetime'
import { t } from './i18n'

export const BACKUP_FORMAT = 'prep-urgences-backup'
export const BACKUP_VERSION = 1

// Ordre d'écriture = ordre de dépendance (parents avant enfants).
// AUDIT_TABLES est déjà dans cet ordre ; on le fige ici pour qu'un
// ajout ultérieur côté synchronisation ne casse pas l'import.
export const BACKUP_TABLES = [...AUDIT_TABLES]

// Table volumineuse : 22 865 ess / ~553 KB. La hiérarchie sanitaire
// (provinces, zones_sante, aires_sante) est réinjectée au démarrage
// quand les tables sont vides (loadSeedCore / loadSeedDetails, voir src/db.js). La
// table "ess" — la plus lourde — est donc exclue des sauvegardes par
// défaut (elle a déjà un export dédié "ess + référentiel").
export const HEAVY_TABLES = ['ess']

// Clés étrangères : [table, champ, table parente]
// (ordre = parents avant enfants).
export const FOREIGN_KEYS = [
  ['zones_sante', 'province_id', 'provinces'],
  ['aires_sante', 'province_id', 'provinces'],
  ['aires_sante', 'zone_sante_id', 'zones_sante'],
  ['ess', 'province_id', 'provinces'],
  ['ess', 'zone_sante_id', 'zones_sante'],
  ['ess', 'aire_sante_id', 'aires_sante'],
  ['piliers', 'menace_id', 'menaces'],
  ['exigences', 'pilier_id', 'piliers'],
  ['questions', 'exigence_id', 'exigences'],
  ['evaluation_piliers', 'evaluation_id', 'evaluations'],
  ['evaluation_exigences', 'evaluation_pilier_id', 'evaluation_piliers'],
  ['evaluation_questions', 'exigence_id', 'evaluation_exigences']
]

const isTable = name => BACKUP_TABLES.includes(name)

// ---------------------------------------------------------------
// EXPORT
// ---------------------------------------------------------------

// `tables` : liste de tables à inclure (défaut = tout sauf les tables lourdes).
export const buildBackup = async (tables = BACKUP_TABLES.filter(t => !HEAVY_TABLES.includes(t))) => {
  const wanted = tables.filter(isTable)
  if (wanted.includes('aires_sante')) await ensureAiresLoaded()
  if (wanted.includes('ess')) await ensureEssLoaded()
  const payload = {}
  for (const name of wanted) {
    const rows = await db.table(name).toArray()
    if (rows.length) payload[name] = rows
  }
  return { format: BACKUP_FORMAT, version: BACKUP_VERSION, exportedAt: nowUTCISO(), tables: payload }
}

export const backupCounts = tables => Object.fromEntries(
  Object.entries(tables).map(([name, rows]) => [name, Array.isArray(rows) ? rows.length : 0])
)

export const backupTotal = tables => Object.values(tables)
  .reduce((n, rows) => n + (Array.isArray(rows) ? rows.length : 0), 0)

// Téléchargement : le blob est ancré dans le document puis libéré sur
// le tick suivant — un revokeObjectURL immédiat peut annuler le
// téléchargement selon les navigateurs.
export const downloadJson = (filename, payload) => {
  const blob = new Blob([JSON.stringify(payload, null, 2)], { type: 'application/json' })
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.rel = 'noopener'
  document.body.appendChild(a)
  a.click()
  a.remove()
  setTimeout(() => URL.revokeObjectURL(url), 1000)
}

// ---------------------------------------------------------------
// LECTURE
// ---------------------------------------------------------------

export const readBackupFile = file =>
  new Promise((resolve, reject) => {
    if (!file) return reject(new Error(t('errors.noFile')))
    if (file.size > 200 * 1024 * 1024) return reject(new Error(t('errors.fileTooLarge')))
    const reader = new FileReader()
    reader.onerror = () => reject(reader.error || new Error(t('errors.readImpossible')))
    reader.onload = () => {
      try { resolve(JSON.parse(String(reader.result))) }
      catch { reject(new Error(t('errors.invalidJson'))) }
    }
    reader.readAsText(file)
  })

// Accepte : le format courant ({format, tables}), les anciens fichiers
// « Remote » ({local} ou {serveur}) et un simple {table: [rows]}.
export const normalizeBackup = payload => {
  if (!payload || typeof payload !== 'object') return { ok: false, error: t('errors.jsonObjectExpected') }

  if (payload.format && payload.format !== BACKUP_FORMAT) {
    return { ok: false, error: t('errors.unknownFormat', { format: payload.format }) }
  }
  if (payload.version != null && Number(payload.version) > BACKUP_VERSION) {
    return {
      ok: false,
      error: t('errors.versionMismatch', { file: payload.version, app: BACKUP_VERSION })
    }
  }

  let source = null
  let tables = null
  if (payload.tables && typeof payload.tables === 'object') {
    tables = payload.tables
    source = 'tables'
  } else if (payload.local && typeof payload.local === 'object') {
    tables = payload.local
    source = 'local'
  } else if (payload.serveur && typeof payload.serveur === 'object') {
    tables = payload.serveur
    source = 'serveur'
  } else {
    tables = payload
    source = 'brut'
  }

  const rows = {}
  const unknown = []
  for (const [name, list] of Object.entries(tables)) {
    if (!isTable(name)) {
      if (name !== 'format' && name !== 'version' && name !== 'exportedAt' && name !== 'origine') {
        unknown.push(name)
      }
      continue
    }
    rows[name] = Array.isArray(list) ? list.filter(r => r && typeof r === 'object' && r.id != null) : []
  }

  if (!Object.keys(rows).length) {
    return { ok: false, error: t('errors.noTable') }
  }
  if (unknown.length) {
    return {
      ok: false,
      error: t('errors.unknownTables', { tables: unknown.join(', ') })
    }
  }
  return { ok: true, source, exportedAt: payload.exportedAt || null, tables: rows }
}

// ---------------------------------------------------------------
// CONTRÔLE AVANT ÉCRITURE — rien n'est écrit tant que ce rapport
// n'a pas été validé par l'appelant.
// ---------------------------------------------------------------
export const inspectBackup = ({ tables }) => {
  const present = BACKUP_TABLES.filter(name => tables[name]?.length)
  const orphans = []
  for (const [table, field, parent] of FOREIGN_KEYS) {
    const rows = tables[table]
    if (!rows?.length) continue
    const parents = new Set((tables[parent] || []).map(r => String(r.id)))
    // Une ligne déjà présente en base n'est pas « orpheline » : son parent
    // peut être présent localement sans figurer dans le fichier.
    for (const row of rows) {
      if (row[field] == null) continue
      if (parents.has(String(row[field]))) continue
      orphans.push({ table, field, value: String(row[field]) })
    }
  }

  const withoutId = BACKUP_TABLES
    .filter(name => tables[name]?.length)
    .map(name => `${name}:${tables[name].filter(r => r.id == null).length}`)
    .filter(entry => !entry.endsWith(':0'))

  const tombstones = BACKUP_TABLES
    .filter(name => tables[name]?.some(r => r.deleted === true))
    .map(name => `${name}:${tables[name].filter(r => r.deleted === true).length}`)

  return {
    tables: backupCounts(tables),
    present,
    total: backupTotal(tables),
    orphans,
    // Trop volumineux pour un contrôle ligne à ligne : on se limite à un
    // échantillon pour ne pas bloquer l'interface sur la table « ess ».
    orphansTruncated: orphans.length > 200,
    orphansSample: orphans.slice(0, 20),
    withoutId,
    tombstones
  }
}

// ---------------------------------------------------------------
// IMPORT — fusion par clé primaire (upsert), atomique.
//   tables     : tables à importer (défaut = celles présentes)
//   propagate  : true  -> 'pending_update' (republié au prochain push)
//                false -> 'synced' (reste purely local)
//   skipDeleted: true  -> ignore les tombstones (défaut, sûr)
// ---------------------------------------------------------------
export const importBackup = async ({ tables }, { tables: wanted, propagate = false, skipDeleted = true } = {}) => {
  const order = (wanted?.length ? wanted : Object.keys(tables))
    .filter(name => isTable(name) && tables[name]?.length)
  if (!order.length) return { ok: false, error: t('errors.noTableImport') }

  const syncStatus = propagate ? 'pending_update' : 'synced'
  const applied = {}
  const skipped = {}
  let orphansSkipped = 0

  await db.transaction('rw', order.map(name => db.table(name)), async () => {
    for (const name of order) {
      // Lignes locales en attente : jamais écrasées (priorité au push).
      const pending = new Set((await db.table(name)
        .filter(r => r.sync_status === 'pending_insert' || r.sync_status === 'pending_update')
        .toArray()).map(r => String(r.id)))

      // Parents disponibles = ceux du fichier + ceux déjà en base.
      let parents = null
      const fk = FOREIGN_KEYS.find(([table]) => table === name)
      if (fk) {
        const [, field, parentTable] = fk
        const local = await db.table(parentTable).toCollection().primaryKeys()
        parents = new Set([...local, ...(tables[parentTable] || []).map(r => String(r.id))].map(String))
      }

      let rows = tables[name].filter(r => r.id != null)
      if (skipDeleted) rows = rows.filter(r => r.deleted !== true)
      const dropped = tables[name].length - rows.length

      if (fk && parents) {
        const [, field] = fk
        const before = rows.length
        rows = rows.filter(r => r[field] == null || parents.has(String(r[field])))
        orphansSkipped += before - rows.length
      }

      const writable = rows.filter(r => !pending.has(String(r.id)))
      if (dropped) skipped[name] = dropped
      if (!writable.length) { applied[name] = 0; continue }

      // Le hook 'creating' de src/db.js mute l'objet qu'on lui passe
      // (obj.update_at = nowUTC()) : on relève l'horodatage d'origine AVANT
      // l'écriture, sinon la passe 2 relirait la valeur déjà écrasée.
      const originalUpdateAt = new Map(writable.map(row => [
        row.id,
        row.update_at || row.create_at || nowUTCISO()
      ]))

      // Passe 1 : le hook 'creating' conserve create_at (??=) mais force
      // update_at et sync_status. On écrit des clones pour ne pas muter
      // l'objet du fichier. NB : on retire sync_status du clone — sinon,
      // avec le hook "statut explicite respecté" (src/db.js), pas 1 poserait
      // directement le statut du fichier et Dexie (bulkUpdate) écarterait ce
      // champ "inchangé" de la passe 2, ce qui laisserait l'audit repasser
      // la ligne en 'pending_update'. La passe 1 pose donc 'pending_insert'
      // (défaut du hook) et la passe 2 impose le statut voulu.
      await db.table(name).bulkPut(writable.map(({ sync_status, ...row }) => ({ ...row })))

      // Passe 2 : on restitue update_at et on impose le sync_status voulu
      // (le hook 'updating' respecte un champ fourni explicitement).
      await db.table(name).bulkUpdate(writable.map(row => ({
        key: row.id,
        changes: {
          update_at: originalUpdateAt.get(row.id),
          sync_status: syncStatus,
          deleted: false
        }
      })))

      applied[name] = writable.length
    }
  })

  return { ok: true, applied, skipped, orphansSkipped, syncStatus }
}
