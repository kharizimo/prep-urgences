<script setup>
import { computed, onMounted, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { db, softDelete } from '../db'
import { useStore } from '../store'
import { t, domainLabel } from '../i18n'

const store = useStore()

const isMounted = ref(true)
onBeforeUnmount(() => {
  isMounted.value = false
  formOpen.value = false
})

const activeType = ref('menaces')
const search = ref('')
const selectedMenaceId = ref('')
const selectedPilierId = ref('')
const menaces = ref([])
const piliers = ref([])
const exigences = ref([])
const questions = ref([])

const formOpen = ref(false)
const formType = ref('')
const formIsNew = ref(true)
const formError = ref('')
const form = reactive({
  id: '',
  lib: '',
  groupe: '',
  axe: '',
  code: '',
  menace_id: '',
  pilier_id: '',
  niveau: '',
  description: ''
})
// Questions éditées dans la boîte de dialogue de l'exigence.
const formQuestions = ref([])
const questionDraft = reactive({
  editingIndex: null,
  lib: ''
})

const axes = ['Global', 'Hopitaux', 'Rapide']

// `crypto.randomUUID` n'existe pas sur une origine non sécurisée (IP du
// réseau local) : on retombe alors sur un id généré (même repli que le
// formulaire d'évaluation).
const uuid = () =>
  globalThis.crypto?.randomUUID?.() ??
  'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = Math.floor(Math.random() * 16)
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
  })

const sortByLib = (a, b) =>
  (a.lib || '').localeCompare(b.lib || '', undefined, { numeric: true, sensitivity: 'base' })

const sortByCode = (a, b) =>
  (a.code || '').localeCompare(b.code || '', undefined, { numeric: true })

const sortMenace = (a, b) => {
  const order = { Global: 0, Hopitaux: 1, Rapide: 2 }
  const diff = (order[a.axe] ?? 9) - (order[b.axe] ?? 9)
  return diff || sortByLib(a, b)
}

const normalizedSearch = computed(() => search.value.trim().toLocaleLowerCase())

const selectedMenace = computed(() => menaces.value.find(menace =>
  String(menace.id) === String(selectedMenaceId.value)
))

const selectedPiliers = computed(() => piliers.value.filter(pilier =>
  String(pilier.menace_id) === String(selectedMenaceId.value)
))

const selectedExigences = computed(() => exigences.value.filter(exigence =>
  String(exigence.pilier_id) === String(selectedPilierId.value)
))

const filteredMenaces = computed(() => menaces.value
  .filter(menace => {
    if (!normalizedSearch.value) return true
    return [menace.lib, menace.groupe, menace.axe].some(value =>
      String(value ?? '').toLocaleLowerCase().includes(normalizedSearch.value)
    )
  })
  .sort(sortMenace)
)

const filteredPiliers = computed(() => piliers.value
  .filter(pilier => {
    const matchesMenace = !selectedMenaceId.value ||
      String(pilier.menace_id) === String(selectedMenaceId.value)
    const matchesSearch = !normalizedSearch.value ||
      String(pilier.lib ?? '').toLocaleLowerCase().includes(normalizedSearch.value)
    return matchesMenace && matchesSearch
  })
  .sort(sortByCode)
)

const filteredExigences = computed(() => exigences.value
  .filter(exigence => {
    const matchesPilier = !selectedPilierId.value ||
      String(exigence.pilier_id) === String(selectedPilierId.value)
    const matchesSearch = !normalizedSearch.value ||
      String(exigence.lib ?? '').toLocaleLowerCase().includes(normalizedSearch.value)
    return matchesPilier && matchesSearch
  })
  .sort(sortByCode)
)

const countPiliers = menaceId => piliers.value.filter(pilier =>
  String(pilier.menace_id) === String(menaceId)
).length

const countExigences = pilierId => exigences.value.filter(exigence =>
  String(exigence.pilier_id) === String(pilierId)
).length

