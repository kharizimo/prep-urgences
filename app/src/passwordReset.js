// ---------------------------------------------------------------
// REINITIALISATION DU MOT DE PASSE PAR CODE OTP (cote client)
// ---------------------------------------------------------------
//   Les comptes sont dans la base EN LIGNE (`auth_users`) et le mot de
//   passe est hache par le serveur (bcrypt). Le client ne calcule
//   plus aucun hash et ne possede plus aucun compte : le flux complet
//   passe par l'API.
//
//   Etapes :
//     1. requestOtp(email)      -> l'API verifie que le compte existe
//                                  (sans jamais le reveler), genere le
//                                  code et l'envoie
//     2. verifyOtp(email, code) -> l'API verifie et delivre un jeton
//     3. applyNewPassword(...)  -> l'API ecrit ELLE-MEME le nouveau
//                                  mot de passe et revoque les
//                                  sessions ouvertes du compte
//
//   L'adresse et le jeton restent EN MEMOIRE : rien ne transite dans
//   l'URL, l'historique du navigateur ou le stockage persistant.
//   Un rechargement de page invalide donc la procedure (il faut
//   recommencer), ce qui est le comportement attendu pour un flux
//   sensible.
// ---------------------------------------------------------------
import { ref } from 'vue'
import { call } from './authApi'
import { MIN_PASSWORD_LENGTH } from './auth'

// Adresse en cours de procedure (jamais persistee).
export const resetEmail = ref('')
// Jeton delivre par l'API a l'etape 2.
export const resetToken = ref('')

const NETWORK_ERROR = 'Serveur indisponible. La réinitialisation par e-mail nécessite un accès à la base en ligne.'

// L'e-mail est normalise comme sur le serveur : c'est la cle de toute
// la procedure, elle doit etre identique a chaque etape.
const normalize = email => String(email ?? '').trim().toLowerCase()

// Appel un endpoint `?c=password&action=...`.
// Convention de reponse de l'API : { ok:true, … } | { ok:false, error }.
const callPassword = async (action, body) => {
  const result = await call('password', action, { auth: false, body })
  return result.network ? { ok: false, error: NETWORK_ERROR } : result
}

// Etape 1 : demande d'envoi du code.
export const requestOtp = async email => {
  const address = normalize(email)
  if (!address) return { ok: false, error: 'Saisissez votre adresse e-mail.' }
  if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(address)) {
    return { ok: false, error: 'Adresse e-mail invalide.' }
  }

  const result = await callPassword('request', { email: address })
  // Le serveur repond toujours "ok", avec le MEME message, que le
  // compte existe ou non : l'API ne revele jamais quels e-mails sont
  // enregistres. On enchaîne donc systématiquement sur la saisie du
  // code — c'est le seul comportement qui ne transforme pas cette page
  // en annuaire des comptes existants.
  if (result.ok) resetEmail.value = address
  return result
}

// Etape 2 : verification du code.
export const verifyOtp = async (email, code) => {
  const address = normalize(email) || resetEmail.value
  const digits = String(code ?? '').replace(/\D+/g, '')
  if (!address) return { ok: false, error: 'Session expirée, recommencez la procédure.' }
  if (digits.length !== 6) return { ok: false, error: 'Le code comporte 6 chiffres.' }

  const result = await callPassword('verify', { email: address, code: digits })
  if (result.ok) {
    resetEmail.value = address
    resetToken.value = result.reset_token
  }
  return result
}

// Etape 3 : definition du nouveau mot de passe.
// Le mot de passe transite en clair sur le canal chiffre (HTTPS) de la
// requete et n'est jamais conserve ici : c'est le serveur qui le hache
// en base. La validation de longueur reste posee en amont pour un
// retour immediat, mais l'API la verifie aussi — elle reste l'arbitre.
export const applyNewPassword = async (email, password, confirmation) => {
  const address = normalize(email) || resetEmail.value
  const token = resetToken.value

  if (!address) return { ok: false, error: 'Session expirée, recommencez la procédure.' }
  if (!token) return { ok: false, error: 'Session expirée, recommencez la procédure.' }
  if (!password) return { ok: false, error: 'Le mot de passe est requis.' }
  if (password.length < MIN_PASSWORD_LENGTH) {
    return { ok: false, error: `Le mot de passe doit contenir au moins ${MIN_PASSWORD_LENGTH} caractères.` }
  }
  if (password !== confirmation) {
    return { ok: false, error: 'Les deux mots de passe ne correspondent pas.' }
  }

  const result = await callPassword('apply', {
    reset_token: token,
    mot_de_passe: password,
    confirmation
  })
  if (!result.ok) return result

  clearResetFlow()
  return { ok: true }
}

// Reinitialisation du jeton : le mot de passe d'un compte n'est jamais
// modifie dans le cadre de cette procedure, on oublie donc l'etat.
export const clearResetFlow = () => {
  resetEmail.value = ''
  resetToken.value = ''
}
