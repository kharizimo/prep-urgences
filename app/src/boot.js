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
//     4. Pull initial (niveau 1) : PULL UNIQUEMENT, attendu avant la
//        libération du préchargeur (initialPull()).
//     5. Une fois fonctionnelle : cycle push+pull toutes les 120 s,
//        piloté par startSyncScheduler() dans main.js (niveau 2).
//
//  NB : aucun compte n'est créé ici. Les utilisateurs vivent dans la
//  base en ligne (`auth_users`) et sont administrés par l'API
//  (c=users) ; la table Dexie `users` n'est plus qu'un cache
//  d'affichage. Voir src/auth.js et src/usersApi.js.
// ---------------------------------------------------------------
import { ref } from 'vue'
import { db, loadSeedCore, loadFixtures, ensureSyncFields, ensureLocalReset, ensureAiresLoaded, ensureEssLoaded } from './db'
import { detectTimezone } from './datetime'
import { pushPending, pull, withSyncLock, flushPendingPurge, purgeExcludedTables } from './sync'
import { t } from './i18n'

// Fuseau horaire local détecté (réactif — consommable par les vues).
export const localTimezone = ref(detectTimezone())

export const AUDITABLE_ALL = [
    'provinces', 'zones_sante', 'aires_sante',
    'ess', 'menaces', 'piliers', 'exigences', 'questions',
    'evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions',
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
        // 0. Réinitialisation unique de la base locale demandée
        await ensureLocalReset(tx)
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

// 3 — NIVEAU 1 : au lancement / rechargement, PULL UNIQUEMENT.
//     Appelé AVANT la libération du préchargeur : l'utilisateur attend donc
//     la fin du rapatriement des données serveur. Aucun push n'est effectué
//     à ce stade (les fixtures locales ne sont pas envoyées au démarrage).
//     Une purge éventuellement en attente reste appliquée au préalable : ce
//     n'est pas un push, mais une condition de sécurité pour ne pas rapatrier
//     des évaluations qui doivent justement être effacées côté serveur.
export const initialPull = async () => withSyncLock(async () => {
    const purgeResult = await flushPendingPurge()
    // Purge impossible ? On ne gèle plus tout : seules les tables visées sont
    // exclues du rapatriement pour ne pas annuler la suppression demandée.
    const excludeTables = purgeResult.ok ? new Set() : purgeExcludedTables(purgeResult.scope)
    if (!purgeResult.ok) console.error(`[sync] purge en attente : ${purgeResult.error}`)
    try {
        const pullResult = await pull({ excludeTables })
        if (!pullResult.ok) console.error(`[sync] pull initial échoué : ${pullResult.error}`)
        return { ok: pullResult.ok, purge: purgeResult, pull: pullResult, excludeTables }
    } catch (error) {
        console.error('[sync] pull initial échoué :', error)
        return { ok: false, purge: purgeResult, pull: { ok: false, error: String(error) }, excludeTables }
    }
})

// 5 — NIVEAU 2 : cycle complet push + pull, lancé toutes les 120 s par
//     l'ordonnanceur (main.js). Chaque appel est isolé.
let backgroundSyncInProgress = null

export const backgroundSync = () => {
    if (backgroundSyncInProgress) return backgroundSyncInProgress
    backgroundSyncInProgress = withSyncLock(async () => {
        // Une purge serveur en attente est tentée AVANT tout push/pull.
        // Si elle échoue, on ne bloque plus le cycle : seules les tables
        // visées par la purge sont exclues du pull, les autres continuent.
        const purgeResult = await flushPendingPurge()
        const excludeTables = purgeResult.ok ? new Set() : purgeExcludedTables(purgeResult.scope)
        if (!purgeResult.ok) console.error(`[sync] purge en attente : ${purgeResult.error}`)

        // `pushPending` (et non `syncNow`) : on est DÉJÀ dans le verrou,
        // rappeler `syncNow` (qui prend le verrou) provoquerait un interblocage.
        const pushResult = await pushPending()
        if (!pushResult.ok) console.error(`[sync] push échoué : ${pushResult.error}`)

        // Connexion instable : le push a expiré après 45 s. On abandonne le
        // cycle (pas de pull inutile) ; l'ordonnanceur patientera 120 s avant
        // la prochaine tentative.
        if (pushResult.timeout) {
            return {
                purge: purgeResult,
                push: pushResult,
                pull: { ok: false, error: t('errors.pushTimeoutSkipped') },
                excludeTables
            }
        }

        try {
            const pullResult = await pull({ excludeTables })
            if (!pullResult.ok) console.error(`[sync] pull échoué : ${pullResult.error}`)
            return { purge: purgeResult, push: pushResult, pull: pullResult, excludeTables }
        } catch (error) {
            console.error('[sync] pull échoué :', error)
            return { purge: purgeResult, push: pushResult, pull: { ok: false, error: String(error) }, excludeTables }
        }
    }).finally(() => { backgroundSyncInProgress = null })
    return backgroundSyncInProgress
}

// ---------------------------------------------------------------
// ÉTAT DE SYNCHRONISATION PARTAGÉ
// Le bouton du footer consomme cet état : les cycles AUTOMATIQUES (toutes
// les 120 s) y sont donc visibles exactement comme un clic manuel.
// ---------------------------------------------------------------
export const syncStatus = ref('idle')   // idle|pending|syncing|synced|error
export const syncError = ref('')

let cycleInFlight = null

// Exécute un cycle complet (purge + push + pull) en tenant l'état à jour.
// Un seul cycle à la fois : cliquer pendant un cycle automatique réutilise
// la promesse en cours au lieu d'en démarrer un second.
export const runSyncCycle = () => {
    if (cycleInFlight) return cycleInFlight
    cycleInFlight = (async () => {
        syncStatus.value = 'syncing'
        syncError.value = ''
        try {
            const res = await backgroundSync()
            const steps = [res?.purge, res?.push, res?.pull].filter(Boolean)
            let failure = steps.find(step => step.ok === false)
            // Des lignes envoyées mais non confirmées par le serveur sont une
            // perte de données silencieuse : on la rend visible sur le bouton.
            if (!failure && res?.push?.unconfirmed > 0) {
                failure = { ok: false, error: t('errors.unconfirmed', { count: res.push.unconfirmed }) }
            }
            if (failure) {
                syncStatus.value = 'error'
                syncError.value = String(failure.error || t('errors.incompleteSync'))
            } else {
                syncStatus.value = 'synced'
            }
            return res
        } catch (error) {
            syncStatus.value = 'error'
            syncError.value = String(error)
            return { ok: false, error: String(error) }
        }
    })().finally(() => { cycleInFlight = null })
    return cycleInFlight
}

// Séquence complète de démarrage.
export const boot = async () => {
    readTimezone()          // 0. fuseau horaire local
    await loadLocalData()   // A. chargement local (1. coeur hiérarchie, 2. menaces+éval.)
    // -> 3. lancement de l'application : appelé par main.js à la suite.
    // Les détails volumineux sont lancés par main.js APRÈS le montage, pour
    // ne pas retarder l'affichage de la première page.
}