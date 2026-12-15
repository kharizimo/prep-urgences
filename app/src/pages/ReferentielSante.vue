<script setup>
// ---------------------------------------------------------------
// PYRAMIDE SANITAIRE — gestion unifiée des 4 niveaux de la hiérarchie
// sanitaire : Provinces → Zones de santé → Aires de santé → ESS.
//
//   Organisé sur le même modèle que « Risques sanitaires » (Referentiel.vue) :
//     - 4 cartes KPI en haut (Provinces, Zones de santé, Aires de santé, ESS) ;
//     - Barre d'onglets (axis-toggle) pour basculer entre les 4 niveaux + recherche ;
//     - Panneau de filtres hiérarchiques (Province → Zone → Aire) avec cartes de comptage ;
//     - Tableau avec navigation directe en cliquant sur le nombre d'enfants ;
//     - Boîte de dialogue d'ajout / modification et suppression logique en cascade.
// ---------------------------------------------------------------
import { computed, onMounted, onBeforeUnmount, reactive, ref, shallowRef, watch } from 'vue'
import { db, nowUTC, softDelete, ensureAiresLoaded, ensureEssLoaded } from '../db'
import { useStore } from '../store'
import { t } from '../i18n'

const props = defineProps({
  niveau: { type: String, default: 'provinces' }
})

const store = useStore()

const isMounted = ref(true)
onBeforeUnmount(() => {
  isMounted.value = false
  formOpen.value = false
})

const TYPES = ['provinces', 'zones_sante', 'aires_sante', 'ess']
const activeType = ref(TYPES.includes(props.niveau) ? props.niveau : 'provinces')

watch(() => props.niveau, value => {
  if (TYPES.includes(value)) activeType.value = value
})

const CONFIG = {
  provinces: {
    table: 'provinces',
    titreKey: 'health.levels.provinces.plural',
    courtKey: 'health.levels.provinces.singular',
    nouveauKey: 'health.levels.provinces.new',
    parents: [],
    enfant: { table: 'zones_sante', champ: 'province_id', labelKey: 'health.levels.zones.plural' }
  },
  zones_sante: {
    table: 'zones_sante',
    titreKey: 'health.levels.zones.plural',
    courtKey: 'health.levels.zones.singular',
    nouveauKey: 'health.levels.zones.new',
    parents: [{ champ: 'province_id', source: 'provinces', labelKey: 'common.province' }],
    enfant: { table: 'aires_sante', champ: 'zone_sante_id', labelKey: 'health.levels.aires.plural' }
  },
  aires_sante: {
    table: 'aires_sante',
    titreKey: 'health.levels.aires.plural',
    courtKey: 'health.levels.aires.singular',
    nouveauKey: 'health.levels.aires.new',
    parents: [
      { champ: 'province_id', source: 'provinces', labelKey: 'common.province' },
      { champ: 'zone_sante_id', source: 'zones_sante', labelKey: 'health.zone', depend: 'province_id' }
    ],
    enfant: { table: 'ess', champ: 'aire_sante_id', labelKey: 'health.levels.ess.plural' }
  },
  ess: {
    table: 'ess',
    titreKey: 'health.levels.ess.plural',
    courtKey: 'health.levels.ess.singular',
    nouveauKey: 'health.levels.ess.new',
    nature: true,
    parents: [
      { champ: 'province_id', source: 'provinces', labelKey: 'common.province' },
      { champ: 'zone_sante_id', source: 'zones_sante', labelKey: 'health.zone', depend: 'province_id' },
      { champ: 'aire_sante_id', source: 'aires_sante', labelKey: 'health.aire', depend: 'zone_sante_id' }
    ],
    enfant: null
  }
}

const ENFANTS = { provinces: 'zones_sante', zones_sante: 'aires_sante', aires_sante: 'ess', ess: null }
const RATTACHEMENT = { zones_sante: 'province_id', aires_sante: 'zone_sante_id', ess: 'aire_sante_id' }
const CASCADE_KEY = { provinces: 'provinces', zones_sante: 'zones', aires_sante: 'aires' }

const config = computed(() => CONFIG[activeType.value])

const typeLabels = computed(() => ({
  provinces: t('health.levels.provinces.plural'),
  zones_sante: t('health.levels.zones.plural'),
  aires_sante: t('health.levels.aires.plural'),
  ess: t('nav.ess')
}))

