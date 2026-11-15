// ---------------------------------------------------------------
// CLIENT API — ANNUAIRES DES COMPTES (table `auth_users` en ligne)
// ---------------------------------------------------------------
//   Toutes les écritures passent par le serveur : c'est lui qui
//   verifie les droits (api/roles.php), qui refuse les doublons et
//   qui applique les regles « creer sans supprimer » / « un Master
//   gere les Master ». Le client n'applique ces regles que pour
//   l'ergonomie de l'interface — jamais pour la securite.
//
//     GET  index.php?c=users&action=list      (Bearer, users.view)
//     POST index.php?c=users&action=create    (Bearer, users.create)
//     POST index.php?c=users&action=update    (Bearer, users.edit)
//     POST index.php?c=users&action=etat      (Bearer, users.edit)
//     POST index.php?c=users&action=delete    (Bearer, users.delete)
//     POST index.php?c=users&action=password  (Bearer, users.edit)
//
//   —— Cache local ——
//   Les profils recus sont recopiés dans la table Dexie `users` pour
//   que la page reste lisible hors ligne. Ce cache ne contient AUCUN
//   secret (l'API ne renvoie jamais de hash) et n'autorise RIEN : il
//   est ecrase au prochain `list`.
// ---------------------------------------------------------------
import { call } from './authApi'
import { db, nowUTC } from './db'

// Recopie le profil serveur dans le cache local. `create_at` et
// `update_at` sont poses explicitement (avec sync_status='synced') :
// sans cela le hook d'audit de Dexie marquerait chaque ligne
// 'pending_update' pour une synchronisation qui, elle, n'a jamais lieu
// (les comptes ne sont pas dans AUDIT_TABLES).
const cacheProfiles = async profiles => {
  if (!profiles.length) return
  try {
    await db.users.bulkPut(profiles.map(user => ({
      id: user.id,
      nom: user.nom,
      email: user.email,
      province: user.province || '',
      role: user.role,
      etat: user.etat,
      create_at: user.create_at || nowUTC(),
      update_at: user.update_at || nowUTC(),
      sync_status: 'synced',
      deleted: false
    })))
  } catch (err) {
    // Le cache est un confort, jamais une condition de reussite :
    // une base IndexedDB verrouillee ne doit pas faire echouer
    // l'affichage d'une liste pourtant bien recue du serveur.
    console.warn('Cache local des comptes non mis à jour :', err)
  }
}

// Retire du cache un profil absent de la liste serveur (supprime,
// renomme, ecarte par un filtre) : le cache ne doit jamais montrer
// un compte que le serveur ne connait plus.
const pruneCache = async profiles => {
  const ids = new Set(profiles.map(user => String(user.id)))
  try {
    const cached = await db.users.toArray()
    const stale = cached.filter(row => !ids.has(String(row.id))).map(row => row.id)
    if (stale.length) await db.users.bulkDelete(stale)
  } catch (err) {
    console.warn('Cache local des comptes non purgé :', err)
  }
}

// Liste des comptes (recherche et filtres appliques COTE SERVEUR).
export const listUsers = async ({ q = '', role = '', etat = '' } = {}) => {
  const result = await call('users', 'list', { method: 'GET', query: { q, role, etat } })
  if (!result.ok) return result

  await cacheProfiles(result.users)
  await pruneCache(result.users)
  return { ok: true, users: result.users, count: result.count, roles: result.roles, states: result.states }
}

// Creation d'un compte. Le mot de passe part en clair sur le canal
// chiffre : c'est le serveur qui le hache en base. Aucune trace n'est
// conservee cote client.
export const createUser = async form => {
  const result = await call('users', 'create', {
    body: {
      // UUID local : le cache et la ligne serveur portent la meme cle.
      id: crypto.randomUUID(),
      nom: form.nom,
      email: form.email,
      role: form.role,
      province: form.province || '',
      etat: form.etat || 'Actif',
      mot_de_passe: form.mot_de_passe
    }
  })
  if (!result.ok) return result
  await cacheProfiles([result.user])
  return { ok: true, user: result.user }
}

// Modification partielle. `patch` ne contient que les champs a
// modifier : le serveur ne touche pas aux autres.
export const updateUser = async (id, patch) => {
  const result = await call('users', 'update', { body: { id, ...patch } })
  if (!result.ok) return result
  await cacheProfiles([result.user])
  return { ok: true, user: result.user }
}

// Blocage / deblocage.
export const setUserEtat = async (id, etat) => {
  const result = await call('users', 'etat', { body: { id, etat } })
  if (!result.ok) return result
  await cacheProfiles([result.user])
  return { ok: true, user: result.user }
}

// Suppression LOGIQUE (le serveur conserve la ligne, coupe les
// sessions et libere pas l'adresse e-mail).
export const deleteUser = async id => {
  const result = await call('users', 'delete', { body: { id } })
  if (!result.ok) return result
  try {
    await db.users.delete(id)
  } catch (err) {
    console.warn('Cache local du compte supprime non purgé :', err)
  }
  return { ok: true, id: result.id }
}

// Reinitialisation du mot de passe d'un compte par un administrateur.
// Le secret choisi n'est conserve nulle part : il ne sert qu'a la
// requete.
export const resetUserPassword = async (id, motDePasse, confirmation) =>
  call('users', 'password', { body: { id, mot_de_passe: motDePasse, confirmation } })
