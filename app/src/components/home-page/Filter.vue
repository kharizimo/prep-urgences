<template><div class="province-filter">
  <label for="provinceFilter">{{ t('common.province') }}</label>
  <select v-model="store.STATES.province" class="form-select" id="provinceFilter" :aria-label="t('home.provinceFilterAria')">
    <option v-if="provinces.length === 0" value="" disabled>
      {{ t('home.noProvince') }}
    </option>
    <option
      v-for="(province, index) in provinces"
      :key="`home-province-${index}`"
      :value="province"
      :disabled="!isSelectable(province)"
    >
      {{ province }}
    </option>
  </select>
</div></template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useStore } from '../../store'
import { useCurrentEvaluations } from '../../consolidation'
import { useRefreshOnPull } from '../../refreshOnPull'
import { loadScopedEvaluations, provinceScope } from '../../scope'
import { t } from '../../i18n'

const store = useStore()
const evaluations = ref([])
const loaded = ref(false)

// Ref computed des évaluations courantes pour l'axe sélectionné.
const axeEvaluations = useCurrentEvaluations(evaluations, evaluation =>
  !store.STATES.axe || evaluation.axe === store.STATES.axe
)

const evaluatedProvinces = computed(() => new Set(
  axeEvaluations.value
    .map(evaluation => String(evaluation.province ?? '').trim())
    .filter(Boolean)
))

// Liste complète des provinces : toutes celles du référentiel, qu'elles
// aient ou non une évaluation pour l'axe courant. Les provinces trouvées
// uniquement dans les évaluations (hors référentiel) restent ajoutées en
// fin de liste pour ne rien masquer.
const provinces = computed(() => {
  // Compte rattaché à une province : le sélecteur ne propose que celle-ci.
  if (provinceScope(store.currentUser) !== null) {
    return [String(store.currentUser?.province ?? '')]
  }
  const central = ['Niveau Central']
  const referenced = store.provinces.filter(province => province !== 'Niveau Central')
  const unreferenced = [...evaluatedProvinces.value]
    .filter(province => province !== 'Niveau Central' && !store.provinces.includes(province))
    .sort((a, b) => a.localeCompare(b, 'fr'))

  return [...central, ...referenced, ...unreferenced]
})

// Une province n'est sélectionnable que si elle porte au moins une
// évaluation validée (courante) pour l'axe actif.
const isSelectable = province => evaluatedProvinces.value.has(province)

const selectableProvinces = computed(() =>
  provinces.value.filter(province => isSelectable(province))
)

watch([provinces, selectableProvinces, loaded], ([, availableProvinces, isLoaded]) => {
  if (provinceScope(store.currentUser) !== null) {
    store.STATES.province = String(store.currentUser?.province ?? '')
    return
  }
  // On évite de conserver une sélection désactivée : dès qu'une province
  // évaluée existe, on bascule dessus.
  if (isLoaded && !availableProvinces.includes(store.STATES.province) && availableProvinces.length > 0) {
    store.STATES.province = availableProvinces[0]
  }
}, { immediate: true })

const load = async () => {
  // Un compte provincial démarre sur sa province ; les autres sur le
  // niveau central (première option du filtre).
  if (provinceScope(store.currentUser) !== null) {
    store.STATES.province = String(store.currentUser?.province ?? '')
  } else if (!store.STATES.province) {
    store.STATES.province = 'Niveau Central'
  }
  evaluations.value = await loadScopedEvaluations(store.currentUser)
  loaded.value = true
}

onMounted(load)
useRefreshOnPull(load)
</script>