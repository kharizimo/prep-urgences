<template>
  <article class="card">
    <div class="card-body">
      <div class="section-title evaluation-title">
        <span>
          <i class="bi bi-clipboard2-check"></i>
          <h3>{{ t('home.evaluationsTitle') }}</h3>
        </span>
        <small id="evaluationScopeLabel">{{ t('home.axisScope', { axe: store.STATES.axe ? domainLabel('axe', store.STATES.axe) : t('home.allAxes') }) }}</small>
      </div>
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead>
            <tr>
              <th>{{ t('common.threat') }}</th>
              <th>{{ t('common.province') }}</th>
              <th>{{ t('common.level') }}</th>
              <th>{{ t('common.period') }}</th>
              <th>{{ t('common.entity') }}</th>
              <th class="text-end">{{ t('common.participants') }}</th>
              <th class="text-end">{{ t('common.score') }}</th>
              <th class="text-end">{{ t('common.details') }}</th>
            </tr>
          </thead>
          <tbody id="recentEvaluations">
            <tr v-if="filteredEvaluations.length === 0">
              <td colspan="8" class="text-center text-secondary">
                {{ t('home.noEvaluation') }}
              </td>
            </tr>
            <tr
              v-for="evaluation in filteredEvaluations"
              :key="evaluation.id"
              class="evaluation-row"
              tabindex="0"
            >
              <td><strong>{{ evaluation.menace_lib }}</strong></td>
              <td><strong>{{ evaluation.province }}</strong></td>
              <td><strong>{{ evaluation.niveau }}</strong></td>
              <td>{{ evaluation.periode }}</td>
              <td>{{ evaluation.entite }}</td>
              <td class="text-end">{{ evaluation.participants }}</td>
              <td class="text-end">
                <span class="score-badge" :class="scoreClass(evaluation.score)">
                  {{ Number(evaluation.score) || 0 }}%
                </span>
              </td>
              <td class="text-end">
                <RouterLink
                  class="btn btn-sm btn-light details-btn"
                  :to="`/evaluation/${evaluation.id}`"
                  :aria-label="t('home.viewDetails')"
                >
                  <i class="bi bi-eye"></i>
                </RouterLink>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
  </article>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { useStore } from '../../store'
import { useCurrentEvaluations } from '../../consolidation'
import { useRefreshOnPull } from '../../refreshOnPull'
import { loadScopedEvaluations, matchesProvinceFilter } from '../../scope'
import { t, domainLabel } from '../../i18n'

const store = useStore()
const evaluations = ref([])

// Ref computed : seules les évaluations courantes sont affichées,
// puis on applique les filtres province / axe / menace.
const filteredEvaluations = useCurrentEvaluations(evaluations, evaluation =>
  matchesProvinceFilter(evaluation, store.STATES.province) &&
  (!store.STATES.axe || evaluation.axe === store.STATES.axe) &&
  (!store.STATES.menace_id || String(evaluation.menace_id) === String(store.STATES.menace_id))
)

const scoreClass = score => {
  const value = Number(score) || 0
  if (value < 65) return 'status-low'
  if (value <= 85) return 'status-mid'
  return 'status-good'
}

const load = async () => {
  evaluations.value = await loadScopedEvaluations(store.currentUser)
}

onMounted(load)
useRefreshOnPull(load)
</script>