// Collections par niveau (shallowRef pour supporter ~9 691 aires et ~22 865 ESS sans surcharge réactive)
const rowsByTable = shallowRef({
  provinces: [],
  zones_sante: [],
  aires_sante: [],
  ess: []
})
const mapByTable = shallowRef({
  provinces: new Map(),
  zones_sante: new Map(),
  aires_sante: new Map(),
  ess: new Map()
})
const childCountsByTable = shallowRef({
  provinces: new Map(),
  zones_sante: new Map(),
  aires_sante: new Map()
})
const natures = shallowRef([])

const filtres = reactive({
  province_id: '',
  zone_sante_id: '',
  aire_sante_id: ''
})

const search = ref('')
const chargement = ref(true)
const limite = ref(200)
const TRANCHE = 200

const formOpen = ref(false)
const formIsNew = ref(true)
const formError = ref('')
const form = reactive({
  id: '',
  lib: '',
  nature: '',
  province_id: '',
  zone_sante_id: '',
  aire_sante_id: ''
})

const alive = row => row && row.deleted !== true

const sortByLib = (a, b) =>
  String(a.lib ?? '').localeCompare(String(b.lib ?? ''), 'fr', { numeric: true, sensitivity: 'base' })

const libelleDe = (table, id) => mapByTable.value[table]?.get(String(id))?.lib || '—'

const lignes = computed(() => rowsByTable.value[config.value.table] || [])

const optionsDe = (parent, porteur) => {
  const rows = rowsByTable.value[parent.source] || []
  const parentChoisi = parent.depend ? porteur[parent.depend] : ''
  if (!parentChoisi) return rows
  return rows.filter(row => String(row[parent.depend]) === String(parentChoisi))
}

const optionsFiltre = parent => optionsDe(parent, filtres)
const optionsForm = parent => optionsDe(parent, form)

const normalizedSearch = computed(() => search.value.trim().toLocaleLowerCase())
const filtreActif = computed(() => config.value.parents.some(parent => filtres[parent.champ]))

