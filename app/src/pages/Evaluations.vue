<script setup>
import Filtre from '../components/evaluations/Filtre.vue';
import FormView from '../components/evaluations/FormView.vue';
import Modal from '../components/Modal.vue';
import { db } from '../db.js';
import { countExigencesNonTraitees } from '../completion.js';
import { currentEvaluations } from '../consolidation.js';
import { loadScopedEvaluations, matchesProvinceFilter, provinceScope } from '../scope.js';
import { deleteEvaluationCascade } from '../evaluationDelete.js';
import { syncNow } from '../sync';
import { computed, ref, onMounted, watch } from 'vue';
import { useStore } from '../store';
import { useRefreshOnPull } from '../refreshOnPull';
import { t, tc, domainLabel } from '../i18n';

const store = useStore()
const showFormModal = ref(false)
const dataTable = ref([])
const search = ref('')
const menaceFilter = ref('')
const provinceFilter = ref(
  provinceScope(store.currentUser) === null ? '' : String(store.currentUser?.province ?? '')
)
// « Évaluations courantes » : une seule version par identité
// (axe | menace | province | niveau | entité), la plus récente validée.
// Voir src/consolidation.js. Décochée par défaut : la liste montre tout.
const currentOnly = ref(false)
const normalizeAxe = axe => ['Hopital', "Hôpital préparé", 'Hopitaux'].includes(axe) ? 'Hopitaux' : axe

// État affiché : une évaluation non validée est « en cours ».
// La valeur stockée reste 'Brouillon' / 'Valide'.
const evaluationState = etat => etat === 'Valide'
  ? { label: domainLabel('evaluationState', 'Valide'), className: 'status-good' }
  : { label: domainLabel('evaluationState', 'Brouillon'), className: 'status-mid' }

// Compte, pour chaque évaluation, les exigences encore non statuées
// (statut null). Une exigence N/A (statut '') est considérée traitée.
// Les tables d'exigences sont liées à l'évaluation via evaluation_piliers.
const loadCompletion = async evaluations => {
  const evaluationIds = evaluations.map(({ id }) => id).filter(Boolean)
  if (evaluationIds.length === 0) return new Map()

  const piliers = await db.evaluation_piliers
    .where('evaluation_id')
    .anyOf(evaluationIds)
    .toArray()
  const pilierToEvaluation = new Map(
    piliers
      .filter(pilier => pilier.deleted !== true)
      .map(pilier => [pilier.id, pilier.evaluation_id])
  )

  const pilierIds = [...pilierToEvaluation.keys()]
  const exigences = pilierIds.length
    ? await db.evaluation_exigences.where('evaluation_pilier_id').anyOf(pilierIds).toArray()
    : []

  const byEvaluation = new Map()
  exigences
    .filter(exigence => exigence.deleted !== true)
    .forEach(exigence => {
      const evaluationId = pilierToEvaluation.get(exigence.evaluation_pilier_id)
      if (!evaluationId) return
      const list = byEvaluation.get(evaluationId) || []
      list.push(exigence)
      byEvaluation.set(evaluationId, list)
    })

  return new Map(evaluations.map(evaluation => [
    evaluation.id,
    countExigencesNonTraitees(byEvaluation.get(evaluation.id) || [])
  ]))
}

const loadTable=async()=>{
  // Périmètre provincial : le serveur et l'interface partagent la même
  // règle (voir src/scope.js) ; les évaluations des autres provinces ne
  // sont jamais chargées dans la liste.
  const evaluations = await loadScopedEvaluations(store.currentUser)
  const nonTraitees = await loadCompletion(evaluations)
  dataTable.value = evaluations.map(evaluation => ({
    ...evaluation,
    nonTraitees: nonTraitees.get(evaluation.id) || 0
  }))
}
const currentEvaluationIds = computed(() =>
  new Set(currentEvaluations(dataTable.value).map(evaluation => String(evaluation.id)))
)

