<script setup>
// Bouton flotant semi-transparent : remontée rapide en haut de la page.
// Masqué tant que la page n'est pas défilée, pour ne pas masquer le footer.
import { onMounted, onBeforeUnmount, ref } from 'vue'
import { t } from '../i18n'

const visible = ref(false)
const SEUIL = 240

const onScroll = () => {
  visible.value = window.scrollY > SEUIL
}

const toTop = () => {
  window.scrollTo({ top: 0, behavior: 'smooth' })
}

onMounted(() => {
  onScroll()
  window.addEventListener('scroll', onScroll, { passive: true })
})

onBeforeUnmount(() => {
  window.removeEventListener('scroll', onScroll)
})
</script>

<template>
  <button
    v-show="visible"
    class="btn back-to-top"
    type="button"
    :title="t('common.backToTop')"
    :aria-label="t('common.backToTop')"
    @click="toTop"
  >
    <i class="bi bi-arrow-up"></i>
  </button>
</template>
