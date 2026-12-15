<script setup>
// ---------------------------------------------------------------
// CARTE INTERACTIVE DE LA RDC — dashboard
// ---------------------------------------------------------------
//   Une province est colorée selon le score global consolidé de TOUTES
//   ses évaluations courantes pour la menace et l'axe sélectionnés :
//     < 65      : rouge
//     65 – 85   : jaune
//     > 85      : vert
//     aucune    : gris
//   Le « Niveau Central », non géographique, est symbolisé par une étoile
//   à gauche de la carte. Un clic ouvre la fiche des scores par niveau.
//   Aucune tuile, aucun service cartographique en ligne : les tracés SVG
//   sont embarqués dans src/fixture/rdc-provinces.js.
// ---------------------------------------------------------------
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useStore } from '../../store'
import { useCurrentEvaluations } from '../../consolidation'
import { useRefreshOnPull } from '../../refreshOnPull'
import { loadScopedEvaluations } from '../../scope'
import { t, tc } from '../../i18n'
import { RDC_PROVINCES, MAP_WIDTH, MAP_HEIGHT } from '../../fixture/rdc-provinces'

const store = useStore()
const evaluations = ref([])
const selected = ref(null)   // nom de province ou 'Niveau Central'

// Évaluations courantes restreintes à l'axe et à la menace actifs.
const matching = useCurrentEvaluations(evaluations, evaluation =>
  (!store.STATES.axe || evaluation.axe === store.STATES.axe) &&
  (!store.STATES.menace_id || String(evaluation.menace_id) === String(store.STATES.menace_id))
)

const COLORS = {
  low: '#dc3545',
  mid: '#ed8f03',
  high: '#198754',
  none: '#cfd6df'
}

// Groupement par province (le « Niveau Central » est traité comme une
// province virtuelle, mais affiché hors carte sous forme d'étoile).
const grouped = computed(() => {
  const map = new Map()
  for (const evaluation of matching.value) {
    const name = String(evaluation.province ?? '').trim()
    if (!name) continue
    if (!map.has(name)) map.set(name, [])
    map.get(name).push(evaluation)
  }
  return map
})

const average = rows => {
  const scores = (rows || [])
    .map(row => Number(row.score))
    .filter(score => Number.isFinite(score))
  if (scores.length === 0) return null
  return Math.round(scores.reduce((total, score) => total + score, 0) / scores.length)
}

const scoreOf = name => average(grouped.value.get(name))

const stateOf = score => {
  if (score === null) return { color: COLORS.none, label: t('home.band.none'), css: 'is-none' }
  if (score < 65) return { color: COLORS.low, label: t('home.band.low', { score }), css: 'is-low' }
  if (score <= 85) return { color: COLORS.mid, label: t('home.band.mid', { score }), css: 'is-mid' }
  return { color: COLORS.high, label: t('home.band.high', { score }), css: 'is-high' }
}

const colorOf = name => stateOf(scoreOf(name)).color
const centralScore = computed(() => scoreOf('Niveau Central'))

// Libellés courts pour ne pas encombrer les petites provinces.
const SHORT_NAMES = {
  'Bas Uele': 'B. Uele',
  'Haut Uele': 'H. Uele',
  'Haut Katanga': 'H. Katanga',
  'Haut Lomami': 'H. Lomami',
  'Kongo Central': 'Kongo C.',
  'Kasai Central': 'Kasai C.',
  'Kasai Oriental': 'Kasai O.',
  'Nord Kivu': 'N. Kivu',
  'Sud Kivu': 'S. Kivu',
  'Nord Ubangi': 'N. Ubangi',
  'Sud Ubangi': 'S. Ubangi',
  'Maindombe': 'Mai-Ndombe'
}
const shortName = name => SHORT_NAMES[name] || name

// Étoile du Niveau Central (5 branches), centrée à gauche de la carte.
const starPath = (cx, cy, outer = 26, inner = 11) => {
  let d = ''
  for (let i = 0; i < 10; i++) {
    const radius = i % 2 === 0 ? outer : inner
    const angle = -Math.PI / 2 + i * Math.PI / 5
    d += `${i ? 'L' : 'M'}${(cx + radius * Math.cos(angle)).toFixed(1)},${(cy + radius * Math.sin(angle)).toFixed(1)}`
  }
  return d + 'Z'
}
const STAR_PATH = starPath(-55, 300)
const VIEW_BOX = `-110 0 ${MAP_WIDTH + 130} ${MAP_HEIGHT}`

const toggle = name => {
  selected.value = selected.value === name ? null : name
}

const onKey = (event, name) => {
  if (event.key === 'Enter' || event.key === ' ') {
    event.preventDefault()
    toggle(name)
  }
}

// Fiche détaillée : niveaux attendus en premier, puis ceux réellement
// présents (dont l'ESS, affiché seulement s'il existe dans la sélection).
const CORE_LEVELS = ['DPS', "Point d'Entrée", 'Zones de santé']
const EXTRA_LEVELS = ['Aire de santé', 'ESS']

const selectedRows = computed(() =>
  selected.value ? (grouped.value.get(selected.value) || []) : []
)

const detailRows = computed(() => {
  const rows = selectedRows.value
  const build = level => {
    const levelRows = rows.filter(row => row.niveau === level)
    const score = average(levelRows)
    return { level, score, count: levelRows.length, ...stateOf(score) }
  }
  const levels = [...CORE_LEVELS, ...EXTRA_LEVELS.filter(level =>
    rows.some(row => row.niveau === level)
  )]
  return levels.map(build)
})

const selectedScore = computed(() => scoreOf(selected.value))
const selectedState = computed(() => stateOf(selectedScore.value))

const filterOnProvince = () => {
  if (selected.value) store.STATES.province = selected.value
}

// Relecture après un pull et au retour dans l'onglet : la synchro
// automatique peut avoir rapatrié de nouvelles évaluations.
const loadEvaluations = async () => {
  evaluations.value = await loadScopedEvaluations(store.currentUser)
}

onMounted(async () => {
  await loadEvaluations()
  window.addEventListener('focus', loadEvaluations)
})
useRefreshOnPull(loadEvaluations)

onUnmounted(() => {
  window.removeEventListener('focus', loadEvaluations)
})
</script>

<template>
  <article class="card h-100">
    <div class="card-body">
      <div class="section-title">
        <i class="bi bi-geo-alt"></i>
        <h3>{{ t('home.mapTitle') }}</h3>
      </div>
      <div class="map-layout">
        <svg
          class="rdc-map"
          :viewBox="VIEW_BOX"
          role="img"
          :aria-label="t('home.mapAria')"
        >
          <!-- Niveau Central : étoile hors carte, à gauche -->
          <g
            class="map-star"
            :class="{ selected: selected === 'Niveau Central' }"
            role="button"
            tabindex="0"
            :aria-pressed="selected === 'Niveau Central'"
            @click="toggle('Niveau Central')"
            @keydown="onKey($event, 'Niveau Central')"
          >
            <title>{{ t('home.centralLine1') }} {{ t('home.centralLine2') }} — {{ stateOf(centralScore).label }}</title>
            <path :d="STAR_PATH" :fill="stateOf(centralScore).color" />
            <text x="-55" y="343" text-anchor="middle">{{ t('home.centralLine1') }}</text>
            <text x="-55" y="354" text-anchor="middle">{{ t('home.centralLine2') }}</text>
          </g>

          <!-- Provinces -->
          <path
            v-for="province in RDC_PROVINCES"
            :key="province.name"
            :d="province.path"
            class="province"
            :class="{ selected: selected === province.name }"
            :fill="colorOf(province.name)"
            role="button"
            tabindex="0"
            :aria-pressed="selected === province.name"
            @click="toggle(province.name)"
            @keydown="onKey($event, province.name)"
          >
            <title>{{ province.name }} — {{ stateOf(scoreOf(province.name)).label }}</title>
          </path>

          <!-- Libellés (non cliquables) -->
          <text
            v-for="province in RDC_PROVINCES"
            :key="`label-${province.name}`"
            class="province-label"
            :x="province.cx"
            :y="province.cy"
            text-anchor="middle"
            dominant-baseline="middle"
          >{{ shortName(province.name) }}</text>
        </svg>

        <!-- Fiche de détail -->
        <aside class="map-detail" :class="{ empty: !selected }">
          <template v-if="selected">
            <div class="d-flex align-items-start justify-content-between gap-2 mb-2">
              <div>
                <p class="small text-secondary mb-0">{{ t('common.province') }}</p>
                <h4 class="h6 mb-0">{{ selected }}</h4>
              </div>
              <button class="btn-close" type="button" :aria-label="t('home.mapClose')" @click="selected = null"></button>
            </div>

            <div class="detail-score mb-3" :style="{ '--score-color': selectedState.color }">
              <span class="detail-score-value">{{ selectedScore === null ? '—' : `${selectedScore}%` }}</span>
              <span class="small">{{ selectedState.label }}</span>
            </div>

            <div v-for="row in detailRows" :key="row.level" class="detail-level">
              <div class="d-flex justify-content-between small mb-1">
                <span>{{ row.level }}</span>
                <strong :style="{ color: row.color }">
                  {{ row.score === null ? '—' : `${row.score}%` }}
                </strong>
              </div>
              <div
                class="progress"
                role="progressbar"
                :aria-valuenow="row.score ?? 0"
                aria-valuemin="0"
                aria-valuemax="100"
                :aria-label="`Score ${row.level}`"
              >
                <div
                  class="progress-bar"
                  :style="{ width: `${row.score ?? 0}%`, backgroundColor: row.color }"
                ></div>
              </div>
              <small class="text-secondary">{{ tc('home.evaluationCount', row.count) }}</small>
            </div>

            <button class="btn btn-sm btn-outline-primary mt-3 w-100" type="button" @click="filterOnProvince">
              <i class="bi bi-funnel me-1"></i> {{ t('home.filterTable') }}
            </button>
          </template>

          <div v-else class="detail-placeholder">
            <i class="bi bi-cursor d-block mb-2"></i>
            <span>{{ t('home.mapPlaceholder') }}</span>
          </div>
        </aside>
      </div>

      <div class="map-legend mt-3">
        <span><i :style="{ background: COLORS.low }"></i> {{ t('home.legendLow') }}</span>
        <span><i :style="{ background: COLORS.mid }"></i> {{ t('home.legendMid') }}</span>
        <span><i :style="{ background: COLORS.high }"></i> {{ t('home.legendHigh') }}</span>
        <span><i :style="{ background: COLORS.none }"></i> {{ t('home.legendNone') }}</span>
      </div>
    </div>
  </article>
</template>

<style scoped>
.map-layout {
  display: flex;
  gap: 1rem;
  align-items: stretch;
}

/* Carte et fiche de détail se partagent la largeur à parts égales :
   chaque bloc occupe la moitié de la ligne (moins la gouttière). */
.rdc-map {
  flex: 1 1 0;
  width: auto;
  min-width: 0;
  height: auto;
  background: #f8fafc;
  border: 1px solid #e9eef6;
  border-radius: 8px;
}

.province,
.map-star {
  cursor: pointer;
  stroke: #ffffff;
  stroke-width: 1.1;
  transition: filter .15s ease, stroke-width .15s ease;
}

.province:hover,
.map-star:hover {
  filter: brightness(.92);
}

.province.selected,
.map-star.selected {
  stroke: #0d6efd;
  stroke-width: 2.6;
  filter: drop-shadow(0 0 3px rgba(13, 110, 253, .55));
}

.province:focus-visible,
.map-star:focus-visible {
  outline: none;
  stroke: #0d6efd;
  stroke-width: 3;
}

.province-label {
  font-size: 7px;
  fill: #3b4552;
  pointer-events: none;
  paint-order: stroke;
  stroke: rgba(255, 255, 255, .8);
  stroke-width: 1.6px;
}

.map-star text {
  font-size: 9px;
  fill: #3b4552;
  pointer-events: none;
}

.map-detail {
  flex: 1 1 0;
  min-width: 0;
  border: 1px solid #e9eef6;
  border-radius: 8px;
  padding: 1rem;
  background: #fff;
}

.map-detail.empty {
  display: flex;
  align-items: center;
  justify-content: center;
  text-align: center;
}

.detail-placeholder {
  color: var(--muted, #6c757d);
  font-size: .9rem;
}

.detail-placeholder i {
  font-size: 1.6rem;
}

.detail-score {
  display: flex;
  align-items: baseline;
  gap: .5rem;
  border-left: 4px solid var(--score-color);
  padding-left: .6rem;
}

.detail-score-value {
  font-size: 1.5rem;
  font-weight: bold;
  color: var(--score-color);
}

.detail-level {
  margin-bottom: .75rem;
}

.detail-level .progress {
  height: 8px;
}

.map-legend {
  display: flex;
  flex-wrap: wrap;
  gap: .75rem 1rem;
  font-size: .78rem;
  color: #495057;
}

.map-legend span {
  display: inline-flex;
  align-items: center;
  gap: .35rem;
}

.map-legend i {
  display: inline-block;
  width: 12px;
  height: 12px;
  border-radius: 3px;
}

@media (max-width: 991px) {
  .map-layout { flex-direction: column; }
  .map-detail { flex: 1 1 auto; }
}
</style>
