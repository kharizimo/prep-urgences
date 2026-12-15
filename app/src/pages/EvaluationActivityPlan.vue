<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { db } from '../db'
import { localDateStamp } from '../datetime'
import { useStore } from '../store'
import { evaluationInScope } from '../scope'
import { t, domainLabel } from '../i18n'

const route = useRoute()
const router = useRouter()
const store = useStore()
const id = String(route.params.id ?? '')

const evaluation = ref(null)
const rows = ref([])
const loading = ref(true)
const error = ref('')

const columns = computed(() => [
  { key: 'pilier', label: t('activity.column.pillar') },
  { key: 'exigence', label: t('activity.column.requirement') },
  { key: 'lacunes', label: t('activity.column.gap') },
  { key: 'actions', label: t('activity.column.action') },
  { key: 'responsables', label: t('activity.column.responsible') },
  { key: 'delai', label: t('activity.column.deadline') },
  { key: 'partenaires', label: t('activity.column.partner') },
  { key: 'ressources', label: t('activity.column.resource') }
])

const sortByCode = (a, b) => String(a.code ?? '').localeCompare(String(b.code ?? ''), 'fr', { numeric: true })

const loadPlan = async () => {
  try {
    const record = await db.evaluations.get(id)
    if (!record || record.deleted === true || !evaluationInScope(record, store.currentUser)) {
      await router.replace('/evaluations')
      return
    }
    if (record.etat !== 'Valide') {
      await router.replace(`/evaluation/${encodeURIComponent(id)}`)
      return
    }
    evaluation.value = record

    const referencePiliers = await db.piliers.toArray()
    const referenceExigences = await db.exigences.toArray()
    const pilierCodeById = Object.fromEntries(referencePiliers.map(pilier => [pilier.id, pilier.code]))
    const exigenceCodeById = Object.fromEntries(referenceExigences.map(exigence => [exigence.id, exigence.code]))

    const evaluationPiliers = (await db.evaluation_piliers
      .where('evaluation_id')
      .equals(id)
      .toArray())
      .filter(pilier => pilier.deleted !== true)
    evaluationPiliers.forEach(pilier => {
      if (!pilier.code) pilier.code = pilierCodeById[pilier.pilier_id]
    })
    evaluationPiliers.sort(sortByCode)

    const pilierIds = evaluationPiliers.map(pilier => pilier.id)
    const exigences = pilierIds.length
      ? await db.evaluation_exigences.where('evaluation_pilier_id').anyOf(pilierIds).toArray()
      : []
    exigences.forEach(exigence => {
      if (!exigence.code) exigence.code = exigenceCodeById[exigence.exigence_id]
      exigence.code = String(exigence.code ?? '').replace(/^E([0-9])$/, 'E0$1')
    })

    rows.value = evaluationPiliers.flatMap(pilier =>
      exigences
        .filter(exigence => exigence.deleted !== true && exigence.evaluation_pilier_id === pilier.id)
        .sort(sortByCode)
        .map(exigence => ({
          id: exigence.id,
          pilier: [pilier.code, pilier.lib].filter(Boolean).join(' — '),
          exigence: [exigence.code, exigence.lib].filter(Boolean).join(' — '),
          lacunes: String(exigence.lacunes ?? ''),
          actions: String(exigence.actions ?? ''),
          responsables: String(exigence.responsables ?? ''),
          delai: String(exigence.delai ?? ''),
          partenaires: String(exigence.partenaires ?? ''),
          ressources: String(exigence.ressources ?? '')
        }))
    )
  } catch (loadError) {
    console.error('Erreur lors du chargement du planning des activités :', loadError)
    error.value = t('activity.loadError', { message: loadError.message })
  } finally {
    loading.value = false
  }
}

const exportCsv = () => {
  const csvCell = value => {
    const text = String(value ?? '')
    const safeText = /^[\s]*[=+\-@]/.test(text) ? `'${text}` : text
    return `"${safeText.replace(/"/g, '""')}"`
  }
  const csv = [
    columns.value.map(({ label }) => csvCell(label)).join(';'),
    ...rows.value.map(row => columns.value.map(({ key }) => csvCell(row[key])).join(';'))
  ].join('\r\n')
  const blob = new Blob(['\uFEFF', csv], { type: 'text/csv;charset=utf-8' })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  const safeName = String(evaluation.value?.menace_lib ?? t('pdf.fallback'))
    .replace(/[^a-z0-9]+/gi, '_')
    .replace(/^_+|_+$/g, '') || t('pdf.fallback')

  link.href = url
  link.download = `${t('activity.filePrefix')}_${safeName}_${localDateStamp(new Date())}.csv`
  document.body.appendChild(link)
  link.click()
  link.remove()
  setTimeout(() => URL.revokeObjectURL(url), 0)
}

onMounted(loadPlan)
</script>

<template>
  <main class="py-4">
    <div class="container">
      <header class="page-header mb-4">
        <div>
          <p class="eyebrow mb-1">{{ t('activity.eyebrow') }}</p>
          <h1 class="h4 mb-1 fw-bold">{{ t('activity.title') }}</h1>
          <p v-if="evaluation" class="text-secondary mb-0">
            {{ evaluation.menace_lib }} &middot;
            {{ evaluation.province }} &middot;
            {{ domainLabel('level', evaluation.niveau) }} &middot;
            {{ evaluation.entite }} &middot;
            {{ evaluation.periode }}
          </p>
        </div>
        <RouterLink class="btn btn-light profile-save-btn" :to="`/evaluation/${id}`">
          <i class="bi bi-arrow-left"></i>
          {{ t('activity.back') }}
        </RouterLink>
      </header>

      <section class="card">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
          <h2 class="h5 mb-0">{{ t('activity.planTitle') }}</h2>
          <button
            class="btn btn-outline-success"
            type="button"
            :disabled="loading || rows.length === 0"
            @click="exportCsv"
          >
            <i class="bi bi-file-earmark-spreadsheet"></i>
            {{ t('activity.exportCsv') }}
          </button>
        </div>
        <div class="card-body">
          <p v-if="loading" class="text-secondary mb-0" role="status">{{ t('activity.loading') }}</p>
          <p v-else-if="error" class="alert alert-danger mb-0" role="alert">{{ error }}</p>
          <p v-else-if="rows.length === 0" class="text-secondary mb-0">
            {{ t('activity.empty') }}
          </p>
          <div v-else class="table-responsive">
            <table class="table table-bordered table-striped table-sm align-middle mb-0">
              <thead>
                <tr>
                  <th v-for="column in columns" :key="column.key" scope="col">
                    {{ column.label }}
                  </th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="row in rows" :key="row.id">
                  <td v-for="column in columns" :key="column.key">
                    {{ row[column.key] || '—' }}
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>
      </section>
    </div>
  </main>
</template>
