<script setup>
import Sidebar from '../components/evaluation-detail/Sidebar.vue';
import { db } from '../db'
import { computed, ref, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import StatutToggle from '../components/evaluation-detail/StatutToggle.vue';
import CoteToggle from '../components/evaluation-detail/CoteToggle.vue';
import { jsPDF } from 'jspdf'
import autoTable from 'jspdf-autotable'
import { formatDateLocal, localDateStamp } from '../datetime'
import { useStore } from '../store'
import { syncNow } from '../sync'
import { hasCote, isExigenceTraitee } from '../completion'
import { evaluationInScope } from '../scope'
import { deleteEvaluationCascade } from '../evaluationDelete'
import { t, tc, domainLabel } from '../i18n'

const store = useStore()
const canEdit = () => store.can('evaluation.edit')
const canValidate = () => store.can('evaluation.validate')
const canDelete = () => store.can('evaluation.delete')

const route = useRoute()
const router = useRouter()
const id = route.params.id

const sortByCode = (a, b) => String(a.code ?? '').localeCompare(String(b.code ?? ''), 'fr', { numeric: true })

// `crypto.randomUUID` n'existe pas sur une origine non sécurisée (IP du
// réseau local) : repli sur un id généré (même règle que FormView).
const uuid = () =>
  globalThis.crypto?.randomUUID?.() ??
  'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = Math.floor(Math.random() * 16)
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
  })

const scoreStatus = score => score < 65
  ? t('scoreBand.insufficient')
  : score <= 85 ? t('scoreBand.partial') : t('scoreBand.prepared')

const data = ref({})
const piliers = ref([])
const exigences = ref([])
const questions = ref([])
const questionStatutOriginal = new Map()
// État d'ouverture (local à l'écran) des tableaux de questions, par exigence.
const openQuestions = ref({})
const isRapide = computed(() => data.value.axe === 'Rapide')

const sortedPiliers = computed(() => [...piliers.value].sort(sortByCode))
const exigencesByPilier = computed(() => {
  const groups = {}
  for (const exigence of exigences.value) {
    (groups[exigence.evaluation_pilier_id] ??= []).push(exigence)
  }
  for (const group of Object.values(groups)) group.sort(sortByCode)
  return groups
})

// Questions de l'évaluation, regroupées par exigence évaluée (`evaluation_exigences.id`).
const questionsByExigence = computed(() => {
  const groups = {}
  for (const question of questions.value) {
    (groups[question.exigence_id] ??= []).push(question)
  }
  return groups
})

const questionsFor = exigenceId => questionsByExigence.value[exigenceId] || []
const isQuestionsOpen = exigenceId => openQuestions.value[exigenceId] === true
const toggleQuestions = exigenceId => {
  openQuestions.value = {
    ...openQuestions.value,
    [exigenceId]: !openQuestions.value[exigenceId]
  }
}

// Dictionnaire contenant les réponses : { [exigenceId]: { statut, preuve, ... } }
const formData = ref({})

const getStatut = (response) => {
  if (!isRapide.value) return response.statut ?? null
  if (hasCote(response)) return response.cote === 5 ? 'OUI' : 'NON'
  if (response.statut === '') return ''
  return null
}

const calculateScore = (requirements) => {
  if (!isRapide.value) {
    const statuses = requirements.map(getStatut)
    const answered = statuses.filter(statut => statut === 'OUI' || statut === 'NON')
    if (answered.length === 0) return 0

    const positive = answered.filter(statut => statut === 'OUI').length
    return Math.round((positive / answered.length) * 100)
  }

  const cotes = requirements
    .map(response => response?.cote)
    .filter(cote => Number.isInteger(cote) && cote >= 1 && cote <= 5)
  if (cotes.length === 0) return null

  const total = cotes.reduce((sum, cote) => sum + cote, 0)
  return Math.round((total / (cotes.length * 5)) * 100)
}

