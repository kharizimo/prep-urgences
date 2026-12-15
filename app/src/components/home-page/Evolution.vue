<template>
  <article class="card">
    <div class="card-body">
      <div class="section-title justify-content-between flex-wrap gap-2">
        <span>
          <i class="bi bi-activity"></i>
          <h3>{{ t('home.evolutionTitle') }}</h3>
        </span>
        <small class="text-secondary">
          {{ selectionSummary }}
        </small>
      </div>

      <!-- Filtres de la série à suivre : Axe, Menace, Province, Niveau, Entité -->
      <div class="row g-2 mb-3 evolution-filters">
        <div class="col-12 col-sm-6 col-lg-2">
          <label class="form-label small mb-1" for="evoAxe">{{ t('common.axis') }}</label>
          <select id="evoAxe" v-model="selectedAxe" class="form-select form-select-sm">
            <option v-for="axe in axeOptions" :key="axe" :value="axe">
              {{ domainLabel('axe', axe) }}
            </option>
          </select>
        </div>

        <div class="col-12 col-sm-6 col-lg-3">
          <label class="form-label small mb-1" for="evoMenace">{{ t('common.threat') }}</label>
          <select id="evoMenace" v-model="selectedMenaceId" class="form-select form-select-sm" :disabled="!menaceOptions.length">
            <option v-if="!menaceOptions.length" value="">{{ t('home.noEvaluation') }}</option>
            <option v-for="m in menaceOptions" :key="m.id" :value="m.id">
              {{ m.lib }}
            </option>
          </select>
        </div>

        <div class="col-12 col-sm-6 col-lg-2">
          <label class="form-label small mb-1" for="evoProvince">{{ t('common.province') }}</label>
          <select id="evoProvince" v-model="selectedProvince" class="form-select form-select-sm" :disabled="!provinceOptions.length">
            <option v-if="!provinceOptions.length" value="">{{ t('home.noProvince') }}</option>
            <option v-for="prov in provinceOptions" :key="prov" :value="prov">
              {{ prov }}
            </option>
          </select>
        </div>

        <div class="col-12 col-sm-6 col-lg-2">
          <label class="form-label small mb-1" for="evoNiveau">{{ t('common.level') }}</label>
          <select id="evoNiveau" v-model="selectedNiveau" class="form-select form-select-sm" :disabled="!niveauOptions.length">
            <option v-if="!niveauOptions.length" value="">—</option>
            <option v-for="niv in niveauOptions" :key="niv" :value="niv">
              {{ domainLabel('level', niv) }}
            </option>
          </select>
        </div>

        <div class="col-12 col-sm-12 col-lg-3">
          <label class="form-label small mb-1" for="evoEntite">{{ t('common.entity') }}</label>
          <select id="evoEntite" v-model="selectedEntite" class="form-select form-select-sm" :disabled="!entiteOptions.length">
            <option v-if="!entiteOptions.length" value="">—</option>
            <option v-for="ent in entiteOptions" :key="ent" :value="ent">
              {{ ent || t('common.notProvided') }}
            </option>
          </select>
        </div>
      </div>

      <div v-if="points.length === 0" class="trend-empty text-center text-secondary py-4">
        <i class="bi bi-graph-up d-block mb-1 fs-4"></i>
        <span>{{ t('home.noEvaluation') }}</span>
      </div>

      <div v-else class="trend-chart" id="trendChart">
        <svg class="trend-svg" viewBox="0 0 760 220" role="img" :aria-label="t('home.evolutionAria')">
          <!-- Lignes horizontales de grille et graduations d'ordonnée (Score 0% à 100%) -->
          <g v-for="tick in yTicks" :key="tick.value">
            <line
              class="trend-grid"
              :x1="CHART.left"
              :y1="tick.y"
              :x2="CHART.right"
              :y2="tick.y"
              stroke="#eef2f7"
              stroke-dasharray="3 3"
            />
            <text
              :x="CHART.left - 8"
              :y="tick.y + 4"
              text-anchor="end"
              font-size="11"
              fill="#667085"
            >
              {{ tick.value }}%
            </text>
          </g>

          <!-- Axes (Abscisse = Temps, Ordonnée = Score) -->
          <line class="trend-axis" :x1="CHART.left" :y1="CHART.bottom" :x2="CHART.right" :y2="CHART.bottom"></line>
          <line class="trend-axis" :x1="CHART.left" :y1="CHART.top" :x2="CHART.left" :y2="CHART.bottom"></line>

          <!-- Courbe de progression -->
          <polyline
            v-if="points.length > 1"
            class="trend-line"
            :points="polylinePoints"
          ></polyline>

          <!-- Points d'évaluation -->
          <g
            v-for="pt in points"
            :key="pt.id"
            class="trend-point-group"
            role="button"
            tabindex="0"
            @click="goToEvaluation(pt.id)"
            @keydown.enter.prevent="goToEvaluation(pt.id)"
          >
            <title>{{ pt.dateLabel }} — {{ pt.score }}%</title>
            <circle
              class="trend-dot"
              :cx="pt.x"
              :cy="pt.y"
              r="5.5"
              :style="{ stroke: scoreColor(pt.score) }"
            ></circle>
            <text
              :x="pt.x"
              :y="Math.max(16, pt.y - 11)"
              text-anchor="middle"
              font-size="12"
              font-weight="700"
              :fill="scoreColor(pt.score)"
            >
              {{ pt.score }}%
            </text>
            <text
              :x="pt.x"
              :y="CHART.bottom + 20"
              text-anchor="middle"
              font-size="11"
              fill="#667085"
            >
              {{ pt.dateLabel }}
            </text>
          </g>
        </svg>
      </div>
    </div>
  </article>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import { db } from '../../db'