const countQuestions = exigenceId => questions.value.filter(question =>
  String(question.exigence_id) === String(exigenceId)
).length

const selectMenace = menaceId => {
  selectedMenaceId.value = menaceId
  const firstPilier = piliers.value.find(pilier =>
    String(pilier.menace_id) === String(menaceId)
  )
  selectedPilierId.value = firstPilier?.id || ''
}

const selectPilier = pilierId => {
  selectedPilierId.value = pilierId
  const pilier = piliers.value.find(item => String(item.id) === String(pilierId))
  if (pilier) selectedMenaceId.value = pilier.menace_id
}

const setActiveType = type => {
  activeType.value = type
  search.value = ''
}

const FORM_TYPE_LABELS = { menaces: 'menace', piliers: 'pilier', exigences: 'exigence' }

const formTitle = computed(() => {
  const type = t(`referentiel.type.${FORM_TYPE_LABELS[formType.value] || 'menace'}`)
  return formIsNew.value
    ? t('referentiel.formTitleNew', { type })
    : t('referentiel.formTitleEdit', { type })
})

const typeLabels = computed(() => ({
  menaces: t('referentiel.threats'),
  piliers: t('referentiel.pillars'),
  exigences: t('referentiel.requirements')
}))

const menaceLabel = menace => menace ? menace.lib : '—'
const pilierLabel = pilier => pilier ? (pilier.code ? `${pilier.code} — ${pilier.lib}` : pilier.lib) : '—'

const suggestCode = (list, prefix) => {
  let max = 0
  for (const item of list) {
    const match = String(item.code || '').match(new RegExp(`^${prefix}(\\d+)$`, 'i'))
    if (match) max = Math.max(max, parseInt(match[1], 10))
  }
  return `${prefix}${String(max + 1).padStart(2, '0')}`
}

const resetQuestionDraft = () => {
  questionDraft.editingIndex = null
  questionDraft.lib = ''
}

const openAdd = type => {
  formType.value = type
  formIsNew.value = true
  formError.value = ''
  formQuestions.value = []
  resetQuestionDraft()
  Object.assign(form, { id: '', lib: '', groupe: '', axe: '', code: '', menace_id: '', pilier_id: '', niveau: '', description: '' })

  if (type === 'menaces') {
    form.axe = axes[0]
  } else if (type === 'piliers') {
    form.menace_id = selectedMenaceId.value || menaces.value[0]?.id || ''
    form.code = suggestCode(piliers.value.filter(p => String(p.menace_id) === String(form.menace_id)), 'P')
  } else {
    form.pilier_id = selectedPilierId.value || piliers.value[0]?.id || ''
    form.code = suggestCode(exigences.value.filter(e => String(e.pilier_id) === String(form.pilier_id)), 'E')
  }
  formOpen.value = true
}

const openEdit = (type, item) => {
  formType.value = type
  formIsNew.value = false
  formError.value = ''
  resetQuestionDraft()
  Object.assign(form, {
    id: item.id,
    lib: item.lib ?? '',
    groupe: item.groupe ?? '',
    axe: item.axe ?? '',
    code: item.code ?? '',
    menace_id: item.menace_id ?? '',
    pilier_id: item.pilier_id ?? '',
    niveau: item.niveau ?? '',
    description: item.description ?? ''
  })
  formQuestions.value = type === 'exigences'
    ? questions.value
      .filter(question => String(question.exigence_id) === String(item.id))
      .map(question => ({
        _key: question.id,
        id: question.id,
        lib: question.lib ?? ''
      }))
    : []
  formOpen.value = true
}

watch(() => form.menace_id, value => {
  if (formType.value === 'piliers' && formIsNew.value) {
    form.code = suggestCode(piliers.value.filter(p => String(p.menace_id) === String(value)), 'P')
  }
})

