<script setup>
// ---------------------------------------------------------------
// BOUTON — ÉTAT DE SYNCHRONISATION (footer)
// ---------------------------------------------------------------
//   Affiche l'état courant (à synchroniser / en cours / synchronisé /
//   échec) et, au clic, déclenche IMMÉDIATEMENT un cycle complet
//   (purge en attente + push + pull) via backgroundSync().
// ---------------------------------------------------------------
import { computed, onMounted, ref } from 'vue'
import { db } from '../../db'
import { AUDIT_TABLES } from '../../sync'
import { backgroundSync } from '../../boot'

const state = ref('idle')       // idle|pending|syncing|synced|error
const lastSyncAt = ref(null)    // heure locale du dernier succès
const errorMsg = ref('')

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

const refresh = async () => {
  if (state.value === 'syncing' || state.value === 'error') return
  const pending = await hasPending()
  if (pending) {
    // De nouvelles écritures sont apparues depuis le dernier succès :
    // on repasse en « Synchroniser » (le ✓ reste sinon trompeur).
    state.value = 'pending'
    return
  }
  if (state.value !== 'synced') state.value = 'idle'
}

// Déclenche un cycle complet de synchronisation immédiatement au clic.
const run = async () => {
  if (state.value === 'syncing') return
  state.value = 'syncing'
  errorMsg.value = ''
  try {
    const res = await backgroundSync()
    const steps = [res?.purge, res?.push, res?.pull].filter(Boolean)
    // Un succès n'est affiché QUE si les trois étapes ont réussi. Auparavant
    // un push réussi masquait un pull en échec (faux « Synchronisé ✓ »).
    const failure = steps.find(step => step.ok === false)

    if (failure) {
      state.value = 'error'
      errorMsg.value = String(failure.error || 'synchronisation incomplète')
    } else {
      state.value = 'synced'
      lastSyncAt.value = new Date()
      errorMsg.value = ''
    }
  } catch (err) {
    state.value = 'error'
    errorMsg.value = String(err)
  } finally {
    await refresh()
  }
}

onMounted(async () => {
  await refresh()
  // Si des écritures sont en attente (hooks audit), on lance le cycle complet
  // immédiatement au démarrage.
  if (await hasPending()) run()
})

const label = computed(() => ({
  idle: 'Synchronisé',
  pending: 'Synchroniser',
  syncing: 'Synchro…',
  synced: 'Synchronisé ✓',
  error: 'Réessayer (échec)'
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
    :title="errorMsg || (lastSyncAt ? `Dernière synchronisation : ${lastSyncAt.toLocaleTimeString('fr-FR')}` : 'Déclencher une synchronisation manuelle')"
    :disabled="state === 'syncing'"
    @click="run"
  >
    <span v-if="state === 'syncing'" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
    <i v-else-if="state === 'synced'" class="bi bi-check-lg me-1" aria-hidden="true"></i>
    <i v-else-if="state === 'error'" class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>
    <i v-else class="bi bi-arrow-repeat me-1" aria-hidden="true"></i>
    {{ label }}
    <small v-if="state === 'synced' && lastSyncAt" class="text-muted ms-1">
      {{ lastSyncAt.toLocaleTimeString('fr-FR') }}
    </small>
  </button>
</template>

<style scoped>
.sync-btn { white-space: nowrap; }
</style>