import { useStore } from '../../store'
import { useRefreshOnPull } from '../../refreshOnPull'
import { loadScopedEvaluations, sameProvince } from '../../scope'
import { t, domainLabel } from '../../i18n'

const store = useStore()
const router = useRouter()

const evaluations = ref([])
const menaces = ref([])

const selectedAxe = ref('')
const selectedMenaceId = ref('')
const selectedProvince = ref('')
const selectedNiveau = ref('')
const selectedEntite = ref('')

const CHART = {
  left: 46,
  right: 730,
  top: 26,
  bottom: 176
}

const normalizeAxe = axe => ['Hopital', 'Hôpital préparé', 'Hopitaux'].includes(axe) ? 'Hopitaux' : (axe || 'Global')

// Évaluations validées non supprimées dans le périmètre de l'utilisateur
const validEvaluations = computed(() =>
  evaluations.value.filter(e => e && e.deleted !== true && e.etat === 'Valide')
)

const axeOptions = computed(() => {
  const present = new Set(validEvaluations.value.map(e => normalizeAxe(e.axe)).filter(Boolean))
  const base = store.CONSTANTES.axe.filter(a => present.has(normalizeAxe(a)))
  return base.length ? base : store.CONSTANTES.axe
})

const evalsByAxe = computed(() =>
  validEvaluations.value.filter(e => !selectedAxe.value || normalizeAxe(e.axe) === normalizeAxe(selectedAxe.value))
)

const menaceOptions = computed(() => {
  const byId = new Map()
  for (const m of menaces.value) {
    if (m && m.deleted !== true) byId.set(String(m.id), m.lib)
  }
  const options = new Map()
  for (const e of evalsByAxe.value) {
    const id = String(e.menace_id || e.menace_lib || '')
    if (!id) continue
    if (!options.has(id)) {
      options.set(id, { id, lib: byId.get(id) || e.menace_lib || id })
    }
  }
  return [...options.values()].sort((a, b) => String(a.lib).localeCompare(String(b.lib), 'fr'))
})

const evalsByMenace = computed(() =>
  evalsByAxe.value.filter(e =>
    !selectedMenaceId.value || String(e.menace_id || e.menace_lib) === String(selectedMenaceId.value)
  )
)

const provinceOptions = computed(() => {
  const set = new Set()
  for (const e of evalsByMenace.value) {
    const p = String(e.province ?? '').trim()
    if (p) set.add(p)
  }
  return [...set].sort((a, b) => a.localeCompare(b, 'fr'))
})

const evalsByProvince = computed(() =>
  evalsByMenace.value.filter(e =>
    !selectedProvince.value || sameProvince(e.province, selectedProvince.value)
  )
)

const niveauOptions = computed(() => {
  const set = new Set()
  for (const e of evalsByProvince.value) {
    const n = String(e.niveau ?? '').trim()
    if (n) set.add(n)
  }
  return [...set]
})

const evalsByNiveau = computed(() =>
  evalsByProvince.value.filter(e =>
    !selectedNiveau.value || String(e.niveau ?? '').trim() === String(selectedNiveau.value)
  )
)

const entiteOptions = computed(() => {
  const set = new Set()
  for (const e of evalsByNiveau.value) {
    set.add(String(e.entite ?? '').trim())
  }
  return [...set].sort((a, b) => a.localeCompare(b, 'fr'))
})