const filteredDataTable = computed(() => {
  const filters = store.STATES
  const query = search.value.trim().toLocaleLowerCase()
  const currentAxe = store.STATES.axe || 'Global'

  return dataTable.value.filter(evaluation => {
    const matchesMenace = !menaceFilter.value ||
      String(evaluation.menace_id) === String(menaceFilter.value) ||
      (!evaluation.menace_id && evaluation.menace_lib && String(evaluation.menace_lib) === String(menaceFilter.value))

    const matchesFilters = [
      ['niveau', filters.niveau],
      ['entite', filters.entite]
    ].every(([field, value]) => !value || evaluation[field] === value)
    const matchesProvince = matchesProvinceFilter(evaluation, provinceFilter.value)

    const matchesAxe = !currentAxe || normalizeAxe(evaluation.axe) === normalizeAxe(currentAxe)
    const matchesCurrent = !currentOnly.value ||
      currentEvaluationIds.value.has(String(evaluation.id))

    const searchableValues = [
      evaluation.axe,
      evaluation.menace_lib,
      evaluation.niveau,
      evaluation.province,
      evaluation.entite,
      evaluation.periode,
      evaluation.score
    ]
    const matchesSearch = !query || searchableValues.some(value =>
      String(value ?? '').toLocaleLowerCase().includes(query)
    )

    return matchesMenace && matchesAxe && matchesFilters && matchesProvince && matchesSearch && matchesCurrent
  })
})

// Pagination — activée uniquement au-delà de 20 lignes affichées.
const PAGE_SIZE = 20
const currentPage = ref(1)
const totalPages = computed(() =>
  Math.max(1, Math.ceil(filteredDataTable.value.length / PAGE_SIZE))
)
const needsPagination = computed(() => filteredDataTable.value.length > PAGE_SIZE)
const paginatedRows = computed(() => {
  if (!needsPagination.value) return filteredDataTable.value
  const start = (currentPage.value - 1) * PAGE_SIZE
  return filteredDataTable.value.slice(start, start + PAGE_SIZE)
})
const firstIndex = computed(() => (currentPage.value - 1) * PAGE_SIZE + 1)
const lastIndex = computed(() =>
  Math.min(currentPage.value * PAGE_SIZE, filteredDataTable.value.length)
)

// Fenêtre compacte de pages : 1, dernier, voisinage de la page courante,
// avec des séparateurs « … » quand des pages sont masquées.
const visiblePages = computed(() => {
  const total = totalPages.value
  if (total <= 7) return Array.from({ length: total }, (_, index) => index + 1)

  const current = currentPage.value
  const kept = [...new Set([1, total, current - 1, current, current + 1])]
    .filter(page => page >= 1 && page <= total)
    .sort((a, b) => a - b)

  const pages = []
  kept.forEach((page, index) => {
    if (index > 0 && page - kept[index - 1] > 1) pages.push(`gap-${page}`)
    pages.push(page)
  })
  return pages
})

const goTo = page => {
  currentPage.value = Math.min(Math.max(Number(page) || 1, 1), totalPages.value)
}

// Un changement de filtre ou de recherche ramène à la première page.
watch(
  [
    search, menaceFilter, provinceFilter, currentOnly,
    () => store.STATES.axe,
    () => store.STATES.niveau,
    () => store.STATES.entite
  ],
  () => { currentPage.value = 1 }
)

// Garde-fou si le nombre de pages diminue (suppression, rafraîchissement).
watch(totalPages, total => {
  if (currentPage.value > total) currentPage.value = total
})

onMounted(loadTable)
useRefreshOnPull(loadTable)

// Suppression LOGIQUE d'une évaluation : le parent et ses enfants sont
// marqués `deleted`, puis transmis au serveur par le push habituel.
const removeEvaluation = async row => {
  if (!store.can('evaluation.delete')) return
  const label = [row.menace_lib, row.province, row.periode].filter(Boolean).join(' · ')
  if (!window.confirm(t('evaluations.deleteConfirm', { name: label }))) return

  try {
    await deleteEvaluationCascade(row.id)
    await loadTable()
    syncNow().catch(() => {})
  } catch (error) {
    console.error('Erreur lors de la suppression :', error)
    alert(t('evaluations.deleteError', { message: error.message }))
  }
}
</script>

