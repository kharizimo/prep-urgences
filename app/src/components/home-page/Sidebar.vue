<template>
  <article class="card home-threats-card">
    <div class="card-body">
      <div class="section-title">
        <i class="bi bi-virus2"></i>
        <h3>{{ t('home.threatsTitle') }}</h3>
      </div>
      <div class="threat-list" id="threatList" :aria-label="t('home.threatsAria')">
        <div v-if="threats.length === 0" class="text-secondary">{{ t('home.noEvaluation') }}</div>
        <button
          v-for="threat in threats"
          :key="threat.id"
          class="threat-item"
          :class="{ active: String(store.STATES.menace_id) === String(threat.id) }"
          type="button"
          :disabled="threat.count === 0"
          :aria-pressed="String(store.STATES.menace_id) === String(threat.id)"
          @click="selectThreat(threat)"
        >
          <span>
            <strong>{{ threat.name }}</strong>
            <small>{{ tc('home.evaluationCount', threat.count) }}</small>
          </span>
        </button>
      </div>
    </div>
  </article>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { db } from '../../db'
import { useStore } from '../../store'
import { useCurrentEvaluations } from '../../consolidation'
import { useRefreshOnPull } from '../../refreshOnPull'
import { loadScopedEvaluations, matchesProvinceFilter } from '../../scope'
import { t, tc } from '../../i18n'

const store = useStore()
const evaluations = ref([])
const menaces = ref([])

// Les fixtures utilisent « Hopitaux », d'autres libellés historiques
// « Hopital » : on aligne les deux avant comparaison.
const normalizeAxe = axe => ['Hopital', "Hôpital préparé", 'Hopitaux'].includes(axe) ? 'Hopitaux' : axe

// Ref computed : ne conserve que les évaluations courantes, c'est-à-dire
// la plus récemment validée pour chaque axe / menace / province / niveau /
// entité, puis on applique les filtres de l'écran.
const matchingEvaluations = useCurrentEvaluations(evaluations, evaluation =>
  matchesProvinceFilter(evaluation, store.STATES.province) &&
  (!store.STATES.axe || normalizeAxe(evaluation.axe) === normalizeAxe(store.STATES.axe)) &&
  !!evaluation.menace_lib
)

// Menaces du référentiel pour l'axe sélectionné, qu'elles aient ou non
// une évaluation. Une évaluation dont la menace n'existe plus dans le
// référentiel est conservée en fin de liste pour ne rien masquer.
const threats = computed(() => {
  const counts = new Map()
  matchingEvaluations.value.forEach(evaluation => {
    const id = evaluation.menace_id || evaluation.menace_lib
    if (!id) return
    counts.set(String(id), (counts.get(String(id)) || 0) + 1)
  })

  const list = menaces.value
    .filter(menace => menace.deleted !== true)
    .filter(menace => !store.STATES.axe || normalizeAxe(menace.axe) === normalizeAxe(store.STATES.axe))
    .map(menace => ({
      id: menace.id,
      name: menace.lib,
      count: counts.get(String(menace.id)) || 0
    }))

  const known = new Set(list.map(threat => String(threat.id)))
  matchingEvaluations.value.forEach(evaluation => {
    const id = evaluation.menace_id || evaluation.menace_lib
    if (!id || known.has(String(id))) return
    known.add(String(id))
    list.push({
      id,
      name: evaluation.menace_lib || id,
      count: counts.get(String(id)) || 0
    })
  })

  return list.sort((first, second) => String(first.name).localeCompare(String(second.name), 'fr'))
})

const selectThreat = (threat) => {
  // Une menace sans évaluation validée reste affichée mais désactivée.
  if (threat.count === 0) return
  store.STATES.menace_id = threat.id
}

watch(threats, currentThreats => {
  if (currentThreats.length === 0) return
  const selectedThreat = currentThreats.find(threat =>
    String(threat.id) === String(store.STATES.menace_id)
  )

  // La sélection courante reste valable tant qu'elle porte au moins une
  // évaluation validée pour la province et l'axe actifs.
  if (selectedThreat && selectedThreat.count > 0) return

  const firstActiveThreat = currentThreats.find(threat => threat.count > 0)
  if (firstActiveThreat) {
    selectThreat(firstActiveThreat)
  } else {
    // Aucune menace évaluée pour cette sélection : aucune menace active.
    store.STATES.menace_id = ''
  }
}, { immediate: true })

const load = async () => {
  const [evaluationRows, menaceRows] = await Promise.all([
    loadScopedEvaluations(store.currentUser),
    db.menaces.toArray()
  ])
  evaluations.value = evaluationRows
  menaces.value = menaceRows
}

onMounted(load)
useRefreshOnPull(load)
</script>

<style scoped>
/* Desktop : la carte est positionnée par HomePage.vue pour épouser la
   hauteur exacte des sections voisines. Ici on ne fait que répartir cette
   hauteur : l'en-tête reste fixe et la liste occupe le reste en défilant. */
.home-threats-card .card-body {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  min-height: 0;
  overflow: hidden;
}

.home-threats-card .threat-list {
  align-content: start;
  flex: 1 1 auto;
  grid-auto-rows: 76px;
  max-height: none;
  min-height: 0;
  overflow-y: auto;
  overscroll-behavior: contain;
  padding-right: .35rem;
  scrollbar-color: #b8c4d4 transparent;
  scrollbar-width: thin;
}

/* Hauteur fixe pour chaque menace : une liste courte ne s'étire pas pour
   remplir la carte, et les libellés longs sont limités à deux lignes. */
.home-threats-card .threat-item {
  height: 100%;
  min-height: 0;
  overflow: hidden;
  padding-block: .6rem;
}

.home-threats-card .threat-item strong {
  display: -webkit-box;
  line-height: 1.25;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  line-clamp: 2;
}

.home-threats-card .threat-item small {
  line-height: 1.2;
}

/* Mobile / tablette : les sections sont empilées, on borne simplement la
   hauteur pour que la liste défile sans repousser les indicateurs trop loin. */
@media (max-width: 991.98px) {
  .home-threats-card {
    max-height: 70vh;
  }
}

.home-threats-card .threat-list::-webkit-scrollbar {
  width: 8px;
}

.home-threats-card .threat-list::-webkit-scrollbar-thumb {
  background: #b8c4d4;
  border-radius: 999px;
}

.home-threats-card .threat-list::-webkit-scrollbar-track {
  background: transparent;
}

/* Menaces sans évaluation validée : visibles mais non sélectionnables. */
.home-threats-card .threat-item:disabled {
  background: #f8fafc;
  border-color: #e9eef6;
  box-shadow: none;
  cursor: not-allowed;
  opacity: .55;
  transform: none;
}

.home-threats-card .threat-item:disabled:hover {
  box-shadow: none;
  transform: none;
}
</style>