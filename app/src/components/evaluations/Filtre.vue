<template>
    <section class="card evaluation-filters mb-3">
      <div class="card-body">
        <div class="section-title">
          <i class="bi bi-funnel"></i>
          <h3>Filtres</h3>
        </div>
        <div class="evaluation-filter-grid">
          <div>
            <label class="form-label" for="filterMenace">Menace</label>
            <select class="form-select" id="filterMenace" :value="menaceFilter" @change="emit('update:menaceFilter', $event.target.value)">
                <option value="">Toutes les menaces</option>
                <option v-for="menace in menaces" :key="menace.id" :value="menace.id">{{ menace.lib }}</option>
            </select>
          </div>
          <div>
            <label class="form-label" for="filterLevel">Niveau</label>
            <select class="form-select" v-model="store.STATES.niveau">
                <option value="">Toutes les niveaux</option>
                <option v-for="(t, i) in store.CONSTANTES.niveau" :key="`niveau-${i}`" :value="t">{{ t }}</option>
            </select>
          </div>
          <div>
            <label class="form-label" for="filterProvince">Province</label>
            <select class="form-select" :value="provinceFilter" @change="emit('update:provinceFilter', $event.target.value)">
              <option value="">Toutes les provinces</option>
              <option v-for="(t, i) in store.provinces" :key="`province-${i}`" :value="t">{{ t }}</option>
            </select>
          </div>
          <div>
            <label class="form-label" for="filterEntity">Entit&eacute;</label>
            <select class="form-select" id="filterEntity" v-model="store.STATES.entite" :disabled="EntiteDisabled">
              <option value="">Toutes les entit&eacute;s</option>
              <option v-for="entite in entites" :key="entite" :value="entite">{{ entite }}</option>
            </select>
          </div>
        </div>
      </div>
      <div class="card-footer evaluation-filters-footer">
        <div class="form-check evaluations-current-check">
          <input
            id="evaluationCurrentOnly"
            class="form-check-input"
            type="checkbox"
            :checked="currentOnly"
            @change="emit('update:currentOnly', $event.target.checked)"
          >
          <label class="form-check-label" for="evaluationCurrentOnly">
            Évaluations courantes uniquement
          </label>
        </div>
        <small class="text-secondary">
          N'afficher que la version validée la plus récente pour chaque axe, menace, province, niveau et entité.
        </small>
      </div>
    </section>
</template>

<script setup>
import { useStore } from '../../store';
import { computed } from 'vue';

const store = useStore()
const props = defineProps({
  evaluations: {
    type: Array,
    default: () => []
  },
  menaceFilter: {
    type: String,
    default: ''
  },
  axeFilter: {
    type: String,
    default: ''
  },
  provinceFilter: {
    type: String,
    default: ''
  },
  currentOnly: {
    type: Boolean,
    default: false
  }
})
const emit = defineEmits(['update:menaceFilter', 'update:provinceFilter', 'update:currentOnly'])

const axes = ['Global', 'Hopitaux', 'Rapide']

const entites = computed(() => [...new Set(
  props.evaluations
    .map(evaluation => evaluation.entite)
    .filter(Boolean)
)].sort((first, second) => first.localeCompare(second)))

const menaces = computed(() => {
  const seen = new Map()
  props.evaluations.forEach(evaluation => {
    const id = evaluation.menace_id || evaluation.menace_lib
    if (id && !seen.has(id)) {
      seen.set(id, { lib: evaluation.menace_lib || id, axe: evaluation.axe || '' })
    }
  })
  const entries = [...seen.entries()].map(([id, { lib, axe }]) => ({ id, lib, axe }))
  const labelFor = ({ lib, axe }) => {
    const duplicated = entries.filter(other => other.lib === lib).length > 1
    return duplicated && axe ? `${lib} (${axe})` : lib
  }
  return entries
    .map(entry => ({ ...entry, lib: labelFor(entry) }))
    .sort((first, second) => first.lib.localeCompare(second.lib))
})

const EntiteDisabled = computed(() => ['Provinces'].includes(store.STATES.niveau))



</script>
    
