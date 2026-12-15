<script setup>
// Sélecteur de langue partagé : barre de navigation et pages d'auth.
import { computed } from 'vue'
import LangFlag from './LangFlag.vue'
import { SUPPORTED_LOCALES, locale, setLocale, t } from '../i18n'

const current = computed(() =>
  SUPPORTED_LOCALES.find(item => item.code === locale.value) || SUPPORTED_LOCALES[0]
)

const choose = code => setLocale(code)
</script>

<template>
  <div class="dropdown lang-menu">
    <button
      class="btn btn-sm btn-light dropdown-toggle lang-toggle"
      type="button"
      data-bs-toggle="dropdown"
      aria-expanded="false"
      :aria-label="t('nav.language', { name: current.name })"
    >
      <LangFlag :code="current.code" />
      <span class="lang-name">{{ current.name }}</span>
    </button>
    <ul class="dropdown-menu dropdown-menu-end shadow-sm">
      <li v-for="language in SUPPORTED_LOCALES" :key="language.code">
        <button
          class="dropdown-item d-flex align-items-center gap-2"
          :class="{ active: language.code === locale }"
          type="button"
          @click="choose(language.code)"
        >
          <LangFlag :code="language.code" />
          <span>{{ language.name }}</span>
          <i v-if="language.code === locale" class="bi bi-check-lg ms-auto"></i>
        </button>
      </li>
    </ul>
  </div>
</template>