const lignesFiltrees = computed(() => lignes.value.filter(row => {
  const parentsOk = config.value.parents.every(parent =>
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

const enfantsDe = rowId => {
  const table = config.value.table
  return childCountsByTable.value[table]?.get(String(rowId)) || 0
}

const totalEnfantsFiltres = computed(() => {
  if (!config.value.enfant) return 0
  return lignesFiltrees.value.reduce((sum, row) => sum + enfantsDe(row.id), 0)
})

const setActiveType = type => {
  activeType.value = type
  search.value = ''
  limite.value = TRANCHE
}

// Navigation directe depuis le compteur d'enfants d'une ligne vers l'onglet enfant filtré
const ouvrirEnfants = row => {
  if (activeType.value === 'provinces') {
    filtres.province_id = String(row.id)
    filtres.zone_sante_id = ''
    filtres.aire_sante_id = ''
    setActiveType('zones_sante')
  } else if (activeType.value === 'zones_sante') {
    filtres.province_id = String(row.province_id || '')
    filtres.zone_sante_id = String(row.id)
    filtres.aire_sante_id = ''
    setActiveType('aires_sante')
  } else if (activeType.value === 'aires_sante') {
    filtres.province_id = String(row.province_id || '')
    filtres.zone_sante_id = String(row.zone_sante_id || '')
    filtres.aire_sante_id = String(row.id)
    setActiveType('ess')
  }
}

const changerFiltre = (champ, valeur) => {
  filtres[champ] = valeur
  if (champ === 'province_id') {
    filtres.zone_sante_id = ''
    filtres.aire_sante_id = ''
  } else if (champ === 'zone_sante_id') {
    filtres.aire_sante_id = ''
  }
}

const reinitialiserFiltres = () => {
  filtres.province_id = ''
  filtres.zone_sante_id = ''
  filtres.aire_sante_id = ''
}

watch(
  [search, activeType, () => `${filtres.province_id}|${filtres.zone_sante_id}|${filtres.aire_sante_id}`],
  () => { limite.value = TRANCHE }
)

const changerRattachement = (parent, valeur) => {
  form[parent.champ] = valeur
  config.value.parents
    .filter(item => item.depend === parent.champ)
    .forEach(item => { form[item.champ] = '' })
}

function videForm() {
  return {
    id: '',
    lib: '',
    nature: '',
    province_id: '',
    zone_sante_id: '',
    aire_sante_id: ''
  }
}

const proposerRattachements = () => {
  const currentConfig = config.value
  const choisis = {}
  for (let index = currentConfig.parents.length - 1; index >= 0; index--) {
    const parent = currentConfig.parents[index]
    const row = mapByTable.value[parent.source]?.get(String(filtres[parent.champ] || ''))
    if (!row) continue
    currentConfig.parents.forEach(item => {
      if (row[item.champ] != null) choisis[item.champ] = row[item.champ]
    })
    choisis[parent.champ] = row.id
    break
  }
  currentConfig.parents.forEach(parent => {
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
  config.value.parents.forEach(parent => { valeurs[parent.champ] = row[parent.champ] ?? '' })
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
  const currentConfig = config.value
  const lib = form.lib.trim()
  if (!lib) return (formError.value = t('health.labelRequired'))

  const payload = { lib }
  if (currentConfig.nature) payload.nature = form.nature.trim()
  for (const parent of currentConfig.parents) {
    const label = t(parent.labelKey)
    if (!form[parent.champ]) {
      return (formError.value = t('health.attachmentRequired', { label }))
    }
    const row = mapByTable.value[parent.source]?.get(String(form[parent.champ]))
    if (!row) {
      return (formError.value = t('health.attachmentNotFound', { label }))
    }
    if (parent.depend && String(row[parent.depend]) !== String(form[parent.depend])) {
      return (formError.value = t('health.attachmentMismatch', { label }))
    }
    payload[parent.champ] = form[parent.champ]
  }

  try {
    if (formIsNew.value) {
      await db.table(currentConfig.table).add({ ...payload, id: uuid() })
    } else {
      await db.table(currentConfig.table).update(form.id, payload)
      await propager(currentConfig.table, { ...payload, id: form.id })
    }
    if (!isMounted.value) return
    formOpen.value = false
    await charger()
    store.loadProvinces()
  } catch (err) {
    console.error('Erreur lors de la sauvegarde :', err)
    if (isMounted.value) formError.value = t('health.saveError')
  }
}

const cascader = async (table, ids) => {
  const enfant = ENFANTS[table]
  if (!enfant || !ids.length) return
  const champ = RATTACHEMENT[enfant]
  const touchees = (await db.table(enfant).toArray())
    .filter(row => alive(row) && ids.includes(String(row[champ])))
  if (!touchees.length) return
  const maintenant = nowUTC()
  await db.table(enfant).bulkUpdate(touchees.map(row => ({
    key: row.id,
    changes: { deleted: true, sync_status: 'pending_update', update_at: maintenant }
  })))
  await cascader(enfant, touchees.map(row => String(row.id)))
}

const supprimer = async row => {
  const currentConfig = config.value
  const rattaches = currentConfig.enfant ? enfantsDe(row.id) : 0
  const cascade = rattaches
    ? ' ' + t('health.deleteCascade', {
      count: rattaches,
      children: t(`health.deleteChildren.${CASCADE_KEY[activeType.value]}`)
    })
    : ''
  if (!window.confirm(t('health.deleteConfirm', { name: row.lib }) + cascade)) return
  await softDelete(currentConfig.table, row.id)
  await cascader(currentConfig.table, [String(row.id)])
  if (!isMounted.value) return
  await charger()
  store.loadProvinces()
}

const charger = async () => {
  chargement.value = true
  try {
    await Promise.all([ensureAiresLoaded(), ensureEssLoaded()])

    const [provRows, zoneRows, aireRows, essRows] = await Promise.all([
      db.provinces.filter(alive).toArray(),
      db.zones_sante.filter(alive).toArray(),
      db.aires_sante.filter(alive).toArray(),
      db.ess.filter(alive).toArray()
    ])
    if (!isMounted.value) return

    provRows.sort(sortByLib)
    zoneRows.sort(sortByLib)
    aireRows.sort(sortByLib)
    essRows.sort(sortByLib)

    rowsByTable.value = {
      provinces: provRows,
      zones_sante: zoneRows,
      aires_sante: aireRows,
      ess: essRows
    }

    mapByTable.value = {
      provinces: new Map(provRows.map(r => [String(r.id), r])),
      zones_sante: new Map(zoneRows.map(r => [String(r.id), r])),
      aires_sante: new Map(aireRows.map(r => [String(r.id), r])),
      ess: new Map(essRows.map(r => [String(r.id), r]))
    }

    const provCounts = new Map()
    for (const z of zoneRows) {
      const k = String(z.province_id)
      provCounts.set(k, (provCounts.get(k) || 0) + 1)
    }
    const zoneCounts = new Map()
    for (const a of aireRows) {
      const k = String(a.zone_sante_id)
      zoneCounts.set(k, (zoneCounts.get(k) || 0) + 1)
    }
    const aireCounts = new Map()
    for (const e of essRows) {
      const k = String(e.aire_sante_id)
      aireCounts.set(k, (aireCounts.get(k) || 0) + 1)
    }

    childCountsByTable.value = {
      provinces: provCounts,
      zones_sante: zoneCounts,
      aires_sante: aireCounts
    }

    natures.value = [...new Set(essRows.map(row => row.nature).filter(Boolean))]
      .sort((a, b) => a.localeCompare(b, 'fr'))
  } finally {
    if (isMounted.value) chargement.value = false
  }
}

onMounted(charger)
</script>

<template>
  <main class="py-4">
    <div class="container">
      <section class="evaluation-kpis mb-3">
        <article class="card metric-card">
          <i class="bi bi-geo text-primary"></i>
          <span>{{ rowsByTable.provinces.length }}</span>
          <small>{{ t('health.levels.provinces.plural') }}</small>
        </article>
        <article class="card metric-card">
          <i class="bi bi-diagram-2 text-success"></i>
          <span>{{ rowsByTable.zones_sante.length }}</span>
          <small>{{ t('health.levels.zones.plural') }}</small>
        </article>
        <article class="card metric-card">
          <i class="bi bi-bounding-box text-warning"></i>
          <span>{{ rowsByTable.aires_sante.length }}</span>
          <small>{{ t('health.levels.aires.plural') }}</small>
        </article>
        <article class="card metric-card">
          <i class="bi bi-hospital text-info"></i>
          <span>{{ rowsByTable.ess.length }}</span>
          <small>{{ t('health.levels.ess.plural') }}</small>
        </article>
      </section>

      <section class="card mb-3">
        <div class="card-body">
          <div class="referential-toolbar">
            <div class="axis-toggle btn-group" role="group" :aria-label="t('nav.pyramideSanitaire')">
              <button
                v-for="type in TYPES"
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
              <input
                v-model="search"
                class="form-control"
                type="search"
                :placeholder="t('common.search')"
                :aria-label="t('health.searchAria', { title: t(config.titreKey) })"
              >
            </div>
          </div>
        </div>
      </section>

      <section v-if="config.parents.length" class="card mb-3">
        <div class="card-body">
          <div class="reference-threat-panel">
            <div v-for="parent in config.parents" :key="parent.champ">
              <label class="form-label" :for="'filter_' + parent.champ">{{ t(parent.labelKey) }}</label>
              <select
                :id="'filter_' + parent.champ"
                class="form-select"
                :value="filtres[parent.champ]"
                @change="changerFiltre(parent.champ, $event.target.value)"
              >
                <option value="">{{ t('health.all') }}</option>
                <option v-for="option in optionsFiltre(parent)" :key="option.id" :value="option.id">
                  {{ option.lib }}
                </option>
              </select>
            </div>
            <div class="entity-card">
              <strong>{{ lignesFiltrees.length }}</strong>
              <small>{{ t('health.retained', { title: t(config.titreKey) }) }}</small>
            </div>
            <div v-if="config.enfant" class="entity-card">
              <strong>{{ totalEnfantsFiltres }}</strong>
              <small>{{ t(config.enfant.labelKey) }}</small>
            </div>
            <button v-if="filtreActif" class="btn btn-sm btn-light align-self-end" type="button" @click="reinitialiserFiltres">
              <i class="bi bi-x-circle"></i>
              {{ t('health.showAll') }}
            </button>
          </div>
        </div>
      </section>

      <section class="card">
        <div class="card-body">
          <div class="section-title justify-content-between">
            <span>
              <i class="bi bi-list-check"></i>
              <h3>{{ t(config.titreKey) }} <small class="text-secondary">({{ lignesFiltrees.length }})</small></h3>
            </span>
            <button v-if="store.can('sanitaire.create')" class="btn btn-sm btn-primary" type="button" @click="openAjout">
              <i class="bi bi-plus-lg"></i>
              {{ t(config.nouveauKey) }}
            </button>
          </div>

          <div class="table-responsive">
            <table class="table align-middle mb-0">
              <thead>
                <tr>
                  <th>{{ t(config.courtKey) }}</th>
                  <th v-for="parent in config.parents" :key="parent.champ">{{ t(parent.labelKey) }}</th>
                  <th v-if="config.nature">{{ t('common.nature') }}</th>
                  <th v-if="config.enfant" class="text-end">{{ t(config.enfant.labelKey) }}</th>
                  <th class="text-end">{{ t('common.actions') }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-if="lignesAffichees.length === 0">
                  <td
                    :colspan="2 + config.parents.length + (config.nature ? 1 : 0) + (config.enfant ? 1 : 0)"
                    class="text-center text-secondary"
                  >
                    {{ chargement ? t('health.loading') : t('health.empty') }}
                  </td>
                </tr>
                <tr v-for="row in lignesAffichees" :key="row.id">
                  <td><strong>{{ row.lib }}</strong></td>
                  <td v-for="parent in config.parents" :key="parent.champ">
                    {{ libelleDe(parent.source, row[parent.champ]) }}
                  </td>
                  <td v-if="config.nature">
                    <span v-if="row.nature">{{ row.nature }}</span>
                    <span v-else class="text-secondary fst-italic">{{ t('common.notProvided') }}</span>
                  </td>
                  <td v-if="config.enfant" class="text-end">
                    <button class="btn btn-sm btn-light" type="button" @click="ouvrirEnfants(row)">
                      {{ enfantsDe(row.id) }}
                    </button>
                  </td>
                  <td class="text-end">
                    <button
                      v-if="store.can('sanitaire.edit')"
                      class="btn btn-sm btn-light table-action"
                      type="button"
                      :title="t('common.edit')"
                      @click="openEdition(row)"
                    >
                      <i class="bi bi-pencil"></i>
                    </button>
                    <button
                      v-if="store.can('sanitaire.delete')"
                      class="btn btn-sm btn-light table-action text-danger"
                      type="button"
                      :title="t('common.delete')"
                      @click="supprimer(row)"
                    >
                      <i class="bi bi-trash"></i>
                    </button>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>

          <div v-if="restantes > 0" class="text-center mt-3">
            <button class="btn btn-light btn-sm" type="button" @click="limite += TRANCHE">
              {{ t('health.showMore', { count: restantes }) }}
            </button>
          </div>
        </div>
      </section>

      <div
        v-if="formOpen"
        class="modal fade show d-block"
        tabindex="-1"
        role="dialog"
        style="z-index: 1050"
        @click.self="formOpen = false"
      >
        <div class="modal-dialog modal-dialog-centered">
          <div class="modal-content">
            <form @submit.prevent="enregistrer">
              <div class="modal-header">
                <h5 class="modal-title">{{ formIsNew ? t(config.nouveauKey) : t('health.editTitle', { label: t(config.courtKey) }) }}</h5>
                <button type="button" class="btn-close" :aria-label="t('common.close')" @click="formOpen = false"></button>
              </div>
              <div class="modal-body">
                <div class="mb-3">
                  <label class="form-label" :for="'sante' + config.table">{{ t(config.courtKey) }}</label>
                  <input :id="'sante' + config.table" v-model="form.lib" class="form-control" type="text" required>
                </div>
                <div v-if="config.nature" class="mb-3">
                  <label class="form-label" for="santeNature">{{ t('common.nature') }}</label>
                  <input id="santeNature" v-model="form.nature" class="form-control" type="text" list="santeNatures">
                  <datalist id="santeNatures">
                    <option v-for="nature in natures" :key="nature" :value="nature"></option>
                  </datalist>
                </div>
                <div v-for="parent in config.parents" :key="parent.champ" class="mb-3">
                  <label class="form-label" :for="'sante' + parent.champ">{{ t(parent.labelKey) }}</label>
                  <select
                    :id="'sante' + parent.champ"
                    class="form-select"
                    :value="form[parent.champ]"
                    required
                    @change="changerRattachement(parent, $event.target.value)"
                  >
                    <option value="" disabled>{{ t('health.select') }}</option>
                    <option v-for="option in optionsForm(parent)" :key="option.id" :value="option.id">
                      {{ option.lib }}
                    </option>
                  </select>
                </div>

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
