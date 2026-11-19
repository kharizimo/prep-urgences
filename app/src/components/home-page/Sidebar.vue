<template>
  <article class="card h-100">
    <div class="card-body">
      <div class="section-title">
        <i class="bi bi-virus2"></i>
        <h3>Menaces &eacute;pid&eacute;miques</h3>
      </div>
      <div class="threat-list" id="threatList" aria-label="Liste des menaces &eacute;pid&eacute;miques">
        <div v-if="threats.length === 0" class="text-secondary">Aucune &eacute;valuation pour cette s&eacute;lection.</div>
        <button
          v-for="threat in threats"
          :key="threat.id"
          class="threat-item"
          :class="{ active: String(store.STATES.menace_id) === String(threat.id) }"
          type="button"
          :aria-pressed="String(store.STATES.menace_id) === String(threat.id)"
          @click="selectThreat(threat)"
        >
          <span>
            <strong>{{ threat.name }}</strong>
            <small>{{ threat.count }} &eacute;valuation{{ threat.count > 1 ? 's' : '' }}</small>
          </span>
        </button>
      </div>
    </div>
  </article>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { db } from '../../db'
import { useStore } from '../../store'
import { useCurrentEvaluations } from '../../consolidation'
import { useRefreshOnPull } from '../../refreshOnPull'

const store = useStore()
const evaluations = ref([])

// Ref computed : ne conserve que les évaluations courantes, c'est-à-dire
// la plus récemment validée pour chaque axe / menace / province / niveau /
// entité, puis on applique les filtres de l'écran.
const matchingEvaluations = useCurrentEvaluations(evaluations, evaluation =>
  (!store.STATES.province || evaluation.province === store.STATES.province) &&
  (!store.STATES.axe || evaluation.axe === store.STATES.axe) &&
  !!evaluation.menace_lib
)

const threats = computed(() => {
  const groupedThreats = new Map()
  matchingEvaluations.value.forEach(evaluation => {
    const id = evaluation.menace_id || evaluation.menace_lib
    const threat = groupedThreats.get(id) || { id, name: evaluation.menace_lib, count: 0 }
    threat.count += 1
    groupedThreats.set(id, threat)
  })

  return [...groupedThreats.values()]
})

const selectThreat = (threat) => {
  store.STATES.menace_id = threat.id
}

watch(threats, currentThreats => {
  const selectedThreatExists = currentThreats.some(threat =>
    String(threat.id) === String(store.STATES.menace_id)
  )

  if (currentThreats.length > 0 && !selectedThreatExists) {
    selectThreat(currentThreats[0])
  }
}, { immediate: true })

const load = async () => {
  evaluations.value = await db.evaluations.toArray()
}

onMounted(load)
useRefreshOnPull(load)
</script>