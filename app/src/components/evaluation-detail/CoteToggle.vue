<script setup>
import { t, domainLabel } from '../../i18n'
const model = defineModel()
const statut = defineModel('statut')
defineProps({ code: String })
const key = crypto.randomUUID()

const selectNA = () => {
  model.value = null
  if (statut !== undefined) statut.value = ''
}

const selectCote = cote => {
  model.value = cote
  if (statut !== undefined) statut.value = null
}
</script>

<template>
  <div class="response-toggle btn-group" role="group" :aria-label="t('detail.coteAria', { code: code || '' })">
    <input
      :checked="model === null && statut === ''"
      type="radio"
      class="btn-check"
      :name="key"
      :id="`${key}_na`"
      autocomplete="off"
      @change="selectNA"
    >
    <label class="btn btn-outline-secondary" :for="`${key}_na`">{{ domainLabel('statut', '') }}</label>

    <template v-for="cote in 5" :key="cote">
      <input
        :checked="model === cote"
        type="radio"
        class="btn-check"
        :name="key"
        :id="`${key}_${cote}`"
        autocomplete="off"
        @change="selectCote(cote)"
      >
      <label class="btn btn-outline-primary" :for="`${key}_${cote}`">{{ cote }}</label>
    </template>
  </div>
</template>