<template>
  <teleport to="#custom-btn">
    <button v-if="store.can('evaluation.create')" class="btn btn-success" type="button" @click="showFormModal = true">{{ t('evaluations.new') }}</button>
  </teleport>
  <Modal v-model="showFormModal" :title="t('evaluations.new')" size="lg">
    <FormView @cancel="showFormModal = false" @created="showFormModal = false" />
  </Modal>
  <Filtre
    :evaluations="dataTable"
    :menace-filter="menaceFilter"
    :province-filter="provinceFilter"
    :current-only="currentOnly"
    @update:menaceFilter="menaceFilter = $event"
    @update:provinceFilter="provinceFilter = $event"
    @update:currentOnly="currentOnly = $event"
  />
  <section class="card">
    <div class="card-body">
      <div class="evaluations-toolbar">
        <div class="section-title mb-0">
          <i class="bi bi-list-check"></i>
          <h3>{{ t('evaluations.list') }}</h3>
        </div>
        <div class="evaluations-search input-group">
          <span class="input-group-text"><i class="bi bi-search"></i></span>
          <input v-model="search" class="form-control" id="evaluationSearch" type="search" :placeholder="t('common.search')" :aria-label="t('evaluations.searchAria')">
        </div>
      </div>
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead>
            <tr>
              <th>{{ t('common.axis') }}</th>
              <th>{{ t('common.threat') }}</th>
              <th>{{ t('common.level') }}</th>
              <th>{{ t('common.province') }}</th>
              <th>{{ t('common.entity') }}</th>
              <th>{{ t('common.period') }}</th>
              <th class="text-end">{{ t('common.score') }}</th>
              <th>{{ t('common.state') }}</th>
              <th>{{ t('common.completeness') }}</th>
              <th width="1%"></th>
            </tr>
          </thead>
          <tbody>
              <tr v-if="filteredDataTable.length === 0">
                <td colspan="10" class="text-center text-secondary py-4">
                  {{ t('evaluations.none') }}
                </td>
              </tr>
              <tr class="evaluation-row" v-for="row in paginatedRows" :key="row.id">
                <td>{{ domainLabel('axe', row.axe) }}</td>
                <td>{{ row.menace_lib }}</td>
                <td>{{ domainLabel('level', row.niveau) }}</td>
                <td>{{ row.province }}</td>
                <td>{{ row.entite }}</td>
                <td>{{ row.periode }}</td>
                <td>{{ row.score }}%</td>
                <td>
                  <span class="score-badge" :class="evaluationState(row.etat).className">
                    {{ evaluationState(row.etat).label }}
                  </span>
                </td>
                <td>
                  <span
                    v-if="row.nonTraitees"
                    class="score-badge status-mid"
                    :title="t('evaluations.untreatedTitle', { count: row.nonTraitees })"
                  >
                    <i class="bi bi-exclamation-triangle"></i>
                    {{ tc('evaluations.untreated', row.nonTraitees) }}
                  </span>
                  <span v-else class="score-badge status-good">
                    <i class="bi bi-check2"></i>
                    {{ t('evaluations.complete') }}
                  </span>
                </td>
                <td class="text-end">
                  <RouterLink class="btn btn-sm btn-light table-action details-btn" type="button" :to="`/evaluation/${row.id}`">
                    <i class="bi bi-eye"></i>
                  </RouterLink>
                  <button
                    v-if="store.can('evaluation.delete')"
                    class="btn btn-sm btn-light table-action text-danger ms-1"
                    type="button"
                    :title="t('evaluations.delete')"
                    :aria-label="t('evaluations.delete')"
                    @click="removeEvaluation(row)"
                  >
                    <i class="bi bi-trash"></i>
                  </button>
                </td>
              </tr>
          </tbody>
        </table>
      </div>

      <nav
        v-if="needsPagination"
        class="evaluations-pagination d-flex flex-wrap justify-content-between align-items-center gap-2 mt-3"
        :aria-label="t('evaluations.paginationAria')"
      >
        <small class="text-secondary">
          {{ t('evaluations.paginationSummary', { first: firstIndex, last: lastIndex, total: filteredDataTable.length }) }}
        </small>
        <ul class="pagination pagination-sm mb-0">
          <li class="page-item" :class="{ disabled: currentPage === 1 }">
            <button class="page-link" type="button" :aria-label="t('evaluations.previousPage')" @click="goTo(currentPage - 1)">
              <i class="bi bi-chevron-left"></i>
            </button>
          </li>
          <template v-for="page in visiblePages" :key="page">
            <li v-if="typeof page === 'string'" class="page-item disabled" aria-hidden="true">
              <span class="page-link">&hellip;</span>
            </li>
            <li v-else class="page-item" :class="{ active: page === currentPage }" :aria-current="page === currentPage ? 'page' : undefined">
              <button class="page-link" type="button" @click="goTo(page)">{{ page }}</button>
            </li>
          </template>
          <li class="page-item" :class="{ disabled: currentPage === totalPages }">
            <button class="page-link" type="button" :aria-label="t('evaluations.nextPage')" @click="goTo(currentPage + 1)">
              <i class="bi bi-chevron-right"></i>
            </button>
          </li>
        </ul>
      </nav>
    </div>
  </section>
  
</template>