watch(() => form.pilier_id, value => {
  if (formType.value === 'exigences' && formIsNew.value) {
    form.code = suggestCode(exigences.value.filter(e => String(e.pilier_id) === String(value)), 'E')
  }
})

const saveQuestionDraft = () => {
  const lib = String(questionDraft.lib ?? '').trim()
  if (!lib) return

  if (questionDraft.editingIndex !== null && formQuestions.value[questionDraft.editingIndex]) {
    formQuestions.value[questionDraft.editingIndex].lib = lib
  } else {
    formQuestions.value.push({
      _key: uuid(),
      id: '',
      lib
    })
  }
  resetQuestionDraft()
}

const editQuestionRow = index => {
  const row = formQuestions.value[index]
  if (!row) return
  questionDraft.editingIndex = index
  questionDraft.lib = row.lib ?? ''
}

const removeQuestionRow = index => {
  if (questionDraft.editingIndex === index) {
    resetQuestionDraft()
  } else if (questionDraft.editingIndex !== null && questionDraft.editingIndex > index) {
    questionDraft.editingIndex -= 1
  }
  formQuestions.value.splice(index, 1)
}

// Persiste les questions de la boîte de dialogue : ajout, modification et
// suppression logique (les questions retirées du tableau sont soft-deleted).
const persistQuestions = async exigenceId => {
  const existing = questions.value.filter(question =>
    String(question.exigence_id) === String(exigenceId)
  )
  const kept = new Set()

  for (const row of formQuestions.value) {
    const lib = String(row.lib ?? '').trim()
    if (!lib) continue

    if (row.id) {
      kept.add(String(row.id))
      const current = existing.find(question => String(question.id) === String(row.id))
      if (!current || current.lib !== lib) {
        await db.questions.update(row.id, { lib })
      }
    } else {
      await db.questions.add({
        id: uuid(),
        exigence_id: exigenceId,
        lib
      })
    }
  }

  for (const question of existing) {
    if (!kept.has(String(question.id))) await softDelete('questions', question.id)
  }
}

const saveItem = async () => {
  try {
    if (formType.value === 'menaces') {
      if (!form.lib.trim()) return formError.value = t('referentiel.labelRequired')
      const payload = { lib: form.lib.trim(), groupe: form.groupe.trim(), axe: form.axe }
      if (formIsNew.value) await db.menaces.add({ ...payload, id: uuid() })
      else await db.menaces.update(form.id, payload)
    } else if (formType.value === 'piliers') {
      if (!form.lib.trim()) return formError.value = t('referentiel.labelRequired')
      if (!form.menace_id) return formError.value = t('referentiel.threatRequired')
      const payload = { lib: form.lib.trim(), code: form.code.trim(), menace_id: form.menace_id, niveau: form.niveau }
      if (formIsNew.value) await db.piliers.add({ ...payload, id: uuid() })
      else await db.piliers.update(form.id, payload)
    } else {
      if (!form.lib.trim()) return formError.value = t('referentiel.labelRequired')
      if (!form.pilier_id) return formError.value = t('referentiel.pillarRequired')
      // Si une question est en cours de saisie dans le champ mais non validée par « Ajouter », on l'intègre.
      if (String(questionDraft.lib ?? '').trim()) {
        saveQuestionDraft()
      }
      const payload = { lib: form.lib.trim(), code: form.code.trim(), pilier_id: form.pilier_id, description: form.description.trim() }
      await db.transaction('rw', [db.exigences, db.questions], async () => {
        let exigenceId = form.id
        if (formIsNew.value) {
          exigenceId = uuid()
          await db.exigences.add({ ...payload, id: exigenceId })
        } else {
          await db.exigences.update(form.id, payload)
        }
        await persistQuestions(exigenceId)
      })
    }
    if (!isMounted.value) return
    formOpen.value = false
    await loadData()
  } catch (err) {
    console.error('Erreur lors de la sauvegarde :', err)
    if (isMounted.value) formError.value = t('referentiel.saveError')
  }
}

const removeMenace = async menace => {
  if (!isMounted.value) return
  if (!window.confirm(t('referentiel.deleteThreat', { name: menace.lib }))) return
  const relatedPiliers = piliers.value
    .filter(p => String(p.menace_id) === String(menace.id))
    .map(p => p.id)
  const relatedExigences = exigences.value
    .filter(e => relatedPiliers.includes(String(e.pilier_id)))
    .map(e => e.id)
  const relatedQuestions = questions.value
    .filter(question => relatedExigences.includes(String(question.exigence_id)))
    .map(question => question.id)
  // SOFT-DELETE logique en cascade : jamais de suppression physique.
  await softDelete('menaces', menace.id)
  for (const id of relatedPiliers) await softDelete('piliers', id)
  for (const id of relatedExigences) await softDelete('exigences', id)
  for (const id of relatedQuestions) await softDelete('questions', id)
  if (!isMounted.value) return
  await loadData()
}

const removePilier = async pilier => {
  if (!isMounted.value) return
  if (!window.confirm(t('referentiel.deletePillar', { name: pilier.lib }))) return
  const related = exigences.value
    .filter(e => String(e.pilier_id) === String(pilier.id))
    .map(e => e.id)
  const relatedQuestions = questions.value
    .filter(question => related.includes(String(question.exigence_id)))
    .map(question => question.id)
  await softDelete('piliers', pilier.id)
  for (const id of related) await softDelete('exigences', id)
  for (const id of relatedQuestions) await softDelete('questions', id)
  if (!isMounted.value) return
  await loadData()
}

const removeExigence = async exigence => {
  if (!isMounted.value) return
  if (!window.confirm(t('referentiel.deleteRequirement', { name: exigence.lib.slice(0, 80) }))) return
  const relatedQuestions = questions.value
    .filter(question => String(question.exigence_id) === String(exigence.id))
    .map(question => question.id)
  await softDelete('exigences', exigence.id)
  for (const id of relatedQuestions) await softDelete('questions', id)
  if (!isMounted.value) return
  await loadData()
}

const ensureSelection = () => {
  if (!menaces.value.length) {
    selectedMenaceId.value = ''
    selectedPilierId.value = ''
    return
  }
  if (!menaces.value.some(m => String(m.id) === String(selectedMenaceId.value))) {
    selectMenace(menaces.value[0].id)
    return
  }
  if (!piliers.value.some(p => String(p.id) === String(selectedPilierId.value))) {
    const first = piliers.value.find(p => String(p.menace_id) === String(selectedMenaceId.value))
    selectedPilierId.value = first?.id || ''
  }
}

const loadData = async () => {
  const [menaceRows, pilierRows, exigenceRows, questionRows] = await Promise.all([
    db.menaces.toArray(),
    db.piliers.toArray(),
    db.exigences.toArray(),
    db.questions.toArray()
  ])

  if (!isMounted.value) return
  const alive = rows => rows.filter(row => row.deleted !== true)
  menaces.value = alive(menaceRows).sort(sortMenace)
  piliers.value = alive(pilierRows).sort(sortByCode)
  exigences.value = alive(exigenceRows).sort(sortByCode)
  questions.value = alive(questionRows)
  ensureSelection()
}

onMounted(loadData)
</script>

<template>
  <main class="py-4">
    <div class="container">
      <section class="evaluation-kpis mb-3">
        <article class="card metric-card">
          <i class="bi bi-virus2 text-primary"></i>
          <span>{{ menaces.length }}</span>
          <small>{{ t('referentiel.threats') }}</small>
        </article>
        <article class="card metric-card">
          <i class="bi bi-columns-gap text-success"></i>
          <span>{{ piliers.length }}</span>
          <small>{{ t('referentiel.pillars') }}</small>
        </article>
        <article class="card metric-card">
          <i class="bi bi-check2-square text-warning"></i>
          <span>{{ exigences.length }}</span>
          <small>{{ t('referentiel.requirements') }}</small>
        </article>
        <article class="card metric-card">
          <i class="bi bi-diagram-3 text-info"></i>
          <span>{{ selectedMenace ? selectedPiliers.length : 0 }}</span>
          <small>{{ t('referentiel.pillarsOfThreat') }}</small>
        </article>
      </section>

      <section class="card mb-3">
        <div class="card-body">
          <div class="referential-toolbar">
            <div class="axis-toggle btn-group" role="group" :aria-label="t('referentiel.typeAria')">
              <button
                v-for="type in ['menaces', 'piliers', 'exigences']"
                :key="type"
                class="btn"
                :class="activeType === type ? 'btn-primary' : 'btn-outline-primary'"
                type="button"
                @click="setActiveType(type)"
              >
                {{ typeLabels[type] }}
              </button>
            </div>
            <div class="input-group users-search referential-search">
              <span class="input-group-text"><i class="bi bi-search"></i></span>
              <input v-model="search" class="form-control" type="search" :placeholder="t('common.search')" :aria-label="t('referentiel.searchAria')">
            </div>
          </div>
        </div>
      </section>

      <section v-if="activeType === 'piliers'" class="card mb-3">
        <div class="card-body">
          <div class="reference-threat-panel">
            <div>
              <label class="form-label" for="pillarThreatFilter">{{ t('common.threat') }}</label>
              <select v-model="selectedMenaceId" class="form-select" id="pillarThreatFilter" @change="selectMenace(selectedMenaceId)">
                <option v-for="menace in menaces" :key="menace.id" :value="menace.id">{{ menace.lib }}</option>
              </select>
            </div>
            <div class="entity-card">
              <strong>{{ selectedPiliers.length }}</strong>
              <small>{{ t('referentiel.pillarsAttached') }}</small>
            </div>
            <div class="entity-card">
              <strong>{{ selectedPiliers.reduce((total, pilier) => total + countExigences(pilier.id), 0) }}</strong>
              <small>{{ t('referentiel.requirementsAttached') }}</small>
            </div>
          </div>
        </div>
      </section>

      <section v-if="activeType === 'exigences'" class="card mb-3">
        <div class="card-body">
          <div class="reference-threat-panel">
            <div>
              <label class="form-label" for="requirementThreatFilter">{{ t('common.threat') }}</label>
              <select v-model="selectedMenaceId" class="form-select" id="requirementThreatFilter" @change="selectMenace(selectedMenaceId)">
                <option v-for="menace in menaces" :key="menace.id" :value="menace.id">{{ menace.lib }}</option>
              </select>
            </div>
            <div>
              <label class="form-label" for="requirementPillarFilter">{{ t('referentiel.column.pillar') }}</label>
              <select v-model="selectedPilierId" class="form-select" id="requirementPillarFilter" @change="selectPilier(selectedPilierId)">
                <option v-for="pilier in selectedPiliers" :key="pilier.id" :value="pilier.id">{{ pilierLabel(pilier) }}</option>
              </select>
            </div>
            <div class="entity-card">
              <strong>{{ selectedExigences.length }}</strong>
              <small>{{ t('referentiel.requirementsAttached') }}</small>
            </div>
          </div>
        </div>
      </section>

      <section class="card">
        <div class="card-body">
          <div class="section-title justify-content-between">
            <span>
              <i class="bi bi-list-check"></i>
              <h3>{{ typeLabels[activeType] }}</h3>
            </span>
            <button class="btn btn-sm btn-primary" type="button" @click="openAdd(activeType)">
              <i class="bi bi-plus-lg"></i>
              {{ activeType === 'menaces' ? t('referentiel.newThreat') : activeType === 'piliers' ? t('referentiel.newPillar') : t('referentiel.newRequirement') }}
            </button>
          </div>

          <div v-if="activeType === 'menaces'" class="table-responsive">
            <table class="table align-middle mb-0">
              <thead><tr><th>{{ t('common.code') }}</th><th>{{ t('common.threat') }}</th><th>{{ t('common.group') }}</th><th>{{ t('common.axis') }}</th><th class="text-end">{{ t('referentiel.pillars') }}</th><th class="text-end">{{ t('common.actions') }}</th></tr></thead>
              <tbody>
                <tr v-if="filteredMenaces.length === 0"><td colspan="6" class="text-center text-secondary">{{ t('referentiel.noThreat') }}</td></tr>
                <tr v-for="(menace, index) in filteredMenaces" :key="menace.id">
                  <td><strong>M{{ String(index + 1).padStart(2, '0') }}</strong></td>
                  <td>{{ menace.lib }}</td>
                  <td>{{ menace.groupe }}</td>
                  <td>{{ domainLabel('axe', menace.axe) }}</td>
                  <td class="text-end"><button class="btn btn-sm btn-light" type="button" @click="setActiveType('piliers'); selectMenace(menace.id)">{{ countPiliers(menace.id) }}</button></td>
                  <td class="text-end">
                    <button class="btn btn-sm btn-light table-action" type="button" :title="t('common.edit')" @click="openEdit('menaces', menace)"><i class="bi bi-pencil"></i></button>
                    <button class="btn btn-sm btn-light table-action" type="button" :title="t('common.delete')" @click="removeMenace(menace)"><i class="bi bi-trash"></i></button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else-if="activeType === 'piliers'" class="table-responsive">
            <table class="table align-middle mb-0">
              <thead><tr><th>{{ t('common.code') }}</th><th>{{ t('referentiel.column.pillar') }}</th><th>{{ t('common.threat') }}</th><th>{{ t('common.level') }}</th><th class="text-end">{{ t('referentiel.requirements') }}</th><th class="text-end">{{ t('common.actions') }}</th></tr></thead>
              <tbody>
                <tr v-if="filteredPiliers.length === 0"><td colspan="6" class="text-center text-secondary">{{ t('referentiel.noPillar') }}</td></tr>
                <tr v-for="pilier in filteredPiliers" :key="pilier.id">
                  <td><strong>{{ pilier.code || 'P' + String(filteredPiliers.indexOf(pilier) + 1).padStart(2, '0') }}</strong></td>
                  <td>{{ pilier.lib }}</td>
                  <td>{{ menaces.find(menace => menace.id === pilier.menace_id)?.lib }}</td>
                  <td>{{ pilier.niveau ? domainLabel('level', pilier.niveau) : t('referentiel.allLevels') }}</td>
                  <td class="text-end"><button class="btn btn-sm btn-light" type="button" @click="setActiveType('exigences'); selectPilier(pilier.id)">{{ countExigences(pilier.id) }}</button></td>
                  <td class="text-end">
                    <button class="btn btn-sm btn-light table-action" type="button" :title="t('common.edit')" @click="openEdit('piliers', pilier)"><i class="bi bi-pencil"></i></button>
                    <button class="btn btn-sm btn-light table-action" type="button" :title="t('common.delete')" @click="removePilier(pilier)"><i class="bi bi-trash"></i></button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-else class="table-responsive">
            <table class="table align-middle mb-0">
              <thead><tr><th>{{ t('common.code') }}</th><th>{{ t('referentiel.column.requirement') }}</th><th>{{ t('referentiel.column.pillar') }}</th><th>{{ t('common.threat') }}</th><th class="text-end">{{ t('referentiel.questions') }}</th><th class="text-end">{{ t('common.actions') }}</th></tr></thead>
              <tbody>
                <tr v-if="filteredExigences.length === 0"><td colspan="6" class="text-center text-secondary">{{ t('referentiel.noRequirement') }}</td></tr>
                <tr v-for="exigence in filteredExigences" :key="exigence.id">
                  <td><strong>{{ exigence.code || 'E' + String(filteredExigences.indexOf(exigence) + 1).padStart(2, '0') }}</strong></td>
                  <td>{{ exigence.lib }}</td>
                  <td>{{ piliers.find(pilier => pilier.id === exigence.pilier_id)?.lib }}</td>
                  <td>{{ menaces.find(menace => menace.id === piliers.find(pilier => pilier.id === exigence.pilier_id)?.menace_id)?.lib }}</td>
                  <td class="text-end">
                    <button class="btn btn-sm btn-light" type="button" @click="openEdit('exigences', exigence)">{{ countQuestions(exigence.id) }}</button>
                  </td>
                  <td class="text-end">
                    <button class="btn btn-sm btn-light table-action" type="button" :title="t('common.edit')" @click="openEdit('exigences', exigence)"><i class="bi bi-pencil"></i></button>
                    <button class="btn btn-sm btn-light table-action" type="button" :title="t('common.delete')" @click="removeExigence(exigence)"><i class="bi bi-trash"></i></button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>

      <div v-if="formOpen" class="modal fade show d-block" tabindex="-1" role="dialog" style="z-index: 1050" @click.self="formOpen = false">
        <div class="modal-dialog modal-dialog-centered modal-lg">
          <div class="modal-content">
            <form @submit.prevent="saveItem">
              <div class="modal-header">
                <h5 class="modal-title">{{ formTitle }}</h5>
                <button type="button" class="btn-close" :aria-label="t('common.close')" @click="formOpen = false"></button>
              </div>
              <div class="modal-body">
                <template v-if="formType === 'menaces'">
                  <div class="mb-3">
                    <label class="form-label">{{ t('referentiel.label') }}</label>
                    <input v-model="form.lib" class="form-control" type="text" required>
                  </div>
                  <div class="mb-3">
                    <label class="form-label">{{ t('common.group') }}</label>
                    <input v-model="form.groupe" class="form-control" type="text">
                  </div>
                  <div class="mb-3">
                    <label class="form-label">{{ t('common.axis') }}</label>
                    <select v-model="form.axe" class="form-select">
                      <option v-for="axe in axes" :key="axe" :value="axe">{{ domainLabel('axe', axe) }}</option>
                    </select>
                  </div>
                </template>

                <template v-else-if="formType === 'piliers'">
                  <div class="mb-3">
                    <label class="form-label">{{ t('referentiel.label') }}</label>
                    <input v-model="form.lib" class="form-control" type="text" required>
                  </div>
                  <div class="row g-3">
                    <div class="col-md-4">
                      <label class="form-label">{{ t('common.code') }}</label>
                      <input v-model="form.code" class="form-control" type="text" placeholder="P01">
                    </div>
                    <div class="col-md-8">
                      <label class="form-label">{{ t('common.threat') }}</label>
                      <select v-model="form.menace_id" class="form-select" :disabled="menaces.length === 0">
                        <option v-for="menace in menaces" :key="menace.id" :value="menace.id">{{ menaceLabel(menace) }}</option>
                      </select>
                    </div>
                    <div class="col-12">
                      <label class="form-label">{{ t('common.level') }}</label>
                      <select v-model="form.niveau" class="form-select">
                        <option value="">{{ t('referentiel.allLevels') }}</option>
                        <option v-for="niveau in store.CONSTANTES.niveau" :key="niveau" :value="niveau">{{ domainLabel('level', niveau) }}</option>
                      </select>
                    </div>
                  </div>
                </template>

                <template v-else>
                  <div class="mb-3">
                    <label class="form-label">{{ t('referentiel.label') }}</label>
                    <textarea v-model="form.lib" class="form-control" rows="3" required></textarea>
                  </div>
                  <div class="row g-3">
                    <div class="col-md-4">
                      <label class="form-label">{{ t('common.code') }}</label>
                      <input v-model="form.code" class="form-control" type="text" placeholder="E01">
                    </div>
                    <div class="col-md-8">
                      <label class="form-label">{{ t('referentiel.column.pillar') }}</label>
                      <select v-model="form.pilier_id" class="form-select" :disabled="piliers.length === 0">
                        <option v-for="pilier in piliers" :key="pilier.id" :value="pilier.id">{{ pilierLabel(pilier) }}</option>
                      </select>
                    </div>
                  </div>
                  <div class="mb-3 mt-3">
                    <label class="form-label">{{ t('referentiel.description') }}</label>
                    <textarea v-model="form.description" class="form-control" rows="3"></textarea>
                  </div>

                  <div class="mt-3 pt-3 border-top">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                      <label class="form-label fw-bold mb-0">
                        {{ t('referentiel.questions') }}
                        <span class="badge text-bg-secondary ms-1">{{ formQuestions.length }}</span>
                      </label>
                    </div>

                    <div class="input-group input-group-sm mb-3">
                      <input
                        v-model="questionDraft.lib"
                        class="form-control form-control-sm"
                        type="text"
                        :placeholder="t('referentiel.questionLabel')"
                        :aria-label="t('referentiel.questionLabel')"
                        @keydown.enter.prevent="saveQuestionDraft"
                      >
                      <button
                        type="button"
                        class="btn btn-sm"
                        :class="questionDraft.editingIndex !== null ? 'btn-success' : 'btn-outline-primary'"
                        :disabled="!questionDraft.lib.trim()"
                        @click="saveQuestionDraft"
                      >
                        <i class="bi" :class="questionDraft.editingIndex !== null ? 'bi-check-lg' : 'bi-plus-lg'"></i>
                        {{ questionDraft.editingIndex !== null ? t('common.edit') : t('common.add') }}
                      </button>
                      <button
                        v-if="questionDraft.editingIndex !== null"
                        type="button"
                        class="btn btn-sm btn-light"
                        @click="resetQuestionDraft"
                      >
                        {{ t('common.cancel') }}
                      </button>
                    </div>

                    <p v-if="!formQuestions.length" class="text-secondary small mb-0">
                      {{ t('referentiel.noQuestions') }}
                    </p>
                    <div v-else class="table-responsive">
                      <table class="table table-sm align-middle mb-0 question-table">
                        <thead>
                          <tr>
                            <th class="question-code">{{ t('common.code') }}</th>
                            <th>{{ t('referentiel.questionLabel') }}</th>
                            <th class="text-end">{{ t('common.actions') }}</th>
                          </tr>
                        </thead>
                        <tbody>
                          <tr
                            v-for="(question, index) in formQuestions"
                            :key="question._key"
                            :class="{ 'table-active': questionDraft.editingIndex === index }"
                          >
                            <td class="question-code"><strong>Q{{ String(index + 1).padStart(2, '0') }}</strong></td>
                            <td class="small">{{ question.lib }}</td>
                            <td class="text-end text-nowrap">
                              <button
                                type="button"
                                class="btn btn-sm btn-light table-action"
                                :title="t('common.edit')"
                                @click="editQuestionRow(index)"
                              >
                                <i class="bi bi-pencil"></i>
                              </button>
                              <button
                                type="button"
                                class="btn btn-sm btn-light table-action"
                                :title="t('referentiel.deleteQuestion')"
                                @click="removeQuestionRow(index)"
                              >
                                <i class="bi bi-trash"></i>
                              </button>
                            </td>
                          </tr>
                        </tbody>
                      </table>
                    </div>
                  </div>
                </template>

                <div v-if="formError" class="alert alert-danger py-2 mb-0">{{ formError }}</div>
              </div>
              <div class="modal-footer">
                <button type="button" class="btn btn-light" @click="formOpen = false">{{ t('common.cancel') }}</button>
                <button type="submit" class="btn btn-primary">{{ t('common.save') }}</button>
              </div>
            </form>
          </div>
        </div>
      </div>
    </div>
  </main>
</template>
