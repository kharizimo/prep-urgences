// ---------------------------------------------------------------
// RÉFÉRENTIEL SANITAIRE — extraction des listes hiérarchiques
// ---------------------------------------------------------------
//   Structure administrative : Province → Zone de santé →
//   Aire de santé → ESS (établissement de soins de santé).
//   Sources : tables Dexie dédiées (seed.json chargée au démarrage
//   via loadSeedCore / loadSeedAires / loadSeedEss — voir db.js / boot.js) :
//     provinces    (id, lib)
//     zones_sante  (id, lib, province_id)
//     aires_sante  (id, lib, province_id, zone_sante_id)
//     ess          (id, lib, province_id, zone_sante_id, aire_sante_id)
//
//   Les signatures conservent les paramètres par NOM (libellé) pour
//   rester compatibles avec l'extraction existante (store.js,
//   FormView.vue) ; on résout le libellé vers l'id avant de filtrer.
//   Les lignes en soft-delete (deleted=true) sont écartées.
//
//   getProvinces()                    : toutes les provinces
//   getZonesSante(province)           : zones de santé d'une province
//   getAiresSante(province, zone)     : aires de santé d'une zone
//   getEss(province, zone, aire)      : établissements d'une aire
// ---------------------------------------------------------------
import { db, ensureAiresLoaded, ensureEssLoaded } from './db'

const clean = value => String(value ?? '').trim()

const distinct = values =>
    [...new Set(values.filter(Boolean))].sort((a, b) => a.localeCompare(b, 'fr'))

const alive = row => row && row.deleted !== true

const lib = row => clean(row?.lib?.replace(/\s+/g, ' '))

const resolveProvince = async libelle => {
    const row = await db.provinces.where('lib').equals(clean(libelle)).first()
    return alive(row) ? row : null
}

const resolveZone = async (provinceId, libelle) => {
    const row = await db.zones_sante
        .where('province_id').equals(provinceId)
        .filter(z => z.lib === clean(libelle))
        .first()
    return alive(row) ? row : null
}

const resolveAire = async (zoneId, libelle) => {
    await ensureAiresLoaded()
    const row = await db.aires_sante
        .where('zone_sante_id').equals(zoneId)
        .filter(a => a.lib === clean(libelle))
        .first()
    return alive(row) ? row : null
}

const zonesOf = async provinceId => {
    const rows = await db.zones_sante.where('province_id').equals(provinceId).toArray()
    return distinct(rows.filter(alive).map(lib))
}

const airesOf = async provinceId => {
    await ensureAiresLoaded()
    const rows = await db.aires_sante.where('province_id').equals(provinceId).toArray()
    return distinct(rows.filter(alive).map(lib))
}

const essOf = async provinceId => {
    await ensureEssLoaded()
    const rows = await db.ess.where('province_id').equals(provinceId).toArray()
    return distinct(rows.filter(alive).map(lib))
}

export const getProvinces = async () => {
    const rows = await db.provinces.toArray()
    return distinct(rows.filter(alive).map(lib))
}

// Variantes utilisées par le champ Entité du formulaire d'évaluation :
// chaque niveau ne dépend que de la province sélectionnée.
export const getProvince = async () => getProvinces()

export const getZoneSante = async (province = '') => {
    const prov = await resolveProvince(province)
    if (!prov) return []
    return zonesOf(prov.id)
}

export const getAireSante = async (province = '') => {
    const prov = await resolveProvince(province)
    if (!prov) return []
    return airesOf(prov.id)
}

export const getESS = async (province = '') => {
    const prov = await resolveProvince(province)
    if (!prov) return []
    return essOf(prov.id)
}

export const getZonesSante = async (province = '') => {
    const prov = await resolveProvince(province)
    if (!prov) return []
    return zonesOf(prov.id)
}

export const getAiresSante = async (province = '', zone = '') => {
    const prov = await resolveProvince(province)
    if (!prov) return []
    const zoneRow = await resolveZone(prov.id, zone)
    if (!zoneRow) return []
    await ensureAiresLoaded()
    const rows = await db.aires_sante.where('zone_sante_id').equals(zoneRow.id).toArray()
    return distinct(rows.filter(alive).map(lib))
}

export const getEss = async (province = '', zone = '', aire = '') => {
    const prov = await resolveProvince(province)
    if (!prov) return []
    const zoneRow = await resolveZone(prov.id, zone)
    if (!zoneRow) return []
    const aireRow = await resolveAire(zoneRow.id, aire)
    if (!aireRow) return []
    await ensureEssLoaded()
    const rows = await db.ess.where('aire_sante_id').equals(aireRow.id).toArray()
    return distinct(rows.filter(alive).map(lib))
}

export { clean, distinct }