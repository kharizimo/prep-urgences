<script setup>
import { ref, onBeforeUnmount } from 'vue'
import { db, nowUTC } from '../db'
import { pushPending, syncApiUrl, withSyncLock, purgeServer, requestServerPurge } from '../sync'
import { localFileStamp } from '../datetime'
import {
  BACKUP_TABLES, HEAVY_TABLES, backupTotal, buildBackup, downloadJson,
  importBackup, inspectBackup, normalizeBackup, readBackupFile
} from '../backup'

const ALL_TABLES = BACKUP_TABLES
// « ess » pèse ~5,4 Mo : la sauvegarde de base l'exclut, l'export complet l'inclut.
const BASE_TABLES = BACKUP_TABLES.filter(name => !HEAVY_TABLES.includes(name))
const EVAL_TABLES = ['evaluations', 'evaluation_piliers', 'evaluation_exigences']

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
    const res = await fetch(adminUrl(action), { headers: { Accept: 'application/json' } })
    if (!res.ok) throw new Error(`serveur ${res.status} ${res.statusText}`)
    const json = await res.json()
    if (!json.ok) throw new Error(json.error || 'export serveur refusé')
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
    showResult(true, `${evalsOnly ? 'Évaluations' : 'Base'} exportée : ${n} enregistrement(s) au format JSON.`)
  } catch (e) {
    showResult(false, `Échec de l'export : ${e.message}`)
  } finally { busy.value = false }
}

// ---- Import d'un fichier JSON dans la base locale (IndexedDB) ----
const doExportWithEss = async () => {
  if (busy.value) return
  busy.value = true
  try {
    const payload = await buildBackup(ALL_TABLES)
    downloadJson(`prep-urgences-base-ess-${fileStamp()}.json`, payload)
    showResult(true, `Base complète exportée (table « ess » incluse) : ${backupTotal(payload.tables)} enregistrement(s).`)
  } catch (e) {
    showResult(false, `Échec de l'export : ${e.message}`)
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
      `Source du fichier : ${normalized.source}`,
      `Exporté le : ${normalized.exportedAt || 'inconnu'}`,
      '',
      ...Object.entries(r.tables).map(([name, n]) => `  ${name} : ${n}`)
    ].join('\n')
    showResult(true, `Fichier analysé : ${r.total} enregistrement(s) dans ${r.present.length} table(s).`, details)
  } catch (e) {
    showResult(false, `Fichier refusé : ${e.message}`)
  } finally { busy.value = false }
}

// 2) Confirmation puis écriture.
const confirmImport = async () => {
  if (busy.value || !pending.value) return
  const r = report.value
  if (!r?.total) { showResult(false, 'Aucun enregistrement à importer.'); return }

  const extras = []
  if (r.orphans.length) extras.push(`${r.orphans.length} ligne(s) orpheline(s) écartée(s)`)
  if (r.tombstones.length) extras.push(`tombstones ignorés (${r.tombstones.join(', ')})`)
  const msg = `Restaurer ${r.total} enregistrement(s) dans la base locale ?\n`
    + `Les lignes identiques sont mises à jour, les autres sont ajoutées.\n`
    + `Les évaluations en attente locale ne sont pas écrasées.\n`
    + (extras.length ? `${extras.join(' — ')}\n` : '')
    + (importPropagate.value
      ? `Les données seront marquées « à synchroniser » et repartagées au serveur.`
      : `Les données resteront locales (non renvoyées au serveur).`)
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
    const details = [applied, skipped ? `\nLignes ignorées :\n${skipped}` : ''].filter(Boolean).join('\n')
    const total = Object.values(res.applied).reduce((n, x) => n + x, 0)

    pending.value = null
    report.value = null
    showResult(true, `Restauration terminée : ${total} enregistrement(s) écrit(s) dans IndexedDB.`, details)
  } catch (e) {
    showResult(false, `Échec de la restauration : ${e.message}`)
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
          showResult(true, 'Évaluations supprimées (local + serveur).', purge.purged)
        } else {
          showResult(
            true,
            'Évaluations supprimées localement. Purge des tables serveur en attente.',
            `Le serveur est indisponible (${purge.error || 'erreur inconnue'}). La purge sera rejouée automatiquement avant toute synchronisation et empêchera le rapatriement.`
          )
        }
        return
      }

      // Uniquement local : vider IndexedDB. Le serveur conserve les données.
      // Au prochain pull, elles seront intégralement rapatriées sur cet appareil.
      for (const name of tables) await db.table(name).clear()
      if (!isMounted.value) return
      showResult(true, 'Évaluations supprimées localement. Elles seront restaurées depuis le serveur à la prochaine synchronisation.')
    })
  } catch (e) {
    if (isMounted.value) showResult(false, `Échec de la suppression : ${e.message}`)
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
    ? 'Vider TOUTES les données de la base (local + serveur) ? Action irréversible.'
    : 'Supprimer toutes les données de la base (local), puis synchroniser au serveur ?'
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
        showResult(true, 'Base supprimée (local + serveur).', purge.purged)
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
        showResult(true, 'Base supprimée (local, puis synchronisation).')
      } else {
        if (!isMounted.value) return
        showResult(
          true,
          'Base supprimée localement. Synchronisation au serveur en attente.',
          `Le serveur est indisponible (${res.error || 'erreur inconnue'}). La suppression sera propagée automatiquement dès son retour.`
        )
      }
    })
  } catch (e) {
    if (!isMounted.value) return
    const hint = propagate.value
      ? ' Décochez « répercussion au serveur » pour supprimer uniquement en local.'
      : ''
    showResult(false, `Échec de la suppression : ${e.message}.${hint}`)
  } finally {
    if (isMounted.value) busy.value = false
  }
}
</script>

