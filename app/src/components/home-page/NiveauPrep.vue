<template>
  <article class="card score-card">
    <div class="card-body">
      <div class="d-flex align-items-start justify-content-between mb-3">
        <div>
          <p class="text-secondary small mb-1">{{ t('home.readinessLevel') }}</p>
          <h2 class="h5 mb-0">{{ domainLabel('level', selectedLevel) }}</h2>
        </div>
        <span class="status-chip" :class="scoreStatus.class">{{ scoreStatus.label }}</span>
      </div>
      <div class="score-layout">
        <div
          class="score-ring"
          :style="{ '--score': selectedScorePercent, '--score-color': scoreStatus.color }"
          :aria-label="t('home.scoreAria', { level: domainLabel('level', selectedLevel) })"
        >
          <span>{{ selectedScoreDisplay }}</span>
        </div>
        <div class="score-copy">
          <p class="mb-2">{{ t('home.scoreDescription') }}</p>
          <div class="mini-grid">
            <button
              v-for="level in levels"
              :key="level"
              :class="['mini-score', statusForLevel(level).class, { active: level === selectedLevel }]"
              type="button"
              :disabled="!hasScore(level)"
              :aria-pressed="level === selectedLevel"
              @click="selectLevel(level)"
            >
              <span :style="{ color: statusForLevel(level).color }">{{ scoreLabel(level) }}</span>
              <small>{{ domainLabel('level', level) }}</small>
            </button>
          </div>
        </div>
      </div>
    </div>
  </article>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useStore } from '../../store'
import { useCurrentEvaluations } from '../../consolidation'
import { useRefreshOnPull } from '../../refreshOnPull'
import { loadScopedEvaluations, matchesProvinceFilter } from '../../scope'
import { t, domainLabel } from '../../i18n'

const store = useStore()
const evaluations = ref([])
const selectedLevel = ref(store.CONSTANTES.niveau[0] || '')
const levels = computed(() => store.CONSTANTES.niveau)

// Ref computed : une seule évaluation courante par identité territoriale,
// puis filtrage selon la sélection courante.
const matchingEvaluations = useCurrentEvaluations(evaluations, evaluation =>
  matchesProvinceFilter(evaluation, store.STATES.province) &&
  (!store.STATES.axe || evaluation.axe === store.STATES.axe) &&
  (!store.STATES.menace_id || String(evaluation.menace_id) === String(store.STATES.menace_id))
)

// Un score n'existe que si au moins une évaluation validée consolide ce
// niveau. Sinon on retourne null (affiché « - », bouton désactivé).
const scoreForLevel = level => {
  const scores = matchingEvaluations.value
    .filter(evaluation => evaluation.niveau === level)
    .map(evaluation => Number(evaluation.score))
    .filter(score => Number.isFinite(score))

  if (scores.length === 0) return null
  return Math.round(scores.reduce((total, score) => total + score, 0) / scores.length)
}

const hasScore = level => scoreForLevel(level) !== null
const scoreLabel = level => {
  const score = scoreForLevel(level)
  return score === null ? '-' : `${score}%`
}

const selectedScore = computed(() => scoreForLevel(selectedLevel.value))
const selectedScoreDisplay = computed(() => selectedScore.value === null ? '-' : `${selectedScore.value}%`)
const selectedScorePercent = computed(() => selectedScore.value ?? 0)

const scoreState = score => {
  if (score === null) return { label: t('home.band.none'), class: 'status-none', color: '#6c757d' }
  if (score < 65) return { label: t('scoreBand.alert'), class: 'status-low', color: '#dc3545' }
  if (score <= 85) return { label: t('scoreBand.partial'), class: 'status-mid', color: '#ed8f03' }
  return { label: t('scoreBand.compliant'), class: 'status-good', color: '#198754' }
}
const scoreStatus = computed(() => scoreState(selectedScore.value))
const statusForLevel = level => scoreState(scoreForLevel(level))

const selectLevel = level => {
  if (hasScore(level)) selectedLevel.value = level
}

// Sélection par défaut : premier niveau réellement évalué. Si le niveau
// courant perd son score (changement de province / menace / axe), on bascule
// sur le premier niveau évalué disponible.
watch([levels, matchingEvaluations], () => {
  const currentLevels = levels.value
  if (!currentLevels.includes(selectedLevel.value)) {
    selectedLevel.value = currentLevels[0] || ''
    return
  }
  if (currentLevels.some(hasScore) && !hasScore(selectedLevel.value)) {
    selectedLevel.value = currentLevels.find(hasScore) || currentLevels[0] || ''
  }
}, { immediate: true })

const load = async () => {
  evaluations.value = await loadScopedEvaluations(store.currentUser)
}

onMounted(load)
useRefreshOnPull(load)
</script>

<style scoped>
.mini-score {
  border: 1px solid #e9eef6;
  border-radius: 8px;
  cursor: pointer;
  font: inherit;
  padding: .75rem;
  text-align: left;
  transition: box-shadow .2s ease, transform .2s ease;
  width: 100%;
}

.mini-score:hover,
.mini-score.active {
  box-shadow: 0 0 0 2px var(--primary);
  transform: translateY(-1px);
}

.mini-score:focus-visible {
  outline: 2px solid var(--primary);
  outline-offset: 2px;
}

/* Niveaux sans évaluation validée : visibles, désactivés, score « - ». */
.mini-score:disabled {
  background: #f8fafc;
  box-shadow: none;
  cursor: not-allowed;
  opacity: .55;
  transform: none;
}

.mini-score:disabled:hover {
  box-shadow: none;
  transform: none;
}

.status-chip.status-none {
  background: #eef1f5;
  color: #6c757d;
}

.mini-score span,
.mini-score small {
  display: block;
}

.mini-score span {
  font-weight: bold;
}

.mini-score small {
  color: var(--muted);
  font-size: .74rem;
}
</style>