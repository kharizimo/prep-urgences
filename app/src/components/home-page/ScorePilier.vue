<template>
  <article class="card h-100 home-pillars-card">
    <div class="card-body">
      <div class="section-title">
        <i class="bi bi-columns-gap"></i>
        <h3>{{ t('home.pillarScores') }}</h3>
      </div>
      <div class="pillar-list" id="pillarScores">
        <div v-if="pillars.length === 0" class="text-secondary">
          {{ t('home.noPillar') }}
        </div>
        <div v-for="pillar in pillars" :key="pillar.id" class="pillar-row">
          <div class="pillar-head">
            <span>{{ pillar.name }}</span>
            <strong>{{ pillar.score }}%</strong>
          </div>
          <div
            class="progress"
            role="progressbar"
            :aria-valuenow="pillar.score"
            aria-valuemin="0"
            aria-valuemax="100"
            :aria-label="t('home.scoreAria', { level: pillar.name })"
          >
            <div
              class="progress-bar"
              :class="progressClass(pillar.score)"
              :style="{ width: `${pillar.score}%` }"
            ></div>
          </div>
        </div>
      </div>
    </div>
  </article>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { db } from '../../db'
import { useStore } from '../../store'
import { useCurrentEvaluations } from '../../consolidation'
import { useRefreshOnPull } from '../../refreshOnPull'
import { loadScopedEvaluations, matchesProvinceFilter } from '../../scope'
import { t } from '../../i18n'

const store = useStore()
const evaluations = ref([])
const evaluationPillars = ref([])

// Ref computed : évaluations courantes restreintes aux filtres de l'écran.
const matchingEvaluations = useCurrentEvaluations(evaluations, evaluation =>
  matchesProvinceFilter(evaluation, store.STATES.province) &&
  (!store.STATES.axe || evaluation.axe === store.STATES.axe) &&
  (!store.STATES.menace_id || String(evaluation.menace_id) === String(store.STATES.menace_id))
)

const filteredEvaluationIds = computed(() =>
  new Set(matchingEvaluations.value.map(evaluation => evaluation.id))
)

const pillars = computed(() => {
  const groupedPillars = new Map()

  evaluationPillars.value
    .filter(pillar => filteredEvaluationIds.value.has(pillar.evaluation_id))
    .forEach(pillar => {
      const id = pillar.pilier_id
      const current = groupedPillars.get(id) || {
        id,
        code: pillar.code,
        name: pillar.lib || t('home.pillarFallback', { id }),
        scores: []
      }
      const score = Number(pillar.score)

      if (Number.isFinite(score)) {
        current.scores.push(score)
      }
      groupedPillars.set(id, current)
    })

  return [...groupedPillars.values()]
    .sort((a, b) => String(a.code).localeCompare(String(b.code), undefined, { numeric: true }))
    .map(pillar => ({
    id: pillar.id,
    name: pillar.name,
    score: pillar.scores.length > 0
      ? Math.round(pillar.scores.reduce((total, score) => total + score, 0) / pillar.scores.length)
      : 0
  }))
})

const progressClass = score => {
  if (score < 65) return 'bg-danger'
  if (score <= 85) return 'bg-warning'
  return 'bg-success'
}

const load = async () => {
  const [evaluationRows, pillarRows] = await Promise.all([
    loadScopedEvaluations(store.currentUser),
    db.evaluation_piliers.toArray()
  ])
  evaluations.value = evaluationRows
  evaluationPillars.value = pillarRows
}

onMounted(load)
useRefreshOnPull(load)
</script>

<style scoped>
/* Liste des piliers consolidés : hauteur bornée et ascenseur pour ne pas
   allonger indéfiniment la carte à côté du tableau des évaluations. */
.home-pillars-card .card-body {
  display: flex;
  flex-direction: column;
  min-height: 0;
}

.home-pillars-card .pillar-list {
  max-height: 26rem;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding-right: .35rem;
  scrollbar-color: #b8c4d4 transparent;
  scrollbar-width: thin;
}

.home-pillars-card .pillar-list::-webkit-scrollbar {
  width: 8px;
}

.home-pillars-card .pillar-list::-webkit-scrollbar-thumb {
  background: #b8c4d4;
  border-radius: 999px;
}

.home-pillars-card .pillar-list::-webkit-scrollbar-track {
  background: transparent;
}
</style>
