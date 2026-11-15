// ---------------------------------------------------------------
// DEMARRAGE DE L'APPLICATION — séquence organisée
// ---------------------------------------------------------------
//  0. Récupération du fuseau horaire local.
//     Stockage en GMT, affichage en fuseau local (datetime.js).
//  A. Chargement local
//     1. Fixtures : hiérarchie sanitaire (provinces, zones de santé,
//        aires de santé, ess) depuis seed.json, avec champs de
//        synchronisation (create_at/update_at = now GMT,
//        sync_status='pending_update', deleted=false).
//     2. Chargement des menaces (référentiel fixtures) puis des
//        évaluations, avec le même traitement des variables de
//        synchronisation (champs d'audit garantis sur chaque ligne).
//     3. Lancement de l'application (retour de boot() → montage Vue).
//     4. Synchronisation d'arrière-plan : on recherche les nouvelles
//        données côté serveur (push des attentes puis pull des
//        référentiels), sans bloquer l'interface.
//
//  NB : aucun compte n'est créé ici. Les utilisateurs vivent dans la
//  base en ligne (`auth_users`) et sont administrés par l'API
//  (c=users) ; la table Dexie `users` n'est plus qu'un cache
//  d'affichage. Voir src/auth.js et src/usersApi.js.
// ---------------------------------------------------------------
import { ref } from 'vue'
import { db, loadSeedCore, loadFixtures, ensureSyncFields, ensureAiresLoaded, ensureEssLoaded } from './db'
import { detectTimezone } from './datetime'
import { pushPending, pull, withSyncLock, flushPendingPurge } from './sync'

// Fuseau horaire local détecté (réactif — consommable par les vues).
export const localTimezone = ref(detectTimezone())

export const AUDITABLE_ALL = [
    'provinces', 'zones_sante', 'aires_sante',
    'ess', 'menaces', 'piliers', 'exigences',
    'evaluations', 'evaluation_piliers', 'evaluation_exigences',
    'users'
]

// 0 — fuseau horaire local persistant (stockage GMT, affichage local).
const readTimezone = () => {
    const tz = detectTimezone()
    localTimezone.value = tz
    try {
        localStorage.setItem('prep-urgences.tz', JSON.stringify(tz))
    } catch { /* stockage indisponible : non bloquant */ }
    return tz
}

// 1 + 2 — Chargement local (hiérarchie sanitaire → menaces → évaluations).
export const loadLocalData = async () => {
    await db.open()
    await db.transaction('rw', AUDITABLE_ALL, async tx => {
        // 1. coeur de la hiérarchie sanitaire (provinces → zones)
        await loadSeedCore(tx)
        // 2. menaces (référentiel fixtures) puis évaluations auditées
        await loadFixtures(tx)
        await ensureSyncFields(tx)
    })
}

// Détails volumineux de la hiérarchie (aires + ESS) : chargés après le
// montage, sans bloquer l'affichage. Les écrans qui en dépendent les
// attendent via ensureAiresLoaded / ensureEssLoaded (src/ess.js, référentiel).
export const startReferenceLoad = () => {
    ensureAiresLoaded().catch(err => console.error(`[seed] aires : ${err}`))
    ensureEssLoaded().catch(err => console.error(`[seed] ess : ${err}`))
}

// 4 — Recherche de synchronisation avec le serveur, en arrière-plan :
//     on transmet les attentes locales, puis on reçoit les nouvelles
//     données des tables de référence. Chaque appel est isolé.
let backgroundSyncInProgress = null

export const backgroundSync = () => {
    if (backgroundSyncInProgress) return backgroundSyncInProgress
    backgroundSyncInProgress = withSyncLock(async () => {
        // Une purge serveur en attente doit passer AVANT tout push/pull :
        // - inutile de pousser des évaluations qui seraient aussitôt effacées ;
        // - le pull est suspendu pour ne pas rapatrier les lignes à supprimer.
        const purgeResult = await flushPendingPurge()
        if (!purgeResult.ok) {
            console.error(`[sync] purge en attente : ${purgeResult.error}`)
            return {
                purge: purgeResult,
                push: { ok: false, sent: 0, error: 'purge serveur en attente' },
                pull: { ok: false, error: 'pull suspendu : purge serveur en attente' }
            }
        }

        // `pushPending` (et non `syncNow`) : on est DÉJÀ dans le verrou,
        // rappeler `syncNow` (qui prend le verrou) provoquerait un interblocage.
        const pushResult = await pushPending()
        if (!pushResult.ok) console.error(`[sync] push échoué : ${pushResult.error}`)

        try {
            const pullResult = await pull()
            if (!pullResult.ok) console.error(`[sync] pull échoué : ${pullResult.error}`)
            return { purge: purgeResult, push: pushResult, pull: pullResult }
        } catch (error) {
            console.error('[sync] pull échoué :', error)
            return { purge: purgeResult, push: pushResult, pull: { ok: false, error: String(error) } }
        }
    }).finally(() => { backgroundSyncInProgress = null })
    return backgroundSyncInProgress
}

// Séquence complète de démarrage.
export const boot = async () => {
    readTimezone()          // 0. fuseau horaire local
    await loadLocalData()   // A. chargement local (1. coeur hiérarchie, 2. menaces+éval.)
    // -> 3. lancement de l'application : appelé par main.js à la suite.
    // Les détails volumineux sont lancés par main.js APRÈS le montage, pour
    // ne pas retarder l'affichage de la première page.
}