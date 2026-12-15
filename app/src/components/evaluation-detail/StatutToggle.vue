<template><div class="response-toggle btn-group" role="group" :aria-label="t('detail.responseAria')">
  <input v-model="model" type="radio" class="btn-check" :name="`${key}`" :id="`${key}_oui`" value="OUI" autocomplete="off">
  <label class="btn btn-outline-success" :for="`${key}_oui`">{{ domainLabel('statut', 'OUI') }}</label>
  <input v-model="model" type="radio" class="btn-check" :name="`${key}`" :id="`${key}_non`" value="NON" autocomplete="off">
  <label class="btn btn-outline-danger" :for="`${key}_non`">{{ domainLabel('statut', 'NON') }}</label>
  <input v-model="model" type="radio" class="btn-check" :name="`${key}`" :id="`${key}_na`" value="" autocomplete="off">
  <label class="btn btn-outline-secondary" :for="`${key}_na`">{{ domainLabel('statut', '') }}</label>
</div></template>
<script setup>
import { t, domainLabel } from '../../i18n'
const key = crypto.randomUUID()
const model = defineModel()
</script>
