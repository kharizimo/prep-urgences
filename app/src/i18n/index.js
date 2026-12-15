// ---------------------------------------------------------------
// INTERNATIONALISATION (i18n) — module maison, sans dépendance
// ---------------------------------------------------------------
//   - Dictionnaires statiques : locales/fr.json, locales/en.json
//   - `t(clé, params)`     : traduit une clé, avec interpolation {name}
//   - `tc(clé, count)`     : variante plurielle (clé.one / clé.other)
//   - `domainLabel(kind,v)`: libellé d'une VALEUR MÉTIER (axe, niveau,
//                            état, rôle, statut) sans modifier la valeur
//                            stockée en base.
//   - `setLocale(code)`    : change la langue, la persiste et met à jour
//                            <html lang>, <title> et les libellés
//                            statiques marqués data-i18n.
//
//   La langue courante est un `ref` : les templates qui appellent `t()`
//   sont automatiquement re-rendus au changement de langue.
// ---------------------------------------------------------------
import { ref } from 'vue'
import fr from './locales/fr.json'
import en from './locales/en.json'

export const SUPPORTED_LOCALES = [
  { code: 'fr', name: 'Français' },
  { code: 'en', name: 'English' }
]

const DICTIONARIES = { fr, en }
const FALLBACK_LOCALE = 'fr'
const STORAGE_KEY = 'prep.locale'

const detectLocale = () => {
  try {
    const stored = localStorage.getItem(STORAGE_KEY)
    if (stored && DICTIONARIES[stored]) return stored
  } catch { /* stockage indisponible */ }
  return FALLBACK_LOCALE
}

export const locale = ref(detectLocale())

// Résolution d'une clé pointée : "nav.dashboard" → dict.nav.dashboard.
const resolve = (dictionary, key) => key
  .split('.')
  .reduce((node, part) => (node && typeof node === 'object' ? node[part] : undefined), dictionary)

const interpolate = (message, params) => String(message).replace(
  /\{(\w+)\}/g,
  (match, name) => (params[name] != null ? String(params[name]) : match)
)

// Traduit une clé. Si elle est absente, on retombe sur le français puis
// sur la clé brute (visible en développement, jamais une page vide).
export const t = (key, params = {}) => {
  let message = resolve(DICTIONARIES[locale.value], key)
  if (message == null) message = resolve(DICTIONARIES[FALLBACK_LOCALE], key)
  if (message == null) return key
  // Une clé plurielle consultée via t() renvoie la forme « other ».
  if (typeof message === 'object') message = message.other ?? message.one
  if (message == null) return key
  return interpolate(message, params)
}

// Pluriel simple : singulier pour 1, pluriel sinon (0 inclus).
export const tc = (key, count, params = {}) => {
  const bucket = Number(count) === 1 ? 'one' : 'other'
  return t(`${key}.${bucket}`, { count, ...params })
}

// ---------------------------------------------------------------
// VALEURS MÉTIER — stockées telles quelles, traduites à l'affichage.
// La correspondance valeur stockée → clé de dictionnaire est explicite
// pour ne jamais dépendre d'une graphie (accents, apostrophes, alias).
// ---------------------------------------------------------------
const DOMAIN_SLUGS = {
  level: {
    'Niveau Central': 'central',
    DPS: 'dps',
    'Zones de santé': 'zones',
    'Aire de santé': 'aire',
    "Point d'Entrée": 'entry',
    ESS: 'ess'
  },
  axe: {
    Global: 'global',
    Hopitaux: 'hospitals',
    Hopital: 'hospitals',
    'Hôpital préparé': 'hospitals',
    'Hôpital': 'hospitals',
    Rapide: 'rapid'
  },
  evaluationState: {
    Valide: 'validated',
    Brouillon: 'draft'
  },
  userState: {
    Actif: 'active',
    'Bloqué': 'blocked',
    Bloque: 'blocked'
  },
  role: {
    Master: 'master',
    Admin: 'admin',
    Editeur: 'editor',
    Observateur: 'observer'
  },
  statut: {
    OUI: 'yes',
    NON: 'no',
    '': 'na'
  }
}

export const domainLabel = (kind, value) => {
  const slug = DOMAIN_SLUGS[kind]?.[value]
  if (slug) return t(`domain.${kind}.${slug}`)
  if (value == null || value === '') return ''
  return String(value)
}

// Met à jour la langue du document et les libellés statiques présents
// dans index.html (préchargeur) avant/après le montage de Vue.
export const applyDocumentLocale = () => {
  if (typeof document === 'undefined') return
  document.documentElement.lang = locale.value
  document.title = t('app.title')
  document.querySelectorAll('[data-i18n]').forEach(element => {
    element.textContent = t(element.dataset.i18n)
  })
  document.querySelectorAll('[data-i18n-aria-label]').forEach(element => {
    element.setAttribute('aria-label', t(element.dataset.i18nAriaLabel))
  })
  document.querySelectorAll('[data-i18n-alt]').forEach(element => {
    element.setAttribute('alt', t(element.dataset.i18nAlt))
  })
}

export const setLocale = code => {
  locale.value = DICTIONARIES[code] ? code : FALLBACK_LOCALE
  try { localStorage.setItem(STORAGE_KEY, locale.value) } catch { /* non bloquant */ }
  applyDocumentLocale()
}

export const toggleLocale = () => {
  setLocale(locale.value === 'fr' ? 'en' : 'fr')
}
