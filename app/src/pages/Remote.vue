<script setup>
import { ref, onBeforeUnmount } from 'vue'
import { db, nowUTC } from '../db'
import { pushPending, syncApiUrl, withSyncLock, purgeServer, requestServerPurge } from '../sync'
import { getToken } from '../authApi'
import { localFileStamp } from '../datetime'
import { t } from '../i18n'
import {
  BACKUP_TABLES, HEAVY_TABLES, backupTotal, buildBackup, downloadJson,
  importBackup, inspectBackup, normalizeBackup, readBackupFile
} from '../backup'

const ALL_TABLES = BACKUP_TABLES
// « ess » pèse ~5,4 Mo : la sauvegarde de base l'exclut, l'export complet l'inclut.
const BASE_TABLES = BACKUP_TABLES.filter(name => !HEAVY_TABLES.includes(name))
const EVAL_TABLES = ['evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions']

const propagate = ref(false) // case « répercussion au serveur »
const busy = ref(false)
const result = ref(null) // { type, message } ou { type, message, details }
const resultOk = ref(null)

// Modal suppression évaluations
const showEvalDeleteModal = ref(false)
const evalDeleteToServer = ref(true) // true = répercuter au serveur (par défaut), false = uniquement local

const isMounted = ref(true)
onBeforeUnmount(() => {
  isMounted.value = false
  showEvalDeleteModal.value = false
})

// --- import ---
const fileInput = ref(null)
const includeEss = ref(false)         // la table « ess » pese ~5,4 Mo
const importPropagate = ref(false)    // true -> republie au serveur
const pending = ref(null)             // sauvegarde analysée, en attente de confirmation
const report = ref(null)

const adminUrl = action => `${syncApiUrl()}index.php?c=admin&action=${action}`

const fileStamp = () => localFileStamp().replace(/[:]/g, '-')

const showResult = (ok, message, details) => {
  if (!isMounted.value) return
  result.value = { message, details }
  resultOk.value = ok
}

// ---- Export local (+ répercussion serveur si la case est cochée) ----
const exportLocal = async (tables, label) => {
  // buildBackup est le point d'entrée unique : même format, et les tables
  // vides sont omises pour ne pas gonfler le fichier.
  const backup = await buildBackup(tables)
  const payload = { ...backup, origine: propagate.value ? 'local+serveur' : 'local' }
  if (propagate.value) {
    const action = label === 'evaluations' ? 'export_evaluations' : 'export'
    const headers = { Accept: 'application/json' }
    const token = getToken()
    if (token) headers.Authorization = `Bearer ${token}`
    const res = await fetch(adminUrl(action), { headers })
    if (!res.ok) throw new Error(`serveur ${res.status} ${res.statusText}`)
    const json = await res.json()
    if (!json.ok) throw new Error(json.error || t('errors.exportRefused'))
    payload.serveur = json.data
  }
  downloadJson(`prep-urgences-${label}-${fileStamp()}.json`, payload)
  return backupTotal(backup.tables)
}

const doExport = async (label, evalsOnly) => {
  if (busy.value) return
  busy.value = true
  try {
    const tables = evalsOnly ? EVAL_TABLES : BASE_TABLES
    const n = await exportLocal(tables, label)
    showResult(true, t('remote.exportSuccess', {
      label: evalsOnly ? t('remote.labelEvaluations') : t('remote.labelBase'),
      count: n
    }))
  } catch (e) {
    showResult(false, t('remote.exportFailed', { message: e.message }))
  } finally { busy.value = false }
}

// ---- Import d'un fichier JSON dans la base locale (IndexedDB) ----
const doExportWithEss = async () => {
  if (busy.value) return
  busy.value = true
  try {
    const payload = await buildBackup(ALL_TABLES)
    downloadJson(`prep-urgences-base-ess-${fileStamp()}.json`, payload)
    showResult(true, t('remote.exportFullSuccess', { count: backupTotal(payload.tables) }))
  } catch (e) {
    showResult(false, t('remote.exportFailed', { message: e.message }))
  } finally { busy.value = false }
}

// 1) Lecture + contrôle du fichier : rien n'est écrit à ce stade.
const onFileChosen = async event => {
  const file = event.target.files?.[0]
  event.target.value = ''          // permet de re-sélectionner le même fichier
  pending.value = null
  report.value = null
  if (!file) return

  busy.value = true
  try {
    const raw = await readBackupFile(file)
    const normalized = normalizeBackup(raw)
    if (!normalized.ok) throw new Error(normalized.error)

    pending.value = normalized
    report.value = inspectBackup(normalized)

    const r = report.value
    const details = [
      t('remote.analysisDetailsSource', { source: normalized.source }),
      t('remote.analysisDetailsExported', { date: normalized.exportedAt || t('remote.unknown') }),
      '',
      ...Object.entries(r.tables).map(([name, n]) => `  ${name} : ${n}`)
    ].join('\n')
    showResult(true, t('remote.analysisSuccess', { count: r.total, tables: r.present.length }), details)
  } catch (e) {
    showResult(false, t('remote.fileRejected', { message: e.message }))
  } finally { busy.value = false }
}

