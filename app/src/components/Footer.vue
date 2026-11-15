<template><footer class="app-footer">
  <div class="container d-flex flex-wrap align-items-center gap-2">
    <span class="me-auto">Projet de UG-PDSS © 2026</span>
    <RouterLink v-if="store.isLoggedIn && store.can('remote.view')" class="btn btn-sm btn-light" to="/remote">
      <i class="bi bi-cloud-arrow-up"></i>
      Remote
    </RouterLink>
    <SyncButton />
    <span>Plateforme sanitaires propulsé par <a href="https://www.rtsl.com/" target="_blank" rel="noopener noreferrer">RTSL</a></span>
  </div>
</footer></template>
<script setup>
import SyncButton from './footer/SyncButton.vue'
import { useStore } from '../store'

const store = useStore()
</script>
