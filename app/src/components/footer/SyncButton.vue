<script setup>
// ---------------------------------------------------------------
// BOUTON — ÉTAT DE SYNCHRONISATION (footer)
// ---------------------------------------------------------------
//   L'état affiché est PARTAGÉ avec l'ordonnanceur (boot.js) : les cycles
//   automatiques toutes les 120 s sont visibles sur le bouton exactement
//   comme le déclenchement manuel au clic (spinner + « Synchro… »).
//   La date/heure du dernier push réussi est persistée par sync.js.
// ---------------------------------------------------------------
import { computed, onMounted, ref, watch } from 'vue'
import { db } from '../../db'
import { AUDIT_TABLES, getLastSuccessfulPush } from '../../sync'
import { formatDateTimeLocal } from '../../datetime'
import { runSyncCycle, syncStatus, syncError } from '../../boot'
import { t } from '../../i18n'

const pending = ref(false)
const lastPushAt = computed(() => getLastSuccessfulPush())  // ISO UTC du dernier push réussi

const hasPending = async () => {
  for (const table of AUDIT_TABLES) {
    const rows = await db.table(table)
      .filter(r => r.sync_status === 'pending_insert' || r.sync_status === 'pending_update')
      .limit(1)
      .toArray()
    if (rows.length) return true
  }
  return false
}

const refreshPending = async () => { pending.value = await hasPending() }

// 'syncing' et 'error' priment toujours sur 'pending' : pendant un cycle
// automatique, le bouton affiche le spinner et non « Synchroniser ».
const state = computed(() => {
  if (syncStatus.value === 'syncing' || syncStatus.value === 'error') return syncStatus.value
  return pending.value ? 'pending' : syncStatus.value
})
const errorMsg = computed(() => syncError.value)

// Clic = cycle immédiat. Si un cycle automatique est déjà en cours,
// runSyncCycle() renvoie sa promesse : le clic ne le relance pas.
const run = () => runSyncCycle()

onMounted(refreshPending)
// À chaque changement d'état (donc à la fin de chaque cycle automatique ou
// manuel), on réévalue les écritures en attente.
watch(syncStatus, refreshPending)

const label = computed(() => t({
  idle: 'sync.idle',
  pending: 'sync.pending',
  syncing: 'sync.syncing',
  synced: 'sync.synced',
  error: 'sync.error'
}[state.value]))

const color = computed(() => ({
  idle: 'btn-outline-secondary',
  pending: 'btn-outline-primary',
  syncing: 'btn-outline-secondary disabled',
  synced: 'btn-outline-success',
  error: 'btn-outline-danger'
}[state.value]))
</script>

<template>
  <button
    class="btn btn-sm sync-btn"
    :class="color"
    type="button"
    :title="errorMsg || (lastPushAt ? t('sync.titleLast', { date: formatDateTimeLocal(lastPushAt) }) : t('sync.titleManual'))"
    :disabled="state === 'syncing'"
    @click="run"
  >
    <span v-if="state === 'syncing'" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
    <i v-else-if="state === 'synced'" class="bi bi-check-lg me-1" aria-hidden="true"></i>
    <i v-else-if="state === 'error'" class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
    <i v-else class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>
    {{ label }}
    <small v-if="state === 'synced' && lastPushAt" class="text-muted ms-1">
      {{ formatDateTimeLocal(lastPushAt) }}
    </small>
  </button>
</template>

<style scoped>
.sync-btn { white-space: nowrap; }
</style>
