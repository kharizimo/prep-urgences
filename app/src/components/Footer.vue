<template><footer class="app-footer">
  <div class="container d-flex flex-wrap align-items-center gap-2">
    <span class="me-auto">{{ t('footer.project') }}</span>
    <RouterLink v-if="store.isLoggedIn && store.can('remote.view')" class="btn btn-sm btn-light" to="/remote">
      <i class="bi bi-cloud-arrow-up"></i>
      {{ t('nav.remote') }}
    </RouterLink>
    <SyncButton />
    <span>{{ t('footer.platform') }} <a href="https://www.rtsl.com/" target="_blank" rel="noopener noreferrer">RTSL</a></span>
  </div>
</footer></template>
<script setup>
import SyncButton from './footer/SyncButton.vue'
import { useStore } from '../store'
import { t } from '../i18n'

const store = useStore()
</script>