// 2) Confirmation puis écriture.
const confirmImport = async () => {
  if (busy.value || !pending.value) return
  const r = report.value
  if (!r?.total) { showResult(false, t('remote.noneToImport')); return }

  const extras = []
  if (r.orphans.length) extras.push(t('remote.orphansDiscarded', { count: r.orphans.length }))
  if (r.tombstones.length) extras.push(t('remote.tombstonesIgnored', { list: r.tombstones.join(', ') }))
  const msg = t('remote.restoreConfirm', {
    count: r.total,
    extras: [
      extras.length ? extras.join(' — ') : '',
      importPropagate.value ? t('remote.restorePropagate') : t('remote.restoreLocal')
    ].filter(Boolean).join('\n')
  })
  if (!confirm(msg)) return

  busy.value = true
  try {
    const wanted = r.present.filter(name => name !== 'ess' || includeEss.value)
    const res = await importBackup(pending.value, {
      tables: wanted,
      propagate: importPropagate.value
    })
    if (!res.ok) throw new Error(res.error)

    const applied = Object.entries(res.applied).map(([name, n]) => `  ${name} : ${n}`).join('\n')
    const skipped = Object.entries(res.skipped || {}).map(([name, n]) => `  ${name} : ${n}`).join('\n')
    const details = [applied, skipped ? `\n${t('remote.skippedLines')}\n${skipped}` : ''].filter(Boolean).join('\n')
    const total = Object.values(res.applied).reduce((n, x) => n + x, 0)

    pending.value = null
    report.value = null
    showResult(true, t('remote.restoreSuccess', { count: total }), details)
  } catch (e) {
    showResult(false, t('remote.restoreFailed', { message: e.message }))
  } finally { busy.value = false }
}

const cancelImport = () => {
  pending.value = null
  report.value = null
  if (fileInput.value) fileInput.value.value = ''
}

// ---- Suppression ----
const softMarkAll = async (tables) => {
  for (const name of tables) {
    const rows = await db.table(name).toArray()
    if (!rows.length) continue
    const updates = rows.map(r => ({
      key: r.id,
      changes: {
        deleted: true,
        update_at: nowUTC(),
        ...(r.sync_status !== 'pending_insert' ? { sync_status: 'pending_update' } : {})
      }
    }))
    await db.table(name).bulkUpdate(updates)
  }
}

const physicalDeleteConfirmed = async (tables, confirmed) => {
  for (const name of tables) {
    const ids = Array.isArray(confirmed?.[name]) ? confirmed[name] : []
    if (ids.length) await db.table(name).bulkDelete(ids)
  }
}

const openEvalDeleteModal = () => {
  if (busy.value) return
  evalDeleteToServer.value = true
  showEvalDeleteModal.value = true
}

const closeEvalDeleteModal = () => {
  if (busy.value) return
  if (!isMounted.value) return
  showEvalDeleteModal.value = false
}

const confirmEvalDelete = async () => {
  if (busy.value || !isMounted.value) return
  showEvalDeleteModal.value = false
  const tables = EVAL_TABLES
  const toServer = evalDeleteToServer.value

  busy.value = true
  try {
    await withSyncLock(async () => {
      if (toServer) {
        // Vidage local + demande de purge serveur (enregistrée en localStorage si hors-ligne)
        for (const name of tables) await db.table(name).clear()
        if (!isMounted.value) return
        const purge = await requestServerPurge('evaluations')
        if (!isMounted.value) return
        if (purge.ok) {
          showResult(true, t('remote.deleteEvalsServerDone'), purge.purged)
        } else {
          showResult(
            true,
            t('remote.deleteEvalsLocalPending'),
            t('remote.deleteEvalsLocalPendingHelp', { error: purge.error || t('remote.unknownError') })
          )
        }
        return
      }

      // Uniquement local : vider IndexedDB. Le serveur conserve les données.
      // Au prochain pull, elles seront intégralement rapatriées sur cet appareil.
      for (const name of tables) await db.table(name).clear()
      if (!isMounted.value) return
      showResult(true, t('remote.deleteEvalsLocalDone'))
    })
  } catch (e) {
    if (isMounted.value) showResult(false, t('remote.deleteFailed', { message: e.message }))
  } finally {
    if (isMounted.value) busy.value = false
  }
}

