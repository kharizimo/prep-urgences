// ---------------------------------------------------------------
// CLIENT API — authentification et annuaire des comptes
// ---------------------------------------------------------------
//   Les comptes vivent dans la base EN LIGNE (`auth_users`), plus dans
//   une table du navigateur. Ce module est le SEUL point de contact
//   avec les routes d'authentification :
//
//     POST index.php?c=auth&action=login     { email, mot_de_passe }
//     GET  index.php?c=auth&action=me        (Authorization: Bearer)
//     POST index.php?c=auth&action=logout    (Authorization: Bearer)
//     POST index.php?c=auth&action=password  { ancien, nouveau, confirmation }
//
//   Convention de reponse de l'API : { ok:true, … } | { ok:false, error }.
//   `call()` la respecte toujours et n leve jamais : l'interface
//   affiche le message, elle n'est pas un gestionnaire d'exceptions.
//
//   —— Jeton ——
//   Le serveur renvoie un jeton Bearer a usage de session. Il est
//   conserve dans localStorage pour survivre a un rechargement, et
//   renvoye dans l'en-tete `Authorization` de chaque appel. Aucun hash
//   de mot de passe ne transite ni ne vit ici : le serveur verifie
//   en base (bcrypt).
//   L'echeance annoncee au login (`expires_in`) est memorisee avec le
//   jeton : elle permet de fermer la session locale sans appel reseau
//   quand le jeton est deja expire (plus de 401 inutile en console).
//   Le serveur reste seul juge de la validite d'un jeton.
//
//   —— Hors ligne ——
//   Toute la partie auth est en LIGNE par nature. Un echec reseau est
//   donc distingue d'un refus (401/403) et remonte un message explicite
//   plutot qu'un « identifiants incorrects » trompeur.
// ---------------------------------------------------------------
import { syncApiUrl, syncTimeout } from './sync'
import { t } from './i18n'

const TOKEN_KEY = 'prep-urgences.token'
// Horodatage (ms) de l'expiration annoncee au login. Pure optimisation
// locale : le serveur reste seul juge de la validite d'un jeton.
const TOKEN_EXPIRES_KEY = 'prep-urgences.token.expires_at'

// Jeton de session (null si absent / stockage indisponible).
export const getToken = () => {
  try {
    return localStorage.getItem(TOKEN_KEY) || null
  } catch {
    return null
  }
}

export const setToken = (token, expiresIn) => {
  try {
    if (token) {
      localStorage.setItem(TOKEN_KEY, token)
      const seconds = Number(expiresIn)
      if (Number.isFinite(seconds) && seconds > 0) {
        localStorage.setItem(TOKEN_EXPIRES_KEY, String(Date.now() + seconds * 1000))
      } else {
        localStorage.removeItem(TOKEN_EXPIRES_KEY)
      }
    } else {
      localStorage.removeItem(TOKEN_KEY)
      localStorage.removeItem(TOKEN_EXPIRES_KEY)
    }
  } catch { /* stockage indisponible : non bloquant */ }
}

export const clearToken = () => setToken(null)

// Le jeton est-il deja expire d'apres l'echeance enregistree au login ?
// Sert UNIQUEMENT a eviter un appel voue a un 401 (bruit console) : on ne
// s'en sert jamais pour autoriser quoi que ce soit. Une echeance absente
// (jeton anterieur a cette version) laisse le serveur arbitrer.
export const isTokenExpired = () => {
  if (!getToken()) return true
  let expiresAt
  try {
    expiresAt = Number(localStorage.getItem(TOKEN_EXPIRES_KEY))
  } catch {
    return false
  }
  if (!Number.isFinite(expiresAt) || expiresAt <= 0) return false
  // Marge de 5 s : latence reseau et petite derive d'horloge.
  return Date.now() >= expiresAt - 5000
}

// Messages résolus à l'appel : la langue peut changer sans recharger le module.
const networkError = () => t('errors.network')
const sessionExpired = () => t('errors.sessionExpired')

// Appel generique de l'API.
//   method : 'GET' | 'POST'   (POST par defaut : toutes les routes
//                             d'auth sont des actions)
//   auth   : true  -> joint l'en-tete Authorization
//   query  : filtres passes dans la chaine de requete
export const call = async (c, action, { method = 'POST', body, auth = true, query } = {}) => {
  const base = syncApiUrl()
  let apiBase = base
  if (apiBase && !apiBase.endsWith('/')) apiBase = apiBase + '/'
  const url = new URL(apiBase + 'index.php', window.location.origin)
  url.searchParams.set('c', c)
  url.searchParams.set('action', action)
  Object.entries(query || {}).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') url.searchParams.set(key, value)
  })

  const headers = { Accept: 'application/json' }
  if (method === 'POST') headers['Content-Type'] = 'application/json'
  const token = auth ? getToken() : null
  if (token) headers.Authorization = `Bearer ${token}`

  // Même borne de temps que la synchronisation : sans cela un `auth/me`
  // bloqué (serveur injoignable, PHP occupé) peut empêcher le démarrage de
  // l'application — et donc de l'ordonnanceur — pendant plusieurs minutes.
  const controller = new AbortController()
  const timer = setTimeout(() => controller.abort(), syncTimeout())
  try {
    const response = await fetch(url.toString(), {
      method,
      headers,
      signal: controller.signal,
      ...(method === 'POST' ? { body: JSON.stringify(body || {}) } : {})
    })

    let json
    try {
      json = await response.json()
    } catch {
      return { ok: false, error: t('errors.unreadable', { status: response.status }) }
    }

    if (!json || json.ok !== true) {
      return {
        ok: false,
        status: response.status,
        code: json?.code,
        error: json?.error || (response.status === 401 ? sessionExpired() : t('errors.serverRefused'))
      }
    }

    return { ok: true, status: response.status, ...json }
  } catch (err) {
    return {
      ok: false,
      error: controller.signal.aborted
        ? t('errors.timeout', { seconds: Math.round(syncTimeout() / 1000) })
        : networkError(),
      network: true
    }
  } finally {
    clearTimeout(timer)
  }
}

// ---------------------------------------------------------------
// AUTH
// ---------------------------------------------------------------

// Connexion : { ok, user, token, error? }
export const apiLogin = async (email, password) => {
  const address = String(email ?? '').trim().toLocaleLowerCase()
  if (!address || !password) return { ok: false, error: t('errors.credentialsRequired') }

  const result = await call('auth', 'login', {
    auth: false,
    body: { email: address, mot_de_passe: password }
  })
  if (!result.ok) return result

  // `expires_in` (secondes) est memorise avec le jeton : il permet de
  // fermer la session localement quand le jeton est deja expire.
  setToken(result.token, result.expires_in)
  return { ok: true, user: result.user, expiresIn: result.expires_in }
}

// Profil du porteur du jeton : sert a confirmer au demarrage que la
// session Resta ouverte cote serveur. Un refus ferme la session locale.
export const apiMe = async () => {
  const result = await call('auth', 'me', { method: 'GET' })
  if (!result.ok) return result
  return { ok: true, user: result.user, permissions: result.permissions || [] }
}

// Deconnexion : le jeton est revoque cote serveur. Rattrape en cas
// d'echec reseau — la session locale part dans tous les cas.
export const apiLogout = async () => {
  const result = await call('auth', 'logout')
  clearToken()
  return result.ok ? { ok: true } : { ok: true, error: result.error }
}

// Changement du mot de passe par l'utilisateur connecte.
export const changePassword = async (ancien, nouveau, confirmation) =>
  call('auth', 'password', { body: { ancien, nouveau, confirmation } })