// Synchronisation automatique avec la sélection globale du dashboard (axe, province, menace)
watch(
  () => [store.STATES.axe, store.STATES.menace_id, store.STATES.province, validEvaluations.value.length],
  () => {
    const globalAxe = store.STATES.axe ? normalizeAxe(store.STATES.axe) : ''
    if (globalAxe && axeOptions.value.includes(globalAxe)) {
      selectedAxe.value = globalAxe
    } else if (!axeOptions.value.includes(selectedAxe.value)) {
      selectedAxe.value = axeOptions.value[0] || 'Global'
    }

    const globalMenace = String(store.STATES.menace_id || '')
    if (globalMenace && menaceOptions.value.some(m => String(m.id) === globalMenace)) {
      selectedMenaceId.value = globalMenace
    } else if (!menaceOptions.value.some(m => String(m.id) === String(selectedMenaceId.value))) {
      selectedMenaceId.value = menaceOptions.value[0]?.id || ''
    }

    const globalProv = String(store.STATES.province || '')
    const matchingProv = provinceOptions.value.find(p => sameProvince(p, globalProv))
    if (matchingProv) {
      selectedProvince.value = matchingProv
    } else if (!provinceOptions.value.includes(selectedProvince.value)) {
      selectedProvince.value = provinceOptions.value[0] || ''
    }
  },
  { immediate: true }
)

watch(menaceOptions, list => {
  if (!list.some(m => String(m.id) === String(selectedMenaceId.value))) {
    selectedMenaceId.value = list[0]?.id || ''
  }
})

watch(provinceOptions, list => {
  if (!list.includes(selectedProvince.value)) {
    selectedProvince.value = list[0] || ''
  }
})

watch(niveauOptions, list => {
  if (!list.includes(selectedNiveau.value)) {
    selectedNiveau.value = list[0] || ''
  }
}, { immediate: true })

watch(entiteOptions, list => {
  if (!list.includes(selectedEntite.value)) {
    selectedEntite.value = list[0] ?? ''
  }
}, { immediate: true })

const timeSortKey = evaluation =>
  String(evaluation.periode || evaluation.update_at || evaluation.create_at || '')

const formatTimeLabel = evaluation => {
  const raw = String(evaluation.periode || evaluation.update_at || evaluation.create_at || '').trim()
  if (!raw) return '—'
  const datePart = raw.slice(0, 10)
  return datePart
}

// Série chronologique pour le quintuplet (axe, menace, province, niveau, entité)
const seriesEvaluations = computed(() => {
  if (!selectedMenaceId.value || !selectedProvince.value || !selectedNiveau.value) return []
  return evalsByNiveau.value
    .filter(e => String(e.entite ?? '').trim() === String(selectedEntite.value ?? '').trim())
    .slice()
    .sort((a, b) => {
      const cmp = timeSortKey(a).localeCompare(timeSortKey(b))
      if (cmp !== 0) return cmp
      return String(a.update_at || '').localeCompare(String(b.update_at || ''))
    })
})

const yForScore = score => {
  const clamped = Math.min(100, Math.max(0, Number(score) || 0))
  const height = CHART.bottom - CHART.top
  return Math.round((CHART.bottom - (clamped / 100) * height) * 10) / 10
}

const yTicks = computed(() =>
  [0, 25, 50, 75, 100].map(value => ({
    value,
    y: yForScore(value)
  }))
)

const points = computed(() => {
  const rows = seriesEvaluations.value
  const n = rows.length
  if (!n) return []
  const width = CHART.right - CHART.left
  return rows.map((evaluation, index) => {
    const score = Math.round(Number(evaluation.score) || 0)
    const x = n === 1
      ? Math.round((CHART.left + CHART.right) / 2)
      : Math.round((CHART.left + (index / (n - 1)) * width) * 10) / 10
    const y = yForScore(score)
    return {
      id: evaluation.id,
      score,
      x,
      y,
      dateLabel: formatTimeLabel(evaluation)
    }
  })
})

const polylinePoints = computed(() =>
  points.value.map(pt => `${pt.x},${pt.y}`).join(' ')
)

const scoreColor = score => {
  const s = Number(score) || 0
  if (s < 65) return '#dc3545'
  if (s <= 85) return '#ed8f03'
  return '#198754'
}

const selectionSummary = computed(() => {
  const menaceLib = menaceOptions.value.find(m => String(m.id) === String(selectedMenaceId.value))?.lib
  const parts = [
    selectedAxe.value ? domainLabel('axe', selectedAxe.value) : '',
    menaceLib || '',
    selectedProvince.value || '',
    selectedNiveau.value ? domainLabel('level', selectedNiveau.value) : '',
    selectedEntite.value || ''
  ].filter(Boolean)
  return parts.join(' · ')
})

const goToEvaluation = evalId => {
  if (evalId) router.push(`/evaluation/${evalId}`)
}

const load = async () => {
  const [evalRows, menaceRows] = await Promise.all([
    loadScopedEvaluations(store.currentUser),
    db.menaces.toArray()
  ])
  evaluations.value = evalRows
  menaces.value = menaceRows
}

onMounted(load)
useRefreshOnPull(load)
</script>

<style scoped>
.trend-point-group {
  cursor: pointer;
}
.trend-point-group:hover .trend-dot {
  r: 7;
}
</style>