const doDelete = async (evalsOnly) => {
  if (busy.value || !isMounted.value) return
  if (evalsOnly) {
    openEvalDeleteModal()
    return
  }
  const tables = ALL_TABLES
  const msg = propagate.value
    ? t('remote.deleteAllConfirmServer')
    : t('remote.deleteAllConfirmLocal')
  if (!confirm(msg)) return

  busy.value = true
  try {
    await withSyncLock(async () => {
      if (propagate.value) {
        const purge = await purgeServer('base')
        if (!purge.ok) throw new Error(purge.error)
        if (!isMounted.value) return
        for (const name of tables) await db.table(name).clear()
        if (!isMounted.value) return
        showResult(true, t('remote.deleteAllServerDone'), purge.purged)
        return
      }

      await softMarkAll(tables)
      if (!isMounted.value) return
      // Déjà dans le verrou : push immédiat (syncNow prendrait le verrou
      // à nouveau et attendrait indéfiniment).
      const res = await pushPending()
      if (!isMounted.value) return
      if (res.ok === true) {
        await physicalDeleteConfirmed(tables, res.sent)
        if (!isMounted.value) return
        showResult(true, t('remote.deleteAllLocalDone'))
      } else {
        if (!isMounted.value) return
        showResult(
          true,
          t('remote.deleteAllLocalPending'),
          t('remote.deleteAllLocalPendingHelp', { error: res.error || t('remote.unknownError') })
        )
      }
    })
  } catch (e) {
    if (!isMounted.value) return
    const hint = propagate.value ? t('remote.deleteAllUncheckHint') : ''
    showResult(false, t('remote.deleteFailed', { message: e.message }) + '.' + hint)
  } finally {
    if (isMounted.value) busy.value = false
  }
}
</script>

