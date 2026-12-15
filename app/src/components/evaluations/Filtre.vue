<template>
    <section class="card evaluation-filters mb-3">
      <div class="card-body">
        <div class="section-title">
          <i class="bi bi-funnel"></i>
          <h3>{{ t('filters.title') }}</h3>
        </div>
        <div class="evaluation-filter-grid">
          <div>
            <label class="form-label" for="filterMenace">{{ t('common.threat') }}</label>
            <select class="form-select" id="filterMenace" :value="menaceFilter" @change="emit('update:menaceFilter', $event.target.value)">
                <option value="">{{ t('filters.allThreats') }}</option>
                <option v-for="menace in menaces" :key="menace.id" :value="menace.id">{{ menace.lib }}</option>
            </select>
          </div>
          <div>
            <label class="form-label" for="filterLevel">{{ t('common.level') }}</label>
            <select class="form-select" v-model="store.STATES.niveau">
                <option value="">{{ t('filters.allLevels') }}</option>
                <option v-for="(level, i) in store.CONSTANTES.niveau" :key="`niveau-${i}`" :value="level">{{ domainLabel('level', level) }}</option>
            </select>
          </div>
          <div>
            <label class="form-label" for="filterProvince">{{ t('common.province') }}</label>
            <select class="form-select" :value="provinceFilter" @change="emit('update:provinceFilter', $event.target.value)">
              <option v-if="!provinceLocked" value="">{{ t('filters.allProvinces') }}</option>
              <option v-for="(province, i) in provinceOptions" :key="`province-${i}`" :value="province">{{ province }}</option>
            </select>
          </div>
          <div>
            <label class="form-label" for="filterEntity">{{ t('common.entity') }}</label>
            <select class="form-select" id="filterEntity" v-model="store.STATES.entite" :disabled="EntiteDisabled">
              <option value="">{{ t('filters.allEntities') }}</option>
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
            {{ t('filters.currentOnly') }}
          </label>
        </div>
        <small class="text-secondary">
          {{ t('filters.currentHelp') }}
        </small>
      </div>
    </section>
</template>

<script setup>
import { useStore } from '../../store';
import { computed, watch } from 'vue';
import { provinceScope, scopedProvinces } from '../../scope';
import { t, domainLabel } from '../../i18n';

const store = useStore()
const provinceOptions = computed(() => scopedProvinces(store.currentUser, store.provinces))
const provinceLocked = computed(() => provinceScope(store.currentUser) !== null)
const normalizeAxe = axe => ['Hopital', "Hôpital préparé", 'Hopitaux'].includes(axe) ? 'Hopitaux' : axe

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

const activeAxe = computed(() => props.axeFilter || store.STATES.axe || 'Global')

const entites = computed(() => [...new Set(
  props.evaluations
    .map(evaluation => evaluation.entite)
    .filter(Boolean)
)].sort((first, second) => first.localeCompare(second)))

const menaces = computed(() => {
  const seen = new Map()
  props.evaluations.forEach(evaluation => {
    if (activeAxe.value && normalizeAxe(evaluation.axe) !== normalizeAxe(activeAxe.value)) return
    const id = evaluation.menace_id || evaluation.menace_lib
    if (id && !seen.has(id)) {
      seen.set(id, { lib: evaluation.menace_lib || id, axe: evaluation.axe || '' })
    }
  })
  const entries = [...seen.entries()].map(([id, { lib, axe }]) => ({ id, lib, axe }))
  const labelFor = ({ lib, axe }) => {
    const duplicated = entries.filter(other => other.lib === lib).length > 1
    return duplicated && axe ? `${lib} (${domainLabel('axe', axe)})` : lib
  }
  return entries
    .map(entry => ({ ...entry, lib: labelFor(entry) }))
    .sort((first, second) => first.lib.localeCompare(second.lib))
})

// Si la menace filtrée n'appartient pas au nouvel axe sélectionné, on
// réinitialise le filtre menace sur « Toutes les menaces ».
watch(menaces, availableMenaces => {
  if (!props.menaceFilter) return
  const exists = availableMenaces.some(menace => String(menace.id) === String(props.menaceFilter))
  if (!exists) emit('update:menaceFilter', '')
})

const EntiteDisabled = computed(() => ['Provinces'].includes(store.STATES.niveau))
</script>