<template>
  <section>
    <header class="page-header mb-4">
      <p class="eyebrow mb-1">Remote</p>
      <h1 class="h4 mb-1">Sauvegarde et nettoyage</h1>
      <p class="text-secondary mb-0">Opérations sur la base de données locale et, si demandé, sur le serveur.</p>
    </header>

    <div class="form-check form-switch mb-4">
      <input id="propagate" v-model="propagate" class="form-check-input" type="checkbox">
      <label class="form-check-label" for="propagate">
        Répercussion au serveur
        <small class="text-secondary d-block">
          S'applique à l'export et à la suppression de la base. Les évaluations sont toujours vidées localement
          et sur le serveur ; si l'API est indisponible, la purge serveur est rejouée automatiquement.
        </small>
      </label>
    </div>

    <div class="row g-3">
      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-info"><i class="bi bi-database-down"></i></span>
            <div>
              <h2 class="h6">Exporter la base de données</h2>
              <p>Sauvegarde (référentiel + évaluations) au format JSON, réimportable ci-dessous.</p>
            </div>
            <button class="btn btn-outline-primary" type="button" :disabled="busy" @click="doExport('base', false)">
              <i class="bi bi-download"></i> Exporter
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-info"><i class="bi bi-database-down"></i></span>
            <div>
              <h2 class="h6">Exporter en incluant « ess »</h2>
              <p>Ajoute le référentiel des 33 846 établissements (~5,4 Mo). Rarement nécessaire.</p>
            </div>
            <button class="btn btn-outline-secondary" type="button" :disabled="busy" @click="doExportWithEss">
              <i class="bi bi-download"></i> Exporter
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-success"><i class="bi bi-upload"></i></span>
            <div>
              <h2 class="h6">Importer une sauvegarde</h2>
              <p>Réintègre un fichier JSON dans le stockage du navigateur (IndexedDB).</p>
            </div>
            <button class="btn btn-outline-success" type="button" :disabled="busy" @click="fileInput?.click()">
              <i class="bi bi-file-earmark-arrow-up"></i> Importer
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
              <h2 class="h6">Exporter les évaluations</h2>
              <p>Télécharger uniquement evaluations, evaluation_piliers et evaluation_exigences.</p>
            </div>
            <button class="btn btn-outline-primary" type="button" :disabled="busy" @click="doExport('evaluations', true)">
              <i class="bi bi-download"></i> Exporter
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card remote-danger-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-danger"><i class="bi bi-database-x"></i></span>
            <div>
              <h2 class="h6">Supprimer la base de données</h2>
              <p>Effacer toutes les données applicatives (référentiel + évaluations).</p>
            </div>
            <button class="btn btn-outline-danger" type="button" :disabled="busy" @click="doDelete(false)">
              <i class="bi bi-trash"></i> Supprimer
            </button>
          </div>
        </div>
      </article>

      <article class="col-md-6 col-lg-4">
        <div class="card remote-action-card remote-danger-card h-100">
          <div class="card-body">
            <span class="remote-action-icon text-danger"><i class="bi bi-clipboard2-x"></i></span>
            <div>
              <h2 class="h6">Supprimer les évaluations</h2>
              <p>Vider les évaluations locales et serveur (evaluations, evaluation_piliers, evaluation_exigences), sans toucher au référentiel.</p>
            </div>
            <button class="btn btn-outline-danger" type="button" :disabled="busy" @click="doDelete(true)">
              <i class="bi bi-trash"></i> Supprimer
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
            <h5 class="modal-title">Supprimer les évaluations</h5>
            <button type="button" class="btn-close" aria-label="Fermer" :disabled="busy" @click="closeEvalDeleteModal"></button>
          </div>
          <div class="modal-body">
            <p class="mb-3">Choisissez la portée de la suppression. Action irréversible pour les données concernées.</p>
            <div class="form-check mb-2">
              <input id="evalDelServer" class="form-check-input" type="radio" :value="true" v-model="evalDeleteToServer" :disabled="busy">
              <label class="form-check-label" for="evalDelServer">
                <strong>Sur cet appareil et sur le serveur</strong>
                <small class="text-secondary d-block">Les évaluations sont supprimées localement et sur MariaDB. Si l'application est hors-ligne, la demande est enregistrée et sera répercutée dès le rétablissement de la connexion. Tous les autres terminaux verront ces évaluations supprimées au prochain pull.</small>
              </label>
            </div>
            <div class="form-check">
              <input id="evalDelLocal" class="form-check-input" type="radio" :value="false" v-model="evalDeleteToServer" :disabled="busy">
              <label class="form-check-label" for="evalDelLocal">
                <strong>Uniquement sur cet appareil</strong>
                <small class="text-secondary d-block">Les évaluations sont supprimées uniquement dans IndexedDB. Le serveur conserve toutes les données. Au prochain pull (automatique ou manuel), les évaluations seront intégralement restaurées depuis le serveur sur cet appareil.</small>
              </label>
            </div>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" :disabled="busy" @click="closeEvalDeleteModal">Annuler</button>
            <button type="button" class="btn btn-danger" :disabled="busy" @click="confirmEvalDelete">
              <i class="bi bi-trash"></i> Confirmer la suppression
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
          <h3>Sauvegarde analysée</h3>
        </div>

        <p class="text-secondary">
          {{ report.total }} enregistrement(s) réparti(s) dans {{ report.present.length }} table(s). Vérifiez avant de
          restaurer : rien n'a encore été écrit.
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
          <strong>{{ report.orphans.length }} ligne(s) orpheline(s)</strong> — évaluation rattachée à un pilier ou une
          menace absent du fichier. Elles seront écartées.
          <pre v-if="report.orphansSample.length" class="mb-0 mt-1 small">{{ report.orphansSample.map(o => o.table + '.' + o.field + ' = ' + o.value).join('\n') }}</pre>
        </div>

        <div v-if="report.tombstones.length" class="alert alert-info py-2">
          Tombstones (<code>deleted: true</code>) détectés — {{ report.tombstones.join(', ') }}. Ils sont ignorés :
          les supprimer reviendrait à effacer ces lignes sur le serveur.
        </div>

        <div class="form-check form-switch mb-2">
          <input id="includeEss" v-model="includeEss" class="form-check-input" type="checkbox">
          <label class="form-check-label" for="includeEss">
            Inclure la table « ess »
            <small class="text-secondary d-block">Referentiel des établissements, 33 846 lignes. Déjà réinjecté
              automatiquement au démarrage : inutile en général.</small>
          </label>
        </div>

        <div class="form-check form-switch mb-3">
          <input id="importPropagate" v-model="importPropagate" class="form-check-input" type="checkbox">
          <label class="form-check-label" for="importPropagate">
            Marquer les données « à synchroniser »
            <small class="text-secondary d-block">Décoché (défaut) : les données restaurées restent sur ce
              appareil. Coché : elles seront renvoyées au serveur à la prochaine synchronisation.</small>
          </label>
        </div>

        <div class="d-flex gap-2">
          <button class="btn btn-success" type="button" :disabled="busy" @click="confirmImport">
            <i class="bi bi-database-check"></i> Restaurer dans le navigateur
          </button>
          <button class="btn btn-outline-secondary" type="button" :disabled="busy" @click="cancelImport">
            Annuler
          </button>
        </div>
      </div>
    </section>

    <div v-if="result" class="mt-4 alert" :class="resultOk ? 'alert-success' : 'alert-danger'" role="alert">
      <strong>{{ resultOk ? 'Succès' : 'Erreur' }}</strong> — {{ result.message }}
      <pre v-if="result.details" class="mb-0 mt-2 small">{{ result.details }}</pre>
    </div>
  </section>
</template>