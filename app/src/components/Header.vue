<template><header class="page-header mb-4">
  <div>
    <p class="eyebrow mb-1">{{ t('dashboard.eyebrow') }}</p>
    <h1 class="h4 mb-1">{{ t('dashboard.title') }}</h1>
    <p class="text-secondary mb-0">{{ t('dashboard.subtitle') }}</p>
  </div>
  <slot></slot>
</header></template>
<script setup>
import { t } from '../i18n'
</script>