const score = computed(() => {
  if (!isRapide.value) return calculateScore(Object.values(formData.value))

  const scores = piliers.value
    .map(pilier => {
      const requirements = exigences.value
        .filter(({ evaluation_pilier_id }) => evaluation_pilier_id === pilier.id)
        .map(({ id }) => formData.value[id])
      return calculateScore(requirements)
    })
    .filter(value => value !== null)

  if (scores.length === 0) return 0
  return Math.round(scores.reduce((sum, value) => sum + value, 0) / scores.length)
})
const isValidated = computed(() => data.value.etat === 'Valide')
const treatedCount = computed(() => Object.values(formData.value).filter(isExigenceTraitee).length)
// Une exigence dont le statut est null n'a pas encore été renseignée :
// la validation est bloquée tant qu'il en reste (N/A, '', est traité).
const nonTraitees = computed(() => exigences.value
  .reduce((count, { id }) => count + (isExigenceTraitee(formData.value[id]) ? 0 : 1), 0))

const updateScores = () => {
  data.value.score = score.value

  piliers.value.forEach(pilier => {
    const requirements = exigences.value.filter(({ evaluation_pilier_id }) => evaluation_pilier_id === pilier.id)
    pilier.score = calculateScore(requirements.map(({ id }) => formData.value[id])) ?? 0
  })
}

// Enregistre les réponses affichées (statuts, cotes, champs) et les scores.
// Utilisé par « Enregistrer » et par « Valider » : la validation doit porter
// sur l'état réellement enregistré, jamais sur des réponses seulement
// affichées à l'écran.
const persistChanges = async () => {
  if (!canEdit()) {
    throw new Error(t('detail.error.editForbidden'))
  }
  if (isValidated.value) {
    throw new Error(t('detail.error.validatedLocked'))
  }

  const evaluationId = data.value.id || id
  if (!evaluationId) {
    throw new Error(t('detail.error.missingId'))
  }

  const hasChanges = (original, edited) => [
    'statut', 'cote', 'argument',
    'preuve', 'commentaires', 'lacunes', 'actions', 'responsables',
    'delai', 'ressources', 'partenaires', 'observation'
  ].some(field => String(original[field] ?? '') !== String(edited[field] ?? ''))

  const originalExigence = exigenceId => exigences.value.find(({ id }) => id === exigenceId) || {}

  const updates = Object.keys(formData.value)
    .filter(exigenceId => hasChanges(originalExigence(exigenceId), formData.value[exigenceId]))
    .map(exigenceId => {
      return {
        key: exigenceId,
        changes: {
          statut: getStatut(formData.value[exigenceId]),
          ...(isRapide.value
            ? { cote: formData.value[exigenceId].cote, argument: formData.value[exigenceId].argument }
            : {}),
          preuve: formData.value[exigenceId].preuve,
          commentaires: formData.value[exigenceId].commentaires,
          lacunes: formData.value[exigenceId].lacunes,
          actions: formData.value[exigenceId].actions,
          responsables: formData.value[exigenceId].responsables,
          delai: formData.value[exigenceId].delai,
          ressources: formData.value[exigenceId].ressources,
          partenaires: formData.value[exigenceId].partenaires,
          observation: formData.value[exigenceId].observation
        }
      }
    })

  // Scores d'origine AVANT recalcul : seuls les piliers réellement
  // modifiés sont réécrits (évite de marquer toute l'évaluation
  // 'pending_update' à chaque enregistrement).
  const originalPilierScores = new Map(
    piliers.value.map(pilier => [String(pilier.id), Number(pilier.score) || 0])
  )
  updateScores()

  const pilierUpdates = piliers.value
    .map(pilier => ({ key: pilier.id, score: Number(pilier.score) || 0 }))
    .filter(({ key, score }) => (originalPilierScores.get(String(key)) ?? 0) !== score)
    .map(({ key, score }) => ({ key, changes: { score } }))

  // Cases à cocher des questions : seules les valeurs réellement modifiées
  // sont réécrites (comme pour les piliers).
  const questionUpdates = questions.value
    .filter(question => Boolean(question.statut) !== Boolean(questionStatutOriginal.get(question.id)))
    .map(question => ({ key: question.id, changes: { statut: question.statut === true } }))

  const updatedEvaluations = await db.transaction(
    'rw',
    [db.evaluations, db.evaluation_piliers, db.evaluation_exigences, db.evaluation_questions],
    async () => {
      await db.evaluation_exigences.bulkUpdate(updates)
      // bulkUpdate (et non bulkPut) : on ne réécrit QUE le score, sans
      // ressusciter une éventuelle tombstone ni écraser les champs d'audit.
      // update_at / sync_status sont posés par les hooks de src/db.js.
      if (pilierUpdates.length) await db.evaluation_piliers.bulkUpdate(pilierUpdates)
      if (questionUpdates.length) await db.evaluation_questions.bulkUpdate(questionUpdates)
      return db.evaluations.update(evaluationId, {
        score: Number(score.value),
        periode: data.value.periode,
        participants: data.value.participants,
        commentaires: data.value.commentaires
      })
    }
  )

  if (updatedEvaluations !== 1) {
    throw new Error(t('detail.error.notUpdated'))
  }

  updates.forEach(({ key, changes }) => {
    const exigence = exigences.value.find(({ id }) => id === key)
    if (exigence) Object.assign(exigence, changes)
  })
  questionUpdates.forEach(({ key, changes }) => {
    questionStatutOriginal.set(key, changes.statut)
  })
  data.value.score = Number(score.value)
}

// Charge les questions déjà enregistrées pour les exigences de l'évaluation.
const loadEvaluationQuestions = async () => {
  const evalExigenceIds = exigences.value.map(exigence => exigence.id).filter(Boolean)
  if (!evalExigenceIds.length) {
    questions.value = []
    return
  }
  const rows = await db.evaluation_questions.where('exigence_id').anyOf(evalExigenceIds).toArray()
  questions.value = rows
    .filter(question => question.deleted !== true)
    .map(question => ({
      ...question,
      statut: question.statut === true || question.statut === 1
    }))
}

// Les évaluations créées avant l'ajout des questions n'en ont pas encore :
// on complète à l'ouverture avec les questions de référence, sans écraser
// les cases déjà cochées.
const ensureEvaluationQuestions = async () => {
  await loadEvaluationQuestions()

  const refExigenceIds = [...new Set(
    exigences.value.map(exigence => exigence.exigence_id).filter(Boolean)
  )]
  if (!refExigenceIds.length) return

  const reference = (await db.questions.where('exigence_id').anyOf(refExigenceIds).toArray())
    .filter(question => question.deleted !== true)
  if (!reference.length) return

  const refQuestionsByRefExigence = {}
  for (const question of reference) {
    (refQuestionsByRefExigence[question.exigence_id] ??= []).push(question)
  }

  const keyOf = question => `${question.exigence_id}|${question.lib ?? ''}`
  const existing = new Set(questions.value.map(keyOf))
  const missing = []

  for (const evalExigence of exigences.value) {
    const refQuestions = refQuestionsByRefExigence[evalExigence.exigence_id] || []
    for (const question of refQuestions) {
      const candidate = {
        exigence_id: evalExigence.id,
        lib: question.lib ?? ''
      }
      if (!existing.has(keyOf(candidate))) {
        missing.push({
          id: uuid(),
          ...candidate,
          statut: false
        })
      }
    }
  }

  if (missing.length) {
    await db.evaluation_questions.bulkAdd(missing)
    await loadEvaluationQuestions()
  }
}

// Le push part en arrière-plan : l'écriture locale est déjà faite et le
// planificateur réessaiera. On ne fait pas attendre l'utilisateur jusqu'à
// 45 s (voire plusieurs lots) sur une connexion instable.
const triggerSync = () => { syncNow().catch(() => {}) }

const save = async () => {
  try {
    await persistChanges()
    triggerSync()
    alert(t('detail.saveSuccess'))
    // Retour à la liste après confirmation : l'utilisateur ne reste pas
    // sur une page dont les données viennent d'être enregistrées.
    router.push('/evaluations')
  } catch (error) {
    console.error('Erreur lors de la sauvegarde :', error)
    alert(t('detail.saveError', { message: error.message }))
  }
}

const validateEvaluation = async () => {
  if (!canValidate()) {
    alert(t('detail.error.validateForbidden'))
    return
  }
  if (isValidated.value) return

  // Toutes les exigences doivent être statuées (OUI, NON ou N/A) avant de
  // pouvoir valider l'évaluation.
  if (nonTraitees.value > 0) {
    alert(tc('detail.validateBlocked', nonTraitees.value))
    return
  }

  try {
    // Enregistre les réponses courantes pour que la validation porte bien
    // sur des statuts persistés, et non sur l'affichage seul.
    // Un validateur sans droit d'édition ne peut pas modifier les réponses :
    // on ne réécrit rien dans ce cas.
    if (canEdit()) await persistChanges()

    const evaluationId = data.value.id || id
    const updatedEvaluations = await db.evaluations.update(evaluationId, { etat: 'Valide' })

    if (updatedEvaluations !== 1) {
      throw new Error(t('detail.error.notUpdated'))
    }

    data.value.etat = 'Valide'
    triggerSync()
    alert(t('detail.validateSuccess'))
  } catch (error) {
    console.error('Erreur lors de la validation :', error)
    alert(t('detail.validateError', { message: error.message }))
  }
}

const removeEvaluation = async () => {
  if (!canDelete()) return
  const label = [data.value.menace_lib, data.value.province, data.value.periode]
    .filter(Boolean)
    .join(' · ')
  if (!window.confirm(t('detail.deleteConfirm', { name: label }))) return

  try {
    await deleteEvaluationCascade(data.value.id || id)
    syncNow().catch(() => {})
    alert(t('detail.deleteSuccess'))
    router.replace('/evaluations')
  } catch (error) {
    console.error('Erreur lors de la suppression :', error)
    alert(t('detail.deleteError', { message: error.message }))
  }
}

const reportFields = computed(() => [
  ['argument', t('detail.argument')],
  ['preuve', t('detail.evidence')],
  ['commentaires', t('detail.comments')],
  ['lacunes', t('detail.gaps')],
  ['actions', t('detail.actions')],
  ['responsables', t('detail.responsible')],
  ['delai', t('detail.deadline')],
  ['ressources', t('detail.resources')],
  ['partenaires', t('detail.partners')],
  ['observation', t('detail.observation')]
])

const reportStatut = response => {
  if (!isRapide.value) {
    if (response.statut === 'OUI' || response.statut === 'NON') return domainLabel('statut', response.statut)
    if (response.statut === '') return domainLabel('statut', '')
    return t('pdf.none')
  }
  if (hasCote(response)) return domainLabel('statut', response.cote === 5 ? 'OUI' : 'NON')
  if (response.statut === '') return domainLabel('statut', '')
  return t('pdf.none')
}

const openReport = () => {
  updateScores()

  const doc = new jsPDF({ unit: 'mm', format: 'a4' })
  const pageWidth = doc.internal.pageSize.getWidth()
  const pageHeight = doc.internal.pageSize.getHeight()
  const margin = 14
  const contentWidth = pageWidth - margin * 2
  let y = margin

  const ensureSpace = needed => {
    if (y + needed > pageHeight - margin) {
      doc.addPage()
      y = margin
    }
  }

  const text = value => String(value ?? '')

  const globalScore = Number(score.value) || 0

  // En-tête
  ensureSpace(24)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(16)
  doc.setTextColor(20)
  doc.text(t('pdf.title'), margin, y)
  y += 6
  doc.setFont('helvetica', 'normal')
  doc.setFontSize(10)
  doc.setTextColor(110)
  doc.text(t('pdf.subtitle', { threat: text(data.value.menace_lib), date: formatDateLocal(new Date()) }), margin, y)
  doc.setTextColor(20)
  y += 8

  // Informations générales
  const metadata = [
    [t('pdf.globalScore'), `${globalScore}% (${scoreStatus(globalScore)})`],
    [t('pdf.threat'), data.value.menace_lib],
    [t('pdf.province'), data.value.province],
    [t('pdf.level'), domainLabel('level', data.value.niveau)],
    [t('pdf.entity'), data.value.entite],
    [t('pdf.axis'), domainLabel('axe', data.value.axe)],
    [t('pdf.period'), data.value.periode],
    [t('pdf.state'), data.value.etat ? domainLabel('evaluationState', data.value.etat) : ''],
    [t('pdf.participants'), data.value.participants]
  ].filter(([, value]) => value != null && String(value).trim() !== '')

  autoTable(doc, {
    startY: y,
    margin: { left: margin, right: margin },
    theme: 'grid',
    body: metadata.map(([label, value]) => [label, value]),
    styles: { fontSize: 9, cellPadding: 2 },
    columnStyles: { 0: { fontStyle: 'bold', cellWidth: 50 } }
  })
  y = doc.lastAutoTable.finalY + 8

  // Scores par pilier
  ensureSpace(20)
  doc.setFont('helvetica', 'bold')
  doc.setFontSize(13)
  doc.text(t('pdf.pillarScores'), margin, y)
  y += 3

  const pilierRows = sortedPiliers.value.map(pilier => [
    text(pilier.code),
    text(pilier.lib),
    `${Math.round(Number(pilier.score) || 0)}%`,
    ''
  ])

  autoTable(doc, {
    startY: y,
    margin: { left: margin, right: margin },
    theme: 'grid',
    head: [[t('pdf.code'), t('pdf.pillar'), t('pdf.score'), t('pdf.progression')]],
    body: pilierRows,
    styles: { fontSize: 9, cellPadding: 2, overflow: 'linebreak' },
    columnStyles: {
      0: { cellWidth: 16, halign: 'center' },
      2: { cellWidth: 16, halign: 'center' }
    },
    didParseCell: cellData => {
      if (cellData.section === 'body' && cellData.column.index === 3) {
        const pilierScore = Math.round(Number(sortedPiliers.value[cellData.row.index]?.score) || 0)
        const x = cellData.cell.x + 1
        const cy = cellData.cell.y + cellData.cell.height / 2
        const barWidth = cellData.cell.width - 2
        if (barWidth > 0) {
          doc.setFillColor(220, 220, 220)
          doc.rect(x, cy - 1.2, barWidth, 2.4, 'F')
          const ratio = Math.min(100, Math.max(0, pilierScore)) / 100
          const fill = ratio < 0.65 ? [220, 53, 69] : ratio <= 0.85 ? [255, 193, 7] : [40, 167, 69]
          doc.setFillColor(...fill)
          doc.rect(x, cy - 1.2, barWidth * ratio, 2.4, 'F')
        }
      }
    }
  })
  y = doc.lastAutoTable.finalY + 8

  // Détail des exigences par pilier
  sortedPiliers.value.forEach(pilier => {
    const requirements = exigencesByPilier.value[pilier.id] || []
    if (requirements.length === 0) return

    ensureSpace(50)
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(13)
    const pilierTitle = `${text(pilier.code)} — ${text(pilier.lib)}`
    const pilierTitleLines = doc.splitTextToSize(pilierTitle, contentWidth)
    ensureSpace(pilierTitleLines.length * 5.3 + 3)
    doc.text(pilierTitleLines, margin, y)
    y += 3 + (pilierTitleLines.length - 1) * 5.3

    requirements.forEach(exigence => {
      const form = formData.value[exigence.id] || {}
      const fields = reportFields.value
        .filter(([key]) => form[key] != null && String(form[key]).trim() !== '')
        .map(([key, label]) => [label, String(form[key]).trim()])

      autoTable(doc, {
        startY: y,
        margin: { left: margin, right: margin },
        theme: 'grid',
        body: [[`${text(exigence.code)} — ${text(exigence.lib)}`, text(reportStatut(form))], ...fields],
        styles: { fontSize: 8, cellPadding: 1.5, overflow: 'linebreak' },
        columnStyles: {
          0: { cellWidth: contentWidth * 0.75 },
          1: { cellWidth: contentWidth * 0.25 }
        },
        didParseCell: cellData => {
          if (cellData.row.index === 0) {
            cellData.cell.styles.fontStyle = 'bold'
            if (cellData.column.index === 1) {
              const statut = String(cellData.cell.raw ?? '').trim()
              if (statut === domainLabel('statut', 'OUI')) cellData.cell.styles.textColor = [40, 167, 69]
              else if (statut === domainLabel('statut', 'NON')) cellData.cell.styles.textColor = [220, 53, 69]
              else if (statut === domainLabel('statut', '')) cellData.cell.styles.textColor = [128, 128, 128]
            }
          }
        }
      })
      y = doc.lastAutoTable.finalY + 3
      ensureSpace(20)
    })
    y += 5
  })

  // Commentaires généraux
  if (data.value.commentaires && String(data.value.commentaires).trim() !== '') {
    ensureSpace(20)
    doc.setFont('helvetica', 'bold')
    doc.setFontSize(13)
    doc.text(t('pdf.comments'), margin, y)
    y += 4
    doc.setFont('helvetica', 'normal')
    doc.setFontSize(10)
    doc.setTextColor(50)
    const lines = doc.splitTextToSize(String(data.value.commentaires), contentWidth)
    ensureSpace(lines.length * 4)
    doc.text(lines, margin, y)
    doc.setTextColor(20)
  }

  const safeName = text(data.value.menace_lib).replace(/[^a-z0-9]+/gi, '_').replace(/^_+|_+$/g, '') || t('pdf.fallback')
  doc.save(`${t('pdf.filePrefix')}_${safeName}_${localDateStamp(new Date())}.pdf`)
}

onMounted(async () => {
  const record = await db.evaluations.get(id)
  // Une évaluation absente, supprimée (tombstone) ou hors du périmètre
  // provincial de l'utilisateur ne doit pas être accessible par URL.
  if (!record || record.deleted === true || !evaluationInScope(record, store.currentUser)) {
    await router.replace('/evaluations')
    return
  }
  data.value = record
  if (!data.value.axe && data.value.menace_id) {
    const menace = await db.menaces.get(data.value.menace_id)
    data.value.axe = menace?.axe || ''
  }

  // Codes de référence (utiles pour les évaluations créées avant l'ajout du champ code)
  const refPiliers = await db.piliers.toArray()
  const refExigences = await db.exigences.toArray()
  const pilierCodeById = Object.fromEntries(refPiliers.map(p => [p.id, p.code]))
  const exigenceCodeById = Object.fromEntries(refExigences.map(e => [e.id, e.code]))

  piliers.value = (await db.evaluation_piliers.where('evaluation_id').equals(id).toArray())
    .filter(pilier => pilier.deleted !== true)
  piliers.value.forEach(pilier => {
    if (!pilier.code) pilier.code = pilierCodeById[pilier.pilier_id]
  })

  const pilierIds = piliers.value.map(v => v.id);
  const exigencesBrutes = await db.evaluation_exigences.where('evaluation_pilier_id').anyOf(pilierIds).toArray()
  exigencesBrutes.forEach(exigence => {
    if (!exigence.code) exigence.code = exigenceCodeById[exigence.exigence_id]
    exigence.code = String(exigence.code ?? '').replace(/^E([0-9])$/, 'E0$1')
  })
  exigences.value = exigencesBrutes.filter(exigence => exigence.deleted !== true)

  // Questions de l'évaluation (snapshot des questions de référence).
  await ensureEvaluationQuestions()
  questionStatutOriginal.clear()
  questions.value.forEach(question => questionStatutOriginal.set(question.id, question.statut === true))

  // INITIALISATION OBLIGATOIRE DE FORMDATA
  const initialForm = {}
  exigences.value.forEach(exigence => {
    let statut = exigence.statut ?? null
    let cote = exigence.cote ?? null
    if (statut === 'N/A') { statut = ''; cote = null }
    if (hasCote({ cote })) statut = null
    initialForm[exigence.id] = {
      statut,
      cote,
      argument: exigence.argument ?? '',
      preuve: exigence.preuve || '',
      commentaires: exigence.commentaires || '',
      lacunes: exigence.lacunes || '',
      actions: exigence.actions || '',
      responsables: exigence.responsables || '',
      delai: exigence.delai || '',
      ressources: exigence.ressources || '',
      partenaires: exigence.partenaires || '',
      observation: exigence.observation || ''
    }
  })
  formData.value = initialForm
  updateScores()
})

watch(formData, updateScores, { deep: true })
</script>
<template>
  <main class="py-4">
    <div class="container">
      <header class="page-header mb-4">
        <div>
          <p class="eyebrow mb-1">{{ t('detail.eyebrow') }}</p>
          <h1 class="h4 mb-1 fw-bold">{{ data.menace_lib }}, {{ data.province }}</h1>
          <p class="text-secondary mb-0">
            {{ data.entite }} &middot;
            {{ domainLabel('level', data.niveau) }} &middot;
            {{ data.periode }}
            <span v-if="data.etat"> &middot; {{ domainLabel('evaluationState', data.etat) }}</span>
          </p>
        </div>
        <RouterLink class="btn btn-light profile-save-btn" to="/evaluations">
          <i class="bi bi-arrow-left"></i>
          {{ t('detail.back') }}
        </RouterLink>
      </header>

      <form @submit.prevent="save">
        <div class="evaluation-detail-layout">
          <Sidebar :data="data" :disabled="isValidated || !canEdit()"/>
          <section class="evaluation-detail-main">
            <div class="detail-save-bar card">
              <div class="card-body">
                <div>
                  <strong>{{ t('detail.requirementsByPillar') }}</strong>
                  <small class="d-block">
                    {{ tc('detail.treatedProgress', exigences.length, { treated: treatedCount, total: exigences.length }) }}
                  </small>
                  <small v-if="nonTraitees" class="text-danger fw-semibold d-block">
                    <i class="bi bi-exclamation-triangle"></i>
                    {{ tc('detail.untreated', nonTraitees) }}
                  </small>
                </div>
                <div class="detail-action-buttons">
                  <button v-if="canEdit() && !isValidated" class="btn btn-primary profile-save-btn" type="submit">
                    <i class="bi bi-check2-circle"></i>
                    {{ t('detail.save') }}
                  </button>
                  <button
                    v-if="canValidate()"
                    class="btn btn-success profile-save-btn"
                    type="button"
                    :disabled="isValidated || nonTraitees > 0"
                    :title="nonTraitees ? tc('detail.untreatedTitle', nonTraitees) : undefined"
                    @click="validateEvaluation"
                  >
                    <i class="bi bi-patch-check"></i>
                    {{ isValidated ? t('detail.validated') : t('detail.validate') }}
                  </button>
                  <RouterLink
                    v-if="isValidated"
                    class="btn btn-outline-success profile-save-btn"
                    :to="`/evaluation/${id}/planning`"
                  >
                    <i class="bi bi-list-check"></i>
                    {{ t('detail.planning') }}
                  </RouterLink>
                  <button class="btn btn-outline-primary profile-save-btn" type="button" @click="openReport">
                    <i class="bi bi-file-earmark-text"></i>
                    {{ t('detail.report') }}
                  </button>
                  <button
                    v-if="canDelete()"
                    class="btn btn-outline-danger profile-save-btn"
                    type="button"
                    @click="removeEvaluation"
                  >
                    <i class="bi bi-trash"></i>
                    {{ t('detail.delete') }}
                  </button>
                </div>
              </div>
            </div>

            <div class="pillar-requirement-list border-0 p-0 m-0">
              <div class="pillar-list" v-for="pilier in sortedPiliers" :key="pilier.id">
                <div class="pillar-row">
                  <div class="pillar-head text-success">
                    <span><i class="bi bi-chevron-right text-primary me-1"></i> {{ pilier.code }} &mdash; {{ pilier.lib }}</span>
                  </div>
                  <div class="requirement-card-list">
                    <div
                      class="requirement-item"
                      v-for="exigence in exigencesByPilier[pilier.id] || []"
                      :key="exigence.id"
                    >
                      <!-- Sécurisation : on vérifie que la clé existe dans formData -->
                      <template v-if="formData[exigence.id]">
                        <fieldset class="requirement-head border-0 p-0 m-0" :disabled="isValidated || !canEdit()">
                          <div>
                            <small>{{ exigence.code }}</small>
                            <strong>{{ exigence.lib }}</strong>
                          </div>
                          <!-- Liaison sur l'ID de l'exigence -->
                          <div v-if="isRapide">
                            <span class="d-block small mb-1">{{ t('detail.cote') }}</span>
                            <CoteToggle v-model="formData[exigence.id].cote" v-model:statut="formData[exigence.id].statut" :code="exigence.code" />
                          </div>
                          <StatutToggle v-else v-model="formData[exigence.id].statut" />
                        </fieldset>

                        <!-- Questions de l'exigence : tableau repliable. -->
                        <div class="requirement-questions">
                          <button
                            type="button"
                            class="btn btn-sm btn-light questions-toggle"
                            :aria-expanded="isQuestionsOpen(exigence.id)"
                            @click="toggleQuestions(exigence.id)"
                          >
                            <i class="bi" :class="isQuestionsOpen(exigence.id) ? 'bi-chevron-up' : 'bi-chevron-down'"></i>
                            {{ t('detail.questions') }}
                            <span class="badge text-bg-secondary">{{ questionsFor(exigence.id).length }}</span>
                          </button>
                          <div v-if="isQuestionsOpen(exigence.id)" class="table-responsive mt-2">
                            <table class="table table-sm align-middle mb-0 question-table">
                              <thead>
                                <tr>
                                  <th class="question-code">{{ t('common.code') }}</th>
                                  <th>{{ t('detail.question') }}</th>
                                </tr>
                              </thead>
                              <tbody>
                                <tr v-for="(question, qIndex) in questionsFor(exigence.id)" :key="question.id">
                                  <td class="question-code"><strong>Q{{ String(qIndex + 1).padStart(2, '0') }}</strong></td>
                                  <td class="small">{{ question.lib }}</td>
                                </tr>
                              </tbody>
                            </table>
                          </div>
                        </div>

                        <fieldset class="requirement-fields border-0 p-0 m-0" :disabled="isValidated || !canEdit()">
                          <div v-if="isRapide">
                            <label class="form-label" :for="'argument-' + exigence.id">{{ t('detail.argument') }}</label>
                            <textarea class="form-control" :id="'argument-' + exigence.id" rows="3" v-model="formData[exigence.id].argument"></textarea>
                          </div>
                          <div>
                            <label class="form-label" :for="'preuve-' + exigence.id">{{ t('detail.evidence') }}</label>
                            <input class="form-control" :id="'preuve-' + exigence.id" type="text" v-model="formData[exigence.id].preuve">
                          </div>
                          <div>
                            <label class="form-label" :for="'comm-' + exigence.id">{{ t('detail.comments') }}</label>
                            <input class="form-control" :id="'comm-' + exigence.id" type="text" v-model="formData[exigence.id].commentaires">
                          </div>
                          <div>
                            <label class="form-label" :for="'lacunes-' + exigence.id">{{ t('detail.gaps') }}</label>
                            <input class="form-control" :id="'lacunes-' + exigence.id" type="text" v-model="formData[exigence.id].lacunes">
                          </div>
                          <div>
                            <label class="form-label" :for="'actions-' + exigence.id">{{ t('detail.actions') }}</label>
                            <input class="form-control" :id="'actions-' + exigence.id" type="text" v-model="formData[exigence.id].actions">
                          </div>
                          <div>
                            <label class="form-label" :for="'resp-' + exigence.id">{{ t('detail.responsible') }}</label>
                            <input class="form-control" :id="'resp-' + exigence.id" type="text" v-model="formData[exigence.id].responsables">
                          </div>
                          <div>
                            <label class="form-label" :for="'delai-' + exigence.id">{{ t('detail.deadline') }}</label>
                            <input class="form-control" :id="'delai-' + exigence.id" type="date" v-model="formData[exigence.id].delai">
                          </div>
                          <div>
                            <label class="form-label" :for="'ressources-' + exigence.id">{{ t('detail.resources') }}</label>
                            <input class="form-control" :id="'ressources-' + exigence.id" type="text" v-model="formData[exigence.id].ressources">
                          </div>
                          <div>
                            <label class="form-label" :for="'partenaires-' + exigence.id">{{ t('detail.partners') }}</label>
                            <input class="form-control" :id="'partenaires-' + exigence.id" type="text" v-model="formData[exigence.id].partenaires">
                          </div>
                          <div>
                            <label class="form-label" :for="'obs-' + exigence.id">{{ t('detail.observation') }}</label>
                            <input class="form-control" :id="'obs-' + exigence.id" type="text" v-model="formData[exigence.id].observation">
                          </div>
                        </fieldset>
                      </template>
                    </div>
                  </div>
                </div>
              </div>
            </div>

          </section>
        </div>
      </form>
    </div>
  </main>
</template>
