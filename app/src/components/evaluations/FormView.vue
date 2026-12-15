<template>
  <form class="evaluation-form" novalidate @submit.prevent="handleSubmit">
    <div class="modal-body">
      <div class="row">
        <div class="col-md-4">
          <div class="form-group mb-3">
            <label class="form-label">{{ t('common.threat') }} <span class="text-danger">*</span></label>
            <select class="form-select" v-model="formData.menace" required :disabled="filteredMenaces.length === 0">
              <option disabled :value="{ id: '', lib: '' }">{{ filteredMenaces.length ? t('form.selectThreat') : t('form.noThreat') }}</option>
              <option v-for="menace in filteredMenaces" :key="menace.id" :value="{ id: menace.id, lib: menace.lib }">
                {{ menace.lib }}
              </option>
            </select>
          </div>
        </div>
        <div class="col-md-4">
          <div class="form-group mb-3">
            <label class="form-label">{{ t('common.level') }} <span class="text-danger">*</span></label>
            <select class="form-select" v-model="formData.niveau" required>
              <option disabled value="">{{ t('form.selectLevel') }}</option>
              <option v-for="(level, k) in levelOptions" :key="k" :value="level">
                {{ domainLabel('level', level) }}
              </option>
            </select>
          </div>
        </div>
        <div class="col-md-4">
          <div class="form-group mb-3">
            <label class="form-label">{{ t('common.province') }} <span class="text-danger">*</span></label>
            <select class="form-select" v-model="formData.province" required :disabled="provinceLocked">
              <option disabled value="">{{ provincePlaceholder }}</option>
              <option v-for="(province, k) in provinceOptions" :key="k" :value="province">
                {{ province }}
              </option>
            </select>
          </div>
        </div>
        <div class="col-md-4">
          <div class="form-group mb-3">
            <label class="form-label">{{ t('common.entity') }}</label>
            <input v-if="!isEntiteSelect" type="text" class="form-control" v-model="formData.entite" :placeholder="t('form.entityPlaceholder')">
            <select v-else class="form-select" v-model="formData.entite" :disabled="entites.length === 0">
              <option disabled value="">{{ entitePlaceholder }}</option>
              <option v-for="entite in entites" :key="entite" :value="entite">{{ entite }}</option>
            </select>
          </div>
        </div>
      </div>
      <div class="row">
        <div class="col-md-4 mb-3">
          <label class="form-label">{{ t('form.date') }} <span class="text-danger">*</span></label>
          <input type="date" class="form-control" v-model="formData.periode" required :placeholder="t('form.datePlaceholder')">
        </div>
        <div class="col-md-8 mb-3">
          <label class="form-label">{{ t('common.participants') }}</label>
          <textarea class="form-control" rows="4" v-model="formData.participants" :placeholder="t('form.participantsPlaceholder')"></textarea>
        </div>
        <div class="col-md-12 mb-0">
          <label class="form-label">{{ t('form.comments') }}</label>
          <textarea class="form-control" v-model="formData.commentaires" :placeholder="t('form.commentsPlaceholder')"></textarea>
        </div>
      </div>
    </div>
    <div class="modal-footer evaluation-form-footer">
      <small v-if="missingFields.length" class="text-danger me-auto">{{ t('form.requiredMissing', { fields: missingFields.join(', ') }) }}</small>
      <span v-else class="me-auto"></span>
      <button type="button" class="btn btn-light" :disabled="saving" @click="emit('cancel')">{{ t('common.cancel') }}</button>
      <button type="submit" class="btn btn-primary" :disabled="!isFormValid || saving">
        <span v-if="saving" class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>
        {{ saving ? t('form.saving') : t('common.save') }}
      </button>
    </div>
  </form>
</template>

<script setup>
import { computed, ref, onMounted, toRaw, watch } from 'vue'
import { useRouter } from 'vue-router'
import { useStore } from '../../store'
import { db } from '../../db'
import { getZoneSante, getAireSante, getESS } from '../../ess'
import { syncNow } from '../../sync'
import { provinceScope, sameProvince, CENTRAL_PROVINCE } from '../../scope'
import { t, domainLabel } from '../../i18n'

const store = useStore()
const router = useRouter()
const emit = defineEmits(['cancel', 'created'])

// Empêche un double envoi (double clic / double Entrée) : le formulaire
// crée plusieurs dizaines de lignes dans IndexedDB, une seconde exécution
// créerait une évaluation en doublon.
const saving = ref(false)

const sortByCode = (a, b) => (a.code || '').localeCompare(b.code || '', undefined, { numeric: true })

// formData.menace.id est un objet PROXY réactif (imbriqué dans le ref
// formData). Dexie indexe et compare les clés avec une égalité stricte :
// equals(proxy) ne correspond donc JAMAIS à la clé primaire stockée et la
// requête renvoyait systématiquement zéro pilier. On interroge donc la table
// avec une clé primitive.
const menaceIdCle = () => {
  const id = formData.value.menace?.id
  return typeof id === 'object' && id !== null ? id.id : id
}

// crypto.randomUUID() n'existe que dans un contexte sécurisé (https ou
// localhost) : sur une origine non sécurisée (IP du réseau local), l'appel
// lève TypeError et l'enregistrement n'aboutit pas. Repli sur un id généré.
const uuid = () =>
  globalThis.crypto?.randomUUID?.() ??
  'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = Math.floor(Math.random() * 16)
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
  })

const formData = ref({
  id: '',
  axe: '',
  menace: { id: '', lib: '' },
  menace_lib: '',
  menace_id: '',
  niveau: '',
  province: '',
  entite: '',
  periode: '',
  participants: '',
  commentaires: ''
})

const entites = ref([])
const isEntiteSelect = computed(() => formData.value.niveau !== "Point d'Entrée")
const entitePlaceholder = computed(() =>
  ['Niveau Central', 'DPS'].includes(formData.value.niveau) ? t('form.entityPlaceholderCentral') : t('form.selectEntity')
)

// Périmètre provincial : un compte rattaché à une province ne crée que
// des évaluations de cette province (Master excepté). Le niveau central
// reste réservé aux comptes « Niveau Central », sinon ils pourraient
// créer une évaluation nationale hors de leur périmètre.
const scope = provinceScope(store.currentUser)
const provinceLocked = computed(() => scope !== null)
const levelOptions = computed(() => {
  if (scope === null) return store.CONSTANTES.niveau
  return sameProvince(store.currentUser?.province, CENTRAL_PROVINCE)
    ? [CENTRAL_PROVINCE]
    : store.CONSTANTES.niveau.filter(level => level !== CENTRAL_PROVINCE)
})

// Au niveau "Niveau Central", la seule province possible est "Niveau Central".
// Pour les autres niveaux, on affiche l'ensemble des provinces du référentiel ESS.
const provinceOptions = computed(() => {
  if (scope !== null) return [String(store.currentUser?.province ?? '')]
  return formData.value.niveau === 'Niveau Central' ? ['Niveau Central'] : store.provinces
})
const provincePlaceholder = computed(() =>
  formData.value.niveau === 'Niveau Central' ? t('form.selectCentralLevel') : t('form.selectProvince')
)

// Contenu de l'entité : "Niveau Central" et "DPS" n'ont pas d'entité
// (liste vide) ; pour les autres niveaux, la liste dépend de la province.
const loadEntites = async () => {
  if (!isEntiteSelect.value) return
  entites.value = []
  formData.value.entite = ''
  const province = formData.value.province
  switch (formData.value.niveau) {
    case 'Zones de santé': entites.value = await getZoneSante(province); break
    case 'Aire de santé': entites.value = await getAireSante(province); break
    case 'ESS': entites.value = await getESS(province); break
  }
}

watch(() => [formData.value.niveau, formData.value.province], loadEntites)
watch(() => formData.value.niveau, (niveau, previous) => {
  if (niveau !== previous) {
    formData.value.entite = ''
    if (niveau === 'Niveau Central') formData.value.province = 'Niveau Central'
    else if (previous === 'Niveau Central') {
      formData.value.province = scope !== null
        ? String(store.currentUser?.province ?? '')
        : ''
    }
  }
})

const lists = ref({
  menaces: []
})

// Le selecteur utilise Hopital, les fixtures utilisent Hopitaux.
const normalizeAxe = axe => ['Hopital', 'Hopitaux', 'Hôpital préparé'].includes(axe) ? 'Hopital' : axe
const filteredMenaces = computed(() => lists.value.menaces.filter(menace =>
  !store.STATES.axe || normalizeAxe(menace.axe) === normalizeAxe(store.STATES.axe)
))
const selectedMenace = computed(() => {
  const id = formData.value.menace?.id
  if (id === '' || id == null) return undefined
  return filteredMenaces.value.find(menace => menace.id === id)
})
const isFormValid = computed(() =>
  !!selectedMenace.value &&
  !!formData.value.niveau &&
  !!formData.value.province &&
  !!formData.value.periode
)
// Champs requis non renseignés : le bouton "Enregistrer" est désactivé,
// on explicite donc ce qui bloque (sinon le clic semble sans effet).
const missingFields = computed(() => [
  !selectedMenace.value && t('form.field.threat'),
  !formData.value.niveau && t('form.field.level'),
  !formData.value.province && t('form.field.province'),
  !formData.value.periode && t('form.field.date')
].filter(Boolean))

watch(filteredMenaces, () => {
  if (!selectedMenace.value) formData.value.menace = { id: '', lib: '' }
})

const handleSubmit = async () => {
  if (saving.value) return

  // Le bouton est déjà masqué sans la permission : cette garde couvre un
  // composant monté autrement ou un envoi direct du formulaire.
  if (!store.can('evaluation.create')) {
    alert(t('form.createForbidden'))
    return
  }
  // Le périmètre provincial est aussi vérifié côté serveur (api/engine.php).
  if (scope !== null && !sameProvince(formData.value.province, store.currentUser?.province)) {
    alert(t('form.provinceForbidden'))
    return
  }
  if (scope !== null &&
      !sameProvince(scope, CENTRAL_PROVINCE) &&
      sameProvince(formData.value.niveau, CENTRAL_PROVINCE)) {
    alert(t('form.provinceForbidden'))
    return
  }

  const menace = selectedMenace.value
  if (!isFormValid.value) {
    alert(t('form.incompleteAlert', { fields: missingFields.value.join(', ') }))
    return
  }

  saving.value = true
  try {
    // 1. Préparation de l'évaluation
    // create_at / update_at / sync_status sont posés automatiquement
    // par les hooks d'audit de src/db.js.
    formData.value.id = uuid()
    formData.value.axe = store.STATES.axe || menace.axe
    formData.value.score = 0
    formData.value.etat = 'Brouillon'
    formData.value.menace_id = menaceIdCle()
    formData.value.menace_lib = menace.lib

    // Sauvegarde de l'évaluation.
    // `menace` n'est qu'un objet utilitaire du formulaire (id + lib) : on
    // l'exclut de la ligne persistée, sinon il est stocké en clair dans
    // IndexedDB puis transmis tel quel à l'API.
    const { menace: _menace, ...evaluation } = toRaw(formData.value)

    await db.transaction(
      'rw',
      [
        db.piliers,
        db.exigences,
        db.questions,
        db.evaluations,
        db.evaluation_piliers,
        db.evaluation_exigences,
        db.evaluation_questions
      ],
      async () => {
        await db.evaluations.add(evaluation)

        // 2. Génération des piliers
        const piliersBruts = (await db.piliers
          .where('menace_id')
          .equals(formData.value.menace_id)
          .toArray())
          .filter(pilier => pilier.deleted !== true)

        // Ne charger que les piliers concernés par le niveau de l'évaluation.
        // Un pilier sans niveau ('' ou absent) est proposé à tous les niveaux.
        const niveauEvaluation = String(formData.value.niveau ?? '').trim()
        const piliersConcernes = piliersBruts.filter(pilier => {
          const niveauPilier = String(pilier.niveau ?? '').trim()
          return !niveauPilier || niveauPilier === niveauEvaluation
        })

        piliersConcernes.sort(sortByCode)

        const piliers = piliersConcernes.map((v) => ({
          id: uuid(),
          evaluation_id: formData.value.id,
          pilier_id: v.id,
          code: v.code,
          lib: v.lib,
          niveau: v.niveau ?? '',
          score: 0
        }))

        if (piliers.length > 0) {
          await db.evaluation_piliers.bulkAdd(piliers)
        }

        // 3. Génération groupée des exigences et de leurs questions
        const pilierRefIds = piliers.map(v => v.pilier_id).filter(Boolean)
        const allExigencesRef = pilierRefIds.length
          ? (await db.exigences.where('pilier_id').anyOf(pilierRefIds).toArray())
              .filter(exigence => exigence.deleted !== true)
          : []

        const exigencesByPilierRef = {}
        for (const e of allExigencesRef) {
          (exigencesByPilierRef[e.pilier_id] ??= []).push(e)
        }

        const exigenceRefIds = allExigencesRef.map(e => String(e.id)).filter(Boolean)
        const allQuestionsRef = exigenceRefIds.length
          ? (await db.questions.where('exigence_id').anyOf(exigenceRefIds).toArray())
              .filter(question => question.deleted !== true)
          : []

        const questionsByExigenceRef = {}
        for (const q of allQuestionsRef) {
          (questionsByExigenceRef[String(q.exigence_id)] ??= []).push(q)
        }

        const exigences = []
        const evaluationQuestions = []

        for (const v of piliers) {
          const items = (exigencesByPilierRef[v.pilier_id] || []).slice().sort(sortByCode)

          for (const e of items) {
            const evalExigenceId = uuid()
            exigences.push({
              id: evalExigenceId,
              evaluation_pilier_id: v.id,
              exigence_id: e.id,
              code: String(e.code ?? '').replace(/^E([0-9])$/, 'E0$1'),
              lib: e.lib,
              // À la création, aucune exigence n'est encore statuée : `null`
              // (non statuée) est distinct de `''` (N/A). L'utilisateur renseigne
              // ensuite chaque exigence ; la validation reste bloquée tant qu'il
              // en subsiste une sans statut.
              statut: null,
              cote: null,
              argument: ''
            })

            const questions = questionsByExigenceRef[String(e.id)] || []
            for (const question of questions) {
              evaluationQuestions.push({
                id: uuid(),
                lib: question.lib ?? '',
                exigence_id: evalExigenceId,
                statut: false
              })
            }
          }
        }

        // Sauvegarde des exigences et de leurs questions copiées
        if (exigences.length > 0) {
          await db.evaluation_exigences.bulkAdd(exigences)
        }
        if (evaluationQuestions.length > 0) {
          await db.evaluation_questions.bulkAdd(evaluationQuestions)
        }
      }
    )

    // 4. Synchronisation en arrière-plan (ne bloque pas l'ouverture de l'évaluation,
    // surtout si le premier push des référentiels / ESS est encore en attente ou hors-ligne).
    syncNow().catch(() => {})

    // 5. Fermeture de la modale + redirection vers la vue d'évaluation
    emit('created', formData.value.id)
    router.push(`/evaluation/${formData.value.id}`)

  } catch (error) {
    // Sans retour utilisateur, un échec d'enregistrement est totalement
    // invisible : l'utilisateur a l'impression que rien n'a été ajouté.
    console.error("Erreur lors de la sauvegarde :", error)
    alert(t('form.saveError', { message: error.message }))
  } finally {
    saving.value = false
  }
}

onMounted(async () => {
  lists.value.menaces = await db.menaces.toArray()
  // Un compte provincial part toujours de sa propre province.
  if (scope !== null) {
    formData.value.province = String(store.currentUser?.province ?? '')
  }
})
</script>