<template>
  <section>
    <header class="page-header mb-4">
      <p class="eyebrow mb-1">{{ t('remote.eyebrow') }}</p>
      <h1 class="h4 mb-1">{{ t('remote.title') }}</h1>
      <p class="text-secondary mb-0">{{ t('remote.subtitle') }}</p>
    </header>

    <div class="form-check form-switch mb-4">
      <input id="propagate" v-model="propagate" class="form-check-input" type="checkbox">
      <label class="form-check-label" for="propagate">
        {{ t('remote.propagate') }}
        <small class="text-secondary d-block">
          {{ t('remote.propagateHelp') }}
        </small>
      </label>
    </div>

    <div class="row g-3">
      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-info"><i class="bi bi-database-down"></i></span>
            <div>
              <h2 class="h6">{{ t('remote.exportBaseTitle') }}</h2>
              <p>{{ t('remote.exportBaseDesc') }}</p>
            </div>
            <button class="btn btn-outline-primary" type="button" :disabled="busy" @click="doExport('base', false)">
              <i class="bi bi-download"></i> {{ t('remote.export') }}
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-info"><i class="bi bi-database-down"></i></span>
            <div>
              <h2 class="h6">{{ t('remote.exportEssTitle') }}</h2>
              <p>{{ t('remote.exportEssDesc') }}</p>
            </div>
            <button class="btn btn-outline-secondary" type="button" :disabled="busy" @click="doExportWithEss">
              <i class="bi bi-download"></i> {{ t('remote.export') }}
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-success"><i class="bi bi-upload"></i></span>
            <div>
              <h2 class="h6">{{ t('remote.importTitle') }}</h2>
              <p>{{ t('remote.importDesc') }}</p>
            </div>
            <button class="btn btn-outline-success" type="button" :disabled="busy" @click="fileInput?.click()">
              <i class="bi bi-file-earmark-arrow-up"></i> {{ t('remote.import') }}
            </button>
            <input ref="fileInput" id="backupFile" class="d-none" type="file" accept="application/json,.json" @change="onFileChosen">
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-warning"><i class="bi bi-clipboard2-data"></i></span>
            <div>
              <h2 class="h6">{{ t('remote.exportEvalsTitle') }}</h2>
              <p>{{ t('remote.exportEvalsDesc') }}</p>
            </div>
            <button class="btn btn-outline-primary" type="button" :disabled="busy" @click="doExport('evaluations', true)">
              <i class="bi bi-download"></i> {{ t('remote.export') }}
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card remote-danger-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-danger"><i class="bi bi-database-x"></i></span>
            <div>
              <h2 class="h6">{{ t('remote.deleteBaseTitle') }}</h2>
              <p>{{ t('remote.deleteBaseDesc') }}</p>
            </div>
            <button class="btn btn-outline-danger" type="button" :disabled="busy" @click="doDelete(false)">
              <i class="bi bi-trash"></i> {{ t('remote.delete') }}
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card remote-danger-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-danger"><i class="bi bi-clipboard2-x"></i></span>
            <div>
              <h2 class="h6">{{ t('remote.deleteEvalsTitle') }}</h2>
              <p>{{ t('remote.deleteEvalsDesc') }}</p>
            </div>
            <button class="btn btn-outline-danger" type="button" :disabled="busy" @click="doDelete(true)">
              <i class="bi bi-trash"></i> {{ t('remote.delete') }}
            </button>
          </div>
        </div>
      </article>
    </div>

    <!-- Modal suppression évaluations -->
    <div v-if="showEvalDeleteModal" class="modal fade show d-block" tabindex="-1" role="dialog" style="z-index: 1050" @click.self="closeEvalDeleteModal">
      <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
          <div class="modal-header">
            <h5 class="modal-title">{{ t('remote.deleteEvalsTitleModal') }}</h5>
            <button type="button" class="btn-close" :aria-label="t('common.close')" :disabled="busy" @click="closeEvalDeleteModal"></button>
          </div>
          <div class="modal-body">
            <p class="mb-3">{{ t('remote.deleteEvalsIntro') }}</p>
            <div class="form-check mb-2">
              <input id="evalDelServer" class="form-check-input" type="radio" :value="true" v-model="evalDeleteToServer" :disabled="busy">
              <label class="form-check-label" for="evalDelServer">
                <strong>{{ t('remote.deleteEvalsServer') }}</strong>
                <small class="text-secondary d-block">{{ t('remote.deleteEvalsServerHelp') }}</small>
              </label>
            </div>
            <div class="form-check">
              <input id="evalDelLocal" class="form-check-input" type="radio" :value="false" v-model="evalDeleteToServer" :disabled="busy">
              <label class="form-check-label" for="evalDelLocal">
                <strong>{{ t('remote.deleteEvalsLocal') }}</strong>
                <small class="text-secondary d-block">{{ t('remote.deleteEvalsLocalHelp') }}</small>
              </label>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" :disabled="busy" @click="closeEvalDeleteModal">{{ t('common.cancel') }}</button>
            <button type="button" class="btn btn-danger" :disabled="busy" @click="confirmEvalDelete">
              <i class="bi bi-trash"></i> {{ t('remote.confirmDelete') }}
            </button>
          </div>
        </div>
      </div>
    </div>
    <div v-if="showEvalDeleteModal" class="modal-backdrop fade show"></div>

    <section v-if="report" class="card mt-4 backup-preview">
      <div class="card-body">
        <div class="section-title">
          <i class="bi bi-clipboard-check"></i>
          <h3>{{ t('remote.backupAnalyzed') }}</h3>
        </div>

        <p class="text-secondary">
          {{ t('remote.backupAnalyzedHelp', { count: report.total, tables: report.present.length }) }}
        </p>

        <div class="row g-2 mb-3">
          <div v-for="(count, name) in report.tables" :key="name" class="col-6 col-md-4 col-lg-3">
            <div class="backup-chip">
              <strong>{{ count }}</strong>
              <small>{{ name }}</small>
            </div>
          </div>
        </div>

        <div v-if="report.orphans.length" class="alert alert-warning py-2">
          <strong>{{ t('remote.orphansTitle', { count: report.orphans.length }) }}</strong>
          {{ t('remote.orphansHelp') }}
          <pre v-if="report.orphansSample.length" class="mb-0 mt-1 small">{{ report.orphansSample.map(o => o.table + '.' + o.field + ' = ' + o.value).join('\n') }}</pre>
        </div>

        <div v-if="report.tombstones.length" class="alert alert-info py-2">
          {{ t('remote.tombstonesTitle', { code: 'deleted: true', list: report.tombstones.join(', ') }) }}
        </div>

        <div class="form-check form-switch mb-2">
          <input id="includeEss" v-model="includeEss" class="form-check-input" type="checkbox">
          <label class="form-check-label" for="includeEss">
            {{ t('remote.includeEss') }}
            <small class="text-secondary d-block">{{ t('remote.includeEssHelp') }}</small>
          </label>
        </div>

        <div class="form-check form-switch mb-3">
          <input id="importPropagate" v-model="importPropagate" class="form-check-input" type="checkbox">
          <label class="form-check-label" for="importPropagate">
            {{ t('remote.importPropagate') }}
            <small class="text-secondary d-block">{{ t('remote.importPropagateHelp') }}</small>
          </label>
        </div>

        <div class="d-flex gap-2">
          <button class="btn btn-success" type="button" :disabled="busy" @click="confirmImport">
            <i class="bi bi-database-check"></i> {{ t('remote.restore') }}
          </button>
          <button class="btn btn-outline-secondary" type="button" :disabled="busy" @click="cancelImport">
            {{ t('common.cancel') }}
          </button>
        </div>
      </div>
    </section>

    <div v-if="result" class="mt-4 alert" :class="resultOk ? 'alert-success' : 'alert-danger'" role="alert">
      <strong>{{ resultOk ? t('remote.success') : t('remote.error') }}</strong> — {{ result.message }}
      <pre v-if="result.details" class="mb-0 mt-2 small">{{ result.details }}</pre>
    </div>
  </section>
</template>
