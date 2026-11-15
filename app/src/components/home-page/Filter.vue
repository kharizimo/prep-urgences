<template><div class="province-filter">
  <label for="provinceFilter">Province</label>
  <select v-model="store.STATES.province" class="form-select" id="provinceFilter" aria-label="Filtrer par province">
    <option v-if="provinces.length === 0" value="" disabled>
      Aucune province avec une &eacute;valuation pour cet axe
    </option>
    <option v-for="(province, index) in provinces" :key="`home-province-${index}`" :value="province">
      {{ province }}
    </option>
  </select>
</div></template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { db } from '../../db'
import { useStore } from '../../store'
import { latestValidEvaluations } from '../../consolidation'

const store = useStore()
const evaluations = ref([])
const loaded = ref(false)

const evaluatedProvinces = computed(() => new Set(
  latestValidEvaluations(evaluations.value)
    .filter(evaluation => !store.STATES.axe || evaluation.axe === store.STATES.axe)
    .map(evaluation => String(evaluation.province ?? '').trim())
    .filter(Boolean)
))

const provinces = computed(() => {
  const available = evaluatedProvinces.value
  const central = available.has('Niveau Central') ? ['Niveau Central'] : []
  const referenced = store.provinces.filter(province =>
    province !== 'Niveau Central' && available.has(province)
  )
  const unreferenced = [...available]
    .filter(province => province !== 'Niveau Central' && !store.provinces.includes(province))
    .sort((a, b) => a.localeCompare(b, 'fr'))

  return [...central, ...referenced, ...unreferenced]
})

watch([provinces, loaded], ([availableProvinces, isLoaded]) => {
  if (isLoaded && !availableProvinces.includes(store.STATES.province)) {
    store.STATES.province = availableProvinces[0] || ''
  }
}, { immediate: true })

onMounted(async () => {
  // Sélection par défaut : « Niveau Central » (première option du filtre).
  if (!store.STATES.province) {
    store.STATES.province = 'Niveau Central'
  }
  evaluations.value = await db.evaluations.toArray()
  loaded.value = true
})
</script>