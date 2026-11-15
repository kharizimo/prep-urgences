<script setup>
// Drapeaux en SVG inline : nets à toute résolution, sans requête réseau
// (l'application est prévue pour fonctionner hors ligne) et sans dépendre
// du rendu des drapeaux emoji, peu fiable sur Windows.
const props = defineProps({
  code: { type: String, required: true }
})
</script>

<template>
  <!-- France : trois bandes verticales bleu / blanc / rouge -->
  <svg v-if="props.code === 'fr'" class="lang-flag" viewBox="0 0 3 2" role="img" aria-label="Fran&ccedil;ais">
    <rect width="1" height="2" fill="#002395" />
    <rect x="1" width="1" height="2" fill="#fff" />
    <rect x="2" width="1" height="2" fill="#ed2939" />
  </svg>

  <!-- Royaume-Uni : Union Jack simplifié (croix + sautoir) -->
  <svg v-else-if="props.code === 'en'" class="lang-flag" viewBox="0 0 60 30" role="img" aria-label="English">
    <rect width="60" height="30" fill="#012169" />
    <path d="M0 0 60 30M60 0 0 30" stroke="#fff" stroke-width="7" />
    <path d="M0 0 60 30M60 0 0 30" stroke="#c8102e" stroke-width="3" />
    <path d="M30 0v30M0 15h60" stroke="#fff" stroke-width="10" />
    <path d="M30 0v30M0 15h60" stroke="#c8102e" stroke-width="6" />
  </svg>

  <!-- Espagne : bandes rouge / jaune (double hauteur) / rouge -->
  <svg v-else class="lang-flag" viewBox="0 0 3 2" role="img" aria-label="Espa&ntilde;ol">
    <rect width="3" height=".5" fill="#aa151b" />
    <rect y=".5" width="3" height="1" fill="#f1bf00" />
    <rect y="1.5" width="3" height=".5" fill="#aa151b" />
  </svg>
</template>
