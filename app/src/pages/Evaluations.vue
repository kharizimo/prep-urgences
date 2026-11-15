<script setup>
import Filtre from '../components/evaluations/Filtre.vue';
import FormView from '../components/evaluations/FormView.vue';
import { db } from '../db.js';
import { countExigencesNonTraitees } from '../completion.js';
import { computed, ref, onMounted } from 'vue';
import { useStore } from '../store';

const store = useStore()
const formToggle = ref(false)
const dataTable = ref([])
const search = ref('')
const menaceFilter = ref('')
const provinceFilter = ref('')
const normalizeAxe = axe => ['Hopital', "Hôpital préparé", 'Hopitaux'].includes(axe) ? 'Hopitaux' : axe

// État affiché : une évaluation non validée est « en cours ».
// La valeur stockée reste 'Brouillon' / 'Valide'.
const evaluationState = etat => etat === 'Valide'
  ? { label: 'Validé', className: 'status-good' }
  : { label: 'En cours', className: 'status-mid' }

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
  const evaluations = (await db.evaluations.toArray()).filter(evaluation => evaluation.deleted !== true)
  const nonTraitees = await loadCompletion(evaluations)
  dataTable.value = evaluations.map(evaluation => ({
    ...evaluation,
    nonTraitees: nonTraitees.get(evaluation.id) || 0
  }))
}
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
    const matchesProvince = !provinceFilter.value || evaluation.province === provinceFilter.value

    const matchesAxe = !currentAxe || normalizeAxe(evaluation.axe) === normalizeAxe(currentAxe)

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

    return matchesMenace && matchesAxe && matchesFilters && matchesProvince && matchesSearch
  })
})
onMounted(async()=>{
  await loadTable()
})
</script>

<template>
  <teleport to="#custom-btn">
    <button v-if="store.can('evaluation.create')" class="btn btn-success" type="button" @click="formToggle = !formToggle">Nouvelle evaluation</button>
  </teleport>
  <FormView v-show="formToggle" />
  <Filtre :evaluations="dataTable" :menace-filter="menaceFilter" :province-filter="provinceFilter" @update:menaceFilter="menaceFilter = $event" @update:provinceFilter="provinceFilter = $event" />
  <section class="card">
    <div class="card-body">
      <div class="evaluations-toolbar">
        <div class="section-title mb-0">
          <i class="bi bi-list-check"></i>
          <h3>Liste des evaluations</h3>
        </div>
        <div class="evaluations-search input-group">
          <span class="input-group-text"><i class="bi bi-search"></i></span>
          <input v-model="search" class="form-control" id="evaluationSearch" type="search" placeholder="Rechercher" aria-label="Rechercher une evaluation">
        </div>
      </div>
      <div class="table-responsive">
        <table class="table align-middle mb-0">
          <thead>
            <tr>
              <th>Axe</th>
              <th>Menace</th>
              <th>Niveau</th>
              <th>Province</th>
              <th>Entite</th>
              <th>Periode</th>
              <th class="text-end">Score</th>
              <th>&Eacute;tat</th>
              <th>Compl&eacute;tude</th>
              <th width="1%"></th>
            </tr>
          </thead>
          <tbody>
              <tr class="evaluation-row" v-for="t in filteredDataTable" :key="t.id">
                <td>{{ t.axe }}</td>
                <td>{{ t.menace_lib }}</td>
                <td>{{ t.niveau }}</td>
                <td>{{ t.province }}</td>
                <td>{{ t.entite }}</td>
                <td>{{ t.periode }}</td>
                <td>{{ t.score }}%</td>
                <td>
                  <span class="score-badge" :class="evaluationState(t.etat).className">
                    {{ evaluationState(t.etat).label }}
                  </span>
                </td>
                <td>
                  <span
                    v-if="t.nonTraitees"
                    class="score-badge status-mid"
                    :title="`${t.nonTraitees} exigence(s) non statuée(s) : validation bloquée`"
                  >
                    <i class="bi bi-exclamation-triangle"></i>
                    {{ t.nonTraitees }} non statu&eacute;e{{ t.nonTraitees > 1 ? 's' : '' }}
                  </span>
                  <span v-else class="score-badge status-good">
                    <i class="bi bi-check2"></i>
                    Compl&egrave;te
                  </span>
                </td>
                <td class="text-end">
                  <RouterLink class="btn btn-sm btn-light table-action details-btn" type="button" :to="`/evaluation/${t.id}`">
                    <i class="bi bi-eye"></i>
                  </RouterLink>
                </td>
              </tr>
          </tbody>
        </table>
      </div>
    </div>
  </section>
  
</template>