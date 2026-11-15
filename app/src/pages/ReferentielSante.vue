<script setup>
// ---------------------------------------------------------------
// RÉFÉRENTIEL SANITAIRE — gestion d'UN NIVEAU de la hiérarchie
// administrative : Province → Zone de santé → Aire de santé → ESS.
//
//   Un SEUL composant sert les quatre écrans : le niveau courant est
//   fourni par la route (props: { niveau: 'provinces' }, cf. route.js)
//   et l'écran se construit tout seul à partir de CONFIG.
//
//   Les données proviennent des tables Dexie dédiées (db.js) et
//   suivent EXACTEMENT les règles du référentiel menaces / piliers /
//   exigences (pages/Referentiel.vue) :
//     - écriture locale uniquement, la synchronisation (src/sync.js)
//       transmet ensuite les lignes au serveur ;
//     - suppression TOUJOURS logique (softDelete) et en cascade :
//       effacer une province emporte ses zones, ses aires et ses ESS.
//
//   Les 22 865 ESS ne sont jamais affichés d'un bloc : recherche,
//   filtres en cascade et pagination par tranches. Les collections
//   sont donc « shallow » : 9 691 aires / 22 865 ESS ne doivent pas
//   être rendues réactives élément par élément.
// ---------------------------------------------------------------
import { computed, onMounted, reactive, ref, shallowRef, watch } from 'vue'
import { db, nowUTC, softDelete, ensureAiresLoaded, ensureEssLoaded } from '../db'
import { useStore } from '../store'

const props = defineProps({
  niveau: { type: String, required: true }
})

const store = useStore()

// Description d'un niveau : table, libellés, parents (champs de
// rattachement, du plus large au plus étroit) et table enfant —
// celle-ci sert au compte affiché et à la suppression en cascade.
// `depend` désigne le champ parent qui restreint les options.
const CONFIG = {
  provinces: {
    table: 'provinces',
    titre: 'Provinces',
    court: 'Province',
    nouveau: 'Nouvelle province',
    parents: [],
    enfant: { table: 'zones_sante', champ: 'province_id', libelle: 'Zones de santé' }
  },
  zones_sante: {
    table: 'zones_sante',
    titre: 'Zones de santé',
    court: 'Zone de santé',
    nouveau: 'Nouvelle zone de santé',
    parents: [{ champ: 'province_id', source: 'provinces', label: 'Province' }],
    enfant: { table: 'aires_sante', champ: 'zone_sante_id', libelle: 'Aires de santé' }
  },
  aires_sante: {
    table: 'aires_sante',
    titre: 'Aires de santé',
    court: 'Aire de santé',
    nouveau: 'Nouvelle aire de santé',
    parents: [
      { champ: 'province_id', source: 'provinces', label: 'Province' },
      { champ: 'zone_sante_id', source: 'zones_sante', label: 'Zone de santé', depend: 'province_id' }
    ],
    enfant: { table: 'ess', champ: 'aire_sante_id', libelle: 'Établissements' }
  },
  ess: {
    table: 'ess',
    titre: 'Établissements de santé',
    court: 'Établissement',
    nouveau: 'Nouvel établissement',
    nature: true,
    parents: [
      { champ: 'province_id', source: 'provinces', label: 'Province' },
      { champ: 'zone_sante_id', source: 'zones_sante', label: 'Zone de santé', depend: 'province_id' },
      { champ: 'aire_sante_id', source: 'aires_sante', label: 'Aire de santé', depend: 'zone_sante_id' }
    ],
    enfant: null
  }
}

// Cascade de suppression logique : chaque niveau connaît l'enfant
// qu'il entraîne, et le champ qui porte le rattachement.
const ENFANTS = { provinces: 'zones_sante', zones_sante: 'aires_sante', aires_sante: 'ess', ess: null }
const RATTACHEMENT = { zones_sante: 'province_id', aires_sante: 'zone_sante_id', ess: 'aire_sante_id' }

const config = CONFIG[props.niveau]

const lignes = shallowRef([])                  // niveau courant, lignes vivantes
const enfants = shallowRef([])                  // niveau enfant, lignes vivantes
const comptes = shallowRef(new Map())           // <id parent> → nombre d'enfants
const catalogues = shallowRef({})               // { <table>: Map<id, ligne> }
const natures = shallowRef([])                  // natures d'ESS déjà connues
const filtres = reactive({})
config.parents.forEach(parent => { filtres[parent.champ] = '' })

const search = ref('')
const chargement = ref(true)
const limite = ref(200)
const TRANCHE = 200

const formOpen = ref(false)
const formIsNew = ref(true)
const formError = ref('')
const form = reactive(videForm())

// ---------------------------------------------------------------
// Sélecteurs
// ---------------------------------------------------------------
const alive = row => row && row.deleted !== true

const sortByLib = (a, b) =>
  String(a.lib ?? '').localeCompare(String(b.lib ?? ''), 'fr', { numeric: true, sensitivity: 'base' })

// Libellé d'un rattachement (colonnes Province / Zone / Aire).
const libelleDe = (table, id) => catalogues.value[table]?.get(String(id))?.lib || '—'

// Options d'un parent, restreintes au parent choisi juste au-dessus.
// `porteur` = 'filtres' pour la barre de filtres, 'form' pour le
// formulaire : les deux cascades sont indépendantes, sans quoi
// éditer un enregistrement filtré ailleurs lostrait son rattachement.
const optionsDe = (parent, porteur) => {
  const source = catalogues.value[parent.source]
  if (!source) return []
  const parentChoisi = parent.depend ? porteur[parent.depend] : ''
  const options = []
  for (const row of source.values()) {
    if (parentChoisi && String(row[parent.depend]) !== String(parentChoisi)) continue
    options.push({ id: row.id, lib: row.lib })
  }
  return options
}

// Listes d'options mémoïsées par couple (support, parent) : sans
// cela, chaque frappe au clavier reparcourrait les 9 691 aires
// pour reconstruire un tableau identique.
const porteOptions = { filtres, form }
const optionsMemo = {}
config.parents.forEach(parent => {
  Object.keys(porteOptions).forEach(cle => {
    optionsMemo[`${cle}:${parent.champ}`] = computed(() => optionsDe(parent, porteOptions[cle]))
  })
})

const optionsFiltre = parent => optionsMemo[`filtres:${parent.champ}`].value
const optionsForm = parent => optionsMemo[`form:${parent.champ}`].value

const normalizedSearch = computed(() => search.value.trim().toLocaleLowerCase())
const filtreActif = computed(() => config.parents.some(parent => filtres[parent.champ]))

const lignesFiltrees = computed(() => lignes.value.filter(row => {
  const parentsOk = config.parents.every(parent =>
    !filtres[parent.champ] || String(row[parent.champ]) === String(filtres[parent.champ])
  )
  if (!parentsOk) return false
  if (!normalizedSearch.value) return true
  return [row.lib, row.nature].some(value =>
    String(value ?? '').toLocaleLowerCase().includes(normalizedSearch.value)
  )
}))

const lignesAffichees = computed(() => lignesFiltrees.value.slice(0, limite.value))
const restantes = computed(() => lignesFiltrees.value.length - lignesAffichees.value.length)

// Comptage pré-calculé au chargement : recompter les 22 865 ESS à
// chaque ligne affichée serait quadratique.
const enfantsDe = rowId => (config.enfant ? comptes.value.get(String(rowId)) || 0 : 0)

// ---------------------------------------------------------------
// Barre de filtres — un changement vide TOUS les filtres situés en
// dessous, sinon le tableau resterait vide (aire d'une autre zone).
// ---------------------------------------------------------------
const changerFiltre = (champ, valeur) => {
  filtres[champ] = valeur
  config.parents
    .filter(parent => parent.depend === champ)
    .forEach(parent => changerFiltre(parent.champ, ''))
}

const reinitialiserFiltres = () => config.parents.forEach(parent => { filtres[parent.champ] = '' })

// Toute recherche ou tout filtre ramène au début de la pagination,
// sans quoi l'on resterait sur une tranche devenue vide.
watch([search, () => config.parents.map(parent => filtres[parent.champ]).join('|')],
  () => { limite.value = TRANCHE })

// Cascade du formulaire, déclenchée par la SAISIE et non par un
// watch : remplir le formulaire à l'édition ne doit jamais modifier
// un rattachement par défaut, même si la ligne stockée est
// incohérente — l'utilisateur voit alors l'anomalie au lieu de la
// voir corrigée en silence à l'enregistrement.
const changerRattachement = (parent, valeur) => {
  form[parent.champ] = valeur
  config.parents
    .filter(item => item.depend === parent.champ)
    .forEach(item => { form[item.champ] = '' })
}

// ---------------------------------------------------------------
// Formulaire
// ---------------------------------------------------------------
function videForm() {
  const vide = { id: '', lib: '', nature: '' }
  config.parents.forEach(parent => { vide[parent.champ] = '' })
  return vide
}

const proposerRattachements = () => {
  const choisis = {}
  for (let index = config.parents.length - 1; index >= 0; index--) {
    const parent = config.parents[index]
    const row = catalogues.value[parent.source]?.get(String(filtres[parent.champ] || ''))
    if (!row) continue
    config.parents.forEach(item => {
      if (row[item.champ] != null) choisis[item.champ] = row[item.champ]
    })
    choisis[parent.champ] = row.id
    break
  }
  config.parents.forEach(parent => {
    if (choisis[parent.champ]) {
      form[parent.champ] = choisis[parent.champ]
      return
    }
    form[parent.champ] = optionsForm(parent)[0]?.id || ''
  })
}

const openAjout = () => {
  formIsNew.value = true
  formError.value = ''
  Object.assign(form, videForm())
  proposerRattachements()
  formOpen.value = true
}

const openEdition = row => {
  formIsNew.value = false
  formError.value = ''
  const valeurs = videForm()
  valeurs.id = row.id
  valeurs.lib = row.lib ?? ''
  valeurs.nature = row.nature ?? ''
  config.parents.forEach(parent => { valeurs[parent.champ] = row[parent.champ] ?? '' })
  Object.assign(form, valeurs)
  formOpen.value = true
}

const uuid = () =>
  globalThis.crypto?.randomUUID?.() ??
  'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, c => {
    const r = Math.floor(Math.random() * 16)
    return (c === 'x' ? r : (r & 0x3) | 0x8).toString(16)
  })

const modifierEnfants = async (table, champ, valeur, changes) => {
  const rows = await db.table(table).where(champ).equals(valeur).toArray()
  const aModifier = rows.filter(row => alive(row) && Object.entries(changes).some(
    ([cle, attendu]) => String(row[cle] ?? '') !== String(attendu ?? '')
  ))
  if (!aModifier.length) return
  await db.table(table).bulkUpdate(aModifier.map(row => ({ key: row.id, changes })))
}

const propager = async (table, row) => {
  if (table === 'zones_sante') {
    await modifierEnfants('aires_sante', 'zone_sante_id', row.id, { province_id: row.province_id })
    await modifierEnfants('ess', 'zone_sante_id', row.id, { province_id: row.province_id })
  } else if (table === 'aires_sante') {
    await modifierEnfants('ess', 'aire_sante_id', row.id, {
      province_id: row.province_id,
      zone_sante_id: row.zone_sante_id
    })
  }
}

const enregistrer = async () => {
  formError.value = ''
  const lib = form.lib.trim()
  if (!lib) return (formError.value = 'Le libellé est requis.')

  const payload = { lib }
  if (config.nature) payload.nature = form.nature.trim()
  for (const parent of config.parents) {
    if (!form[parent.champ]) {
      return (formError.value = `Le rattachement « ${parent.label} » est requis.`)
    }
    const row = catalogues.value[parent.source]?.get(String(form[parent.champ]))
    if (!row) {
      return (formError.value = `Le rattachement « ${parent.label} » est introuvable.`)
    }
    if (parent.depend && String(row[parent.depend]) !== String(form[parent.depend])) {
      return (formError.value = `Le rattachement « ${parent.label} » n'appartient pas au parent sélectionné.`)
    }
    payload[parent.champ] = form[parent.champ]
  }

  try {
    if (formIsNew.value) {
      await db.table(config.table).add({ ...payload, id: uuid() })
    } else {
      await db.table(config.table).update(form.id, payload)
      await propager(config.table, { ...payload, id: form.id })
    }
    formOpen.value = false
    await charger()
    store.loadProvinces()
  } catch (err) {
    console.error('Erreur lors de la sauvegarde :', err)
    formError.value = 'Erreur lors de la sauvegarde.'
  }
}

// ---------------------------------------------------------------
// Suppression — toujours logique, et en cascade : une ligne emporte
// ses enfants, qui entraînent à leur tour les leurs. On ne descend que
// dans les lignes encore vivantes : une ligne déjà effacée a déjà
// entraîné les siennes lors de sa propre suppression.
// ---------------------------------------------------------------
const cascader = async (table, ids) => {
  const enfant = ENFANTS[table]
  if (!enfant || !ids.length) return
  const champ = RATTACHEMENT[enfant]
  const touchees = (await db.table(enfant).toArray())
    .filter(row => alive(row) && ids.includes(String(row[champ])))
  if (!touchees.length) return
  // Une province peut entraîner plusieurs milliers de lignes : une
  // seule écriture groupée plutôt qu'une écriture par ligne.
  const maintenant = nowUTC()
  await db.table(enfant).bulkUpdate(touchees.map(row => ({
    key: row.id,
    changes: { deleted: true, sync_status: 'pending_update', update_at: maintenant }
  })))
  await cascader(enfant, touchees.map(row => String(row.id)))
}

const supprimer = async row => {
  const rattaches = config.enfant ? enfantsDe(row.id) : 0
  const meprise = rattaches
    ? ` Ses ${rattaches} ${config.enfant.libelle.toLocaleLowerCase('fr')} rattachés seront aussi supprimés.`
    : ''
  if (!window.confirm(`Supprimer « ${row.lib} » ?${meprise}`)) return
  await softDelete(config.table, row.id)
  await cascader(config.table, [String(row.id)])
  await charger()
  store.loadProvinces()
}

// ---------------------------------------------------------------
const charger = async () => {
  chargement.value = true
  try {
    // Les aires et les ESS sont chargés en arrière-plan au démarrage :
    // on attend leur disponibilité avant d'afficher les niveaux concernés.
    const needsAires = config.table === 'aires_sante'
      || config.enfant?.table === 'aires_sante'
      || config.parents.some(parent => parent.source === 'aires_sante')
    const needsEss = config.table === 'ess' || config.enfant?.table === 'ess'
    if (needsAires) await ensureAiresLoaded()
    if (needsEss) await ensureEssLoaded()

    const tables = new Set([config.table, ...config.parents.map(parent => parent.source)])
    if (config.enfant) tables.add(config.enfant.table)

    const charges = await Promise.all([...tables].map(table =>
      db.table(table).filter(alive).toArray().then(rows => [table, rows.sort(sortByLib)])
    ))

    const index = {}
    const tallies = new Map()
    lignes.value = []
    enfants.value = []
    for (const [table, rows] of charges) {
      if (table === config.table) lignes.value = rows
      else if (table === config.enfant?.table) {
        enfants.value = rows
        // Comptage par parent, pour la colonne « enfants » du tableau.
        rows.forEach(row => {
          const parentId = String(row[config.enfant.champ])
          tallies.set(parentId, (tallies.get(parentId) || 0) + 1)
        })
      } else index[table] = new Map(rows.map(row => [String(row.id), row]))
    }
    catalogues.value = index
    comptes.value = tallies

    // Natures déjà présentes : proposées en autocomplete, sans les
    // figer (la saisie libre reste possible).
    if (config.nature) {
      natures.value = [...new Set(lignes.value.map(row => row.nature).filter(Boolean))]
        .sort((a, b) => a.localeCompare(b, 'fr'))
    }
  } finally {
    chargement.value = false
  }
}

onMounted(charger)
</script>

<template>
  <section>
    <header class="page-header mb-4">
      <div>
        <p class="eyebrow mb-1">Param&egrave;tres</p>
        <h1 class="h4 mb-1">{{ config.titre }}</h1>
        <p class="text-secondary mb-0">
          Rattachement administratif de l&rsquo;offre de soins, synchronis&eacute; avec le serveur.
        </p>
      </div>
      <button v-if="store.can('sanitaire.create')" class="btn btn-primary profile-save-btn" type="button" @click="openAjout">
        <i class="bi bi-plus-lg"></i>
        Ajouter
      </button>
    </header>

    <section class="evaluation-kpis mb-3">
      <article class="card metric-card">
        <i class="bi bi-geo-alt text-primary"></i>
        <span>{{ lignes.length }}</span>
        <small>{{ config.titre }}</small>
      </article>
      <article class="card metric-card">
        <i class="bi bi-funnel text-success"></i>
        <span>{{ lignesFiltrees.length }}</span>
        <small>{{ filtreActif || search ? 'Apr&egrave;s filtre' : 'Enregistrements' }}</small>
      </article>
      <article v-if="config.enfant" class="card metric-card">
        <i class="bi bi-diagram-3 text-warning"></i>
        <span>{{ enfants.length }}</span>
        <small>{{ config.enfant.libelle }}</small>
      </article>
    </section>

    <section v-if="config.parents.length" class="card mb-3">
      <div class="card-body">
        <div class="reference-threat-panel">
          <div v-for="parent in config.parents" :key="parent.champ">
            <label class="form-label" :for="'filter' + parent.champ">{{ parent.label }}</label>
            <select :id="'filter' + parent.champ" class="form-select" :value="filtres[parent.champ]"
              @change="changerFiltre(parent.champ, $event.target.value)">
              <option value="">Toutes</option>
              <option v-for="option in optionsFiltre(parent)" :key="option.id" :value="option.id">
                {{ option.lib }}
              </option>
            </select>
          </div>
          <div class="entity-card">
            <strong>{{ lignesFiltrees.length }}</strong>
            <small>{{ config.titre }} retenues</small>
          </div>
          <button v-if="filtreActif" class="btn btn-sm btn-light align-self-end" type="button" @click="reinitialiserFiltres">
            <i class="bi bi-x-circle"></i>
            Tout afficher
          </button>
        </div>
      </div>
    </section>

    <section class="card">
      <div class="card-body">
        <div class="users-toolbar">
          <div class="section-title mb-0">
            <i class="bi bi-list-ul"></i>
            <h3>{{ config.titre }} <small class="text-secondary">({{ lignesFiltrees.length }})</small></h3>
          </div>
          <div class="input-group users-search">
            <span class="input-group-text"><i class="bi bi-search"></i></span>
            <input v-model="search" class="form-control" type="search" placeholder="Rechercher"
              :aria-label="'Rechercher : ' + config.titre">
          </div>
        </div>

        <div class="table-responsive">
          <table class="table align-middle mb-0">
            <thead>
              <tr>
                <th>{{ config.court }}</th>
                <th v-for="parent in config.parents" :key="parent.champ">{{ parent.label }}</th>
                <th v-if="config.nature">Nature</th>
                <th v-if="config.enfant" class="text-end">{{ config.enfant.libelle }}</th>
                <th class="text-end">Actions</th>
              </tr>
            </thead>
            <tbody>
              <tr v-if="lignesAffichees.length === 0">
                <td :colspan="2 + config.parents.length + (config.nature ? 1 : 0) + (config.enfant ? 1 : 0)"
                  class="text-center text-secondary">
                  {{ chargement ? 'Chargement des données…' : 'Aucune entrée trouvée.' }}
                </td>
              </tr>
              <tr v-for="row in lignesAffichees" :key="row.id">
                <td><strong>{{ row.lib }}</strong></td>
                <td v-for="parent in config.parents" :key="parent.champ">
                  {{ libelleDe(parent.source, row[parent.champ]) }}
                </td>
                <td v-if="config.nature">
                  <span v-if="row.nature">{{ row.nature }}</span>
                  <span v-else class="text-secondary fst-italic">Non renseign&eacute;e</span>
                </td>
                <td v-if="config.enfant" class="text-end">{{ enfantsDe(row.id) }}</td>
                <td class="text-end">
                  <button v-if="store.can('sanitaire.edit')" class="btn btn-sm btn-light table-action" type="button"
                    title="Modifier" @click="openEdition(row)"><i class="bi bi-pencil"></i></button>
                  <button v-if="store.can('sanitaire.delete')" class="btn btn-sm btn-light table-action text-danger"
                    type="button" title="Supprimer" @click="supprimer(row)"><i class="bi bi-trash"></i></button>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="restantes > 0" class="text-center mt-3">
          <button class="btn btn-light btn-sm" type="button" @click="limite += TRANCHE">
            Afficher plus ({{ restantes }} restantes)
          </button>
        </div>
      </div>
    </section>

    <div v-if="formOpen" class="modal fade show d-block" tabindex="-1" role="dialog" style="z-index: 1050"
      @click.self="formOpen = false">
      <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
          <form @submit.prevent="enregistrer">
            <div class="modal-header">
              <h5 class="modal-title">{{ formIsNew ? config.nouveau : 'Modifier : ' + config.court }}</h5>
              <button type="button" class="btn-close" aria-label="Fermer" @click="formOpen = false"></button>
            </div>
            <div class="modal-body">
              <div class="mb-3">
                <label class="form-label" :for="'sante' + config.table">{{ config.court }}</label>
                <input :id="'sante' + config.table" v-model="form.lib" class="form-control" type="text" required>
              </div>
              <div v-if="config.nature" class="mb-3">
                <label class="form-label" for="santeNature">Nature</label>
                <input id="santeNature" v-model="form.nature" class="form-control" type="text" list="santeNatures">
                <datalist id="santeNatures">
                  <option v-for="nature in natures" :key="nature" :value="nature"></option>
                </datalist>
              </div>
              <div v-for="parent in config.parents" :key="parent.champ" class="mb-3">
                <label class="form-label" :for="'sante' + parent.champ">{{ parent.label }}</label>
                <select :id="'sante' + parent.champ" class="form-select" :value="form[parent.champ]"
                  @change="changerRattachement(parent, $event.target.value)" required>
                  <option value="" disabled>S&eacute;lectionner</option>
                  <option v-for="option in optionsForm(parent)" :key="option.id" :value="option.id">
                    {{ option.lib }}
                  </option>
                </select>
              </div>

              <div v-if="formError" class="alert alert-danger py-2 mb-0">{{ formError }}</div>
            </div>
            <div class="modal-footer">
              <button type="button" class="btn btn-light" @click="formOpen = false">Annuler</button>
              <button type="submit" class="btn btn-primary">Enregistrer</button>
            </div>
          </form>
        </div>
      </div>
    </div>
  </section>
</template>
