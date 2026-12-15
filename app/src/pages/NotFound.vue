<template>
  <main class="py-5">
    <div class="card text-center">
      <div class="card-body py-5">
        <span class="display-4 d-block mb-3"><i class="bi bi-compass text-secondary"></i></span>
        <h1 class="h4 mb-2">{{ t('notFound.title') }}</h1>
        <p class="text-secondary mb-0">{{ t('notFound.text') }}</p>
        <RouterLink class="btn btn-primary mt-4" to="/">
          <i class="bi bi-house me-1"></i> {{ t('notFound.back') }}
        </RouterLink>
      </div>
    </div>
  </main>
</template>

<script setup>
import { t } from '../i18n'
</script>
