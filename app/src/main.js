import { createApp, nextTick } from 'vue'
import { router } from './route.js'
import { createPinia } from 'pinia'

import App from './App.vue'
import { boot, startReferenceLoad, initialPull, runSyncCycle } from './boot'
import { startSyncScheduler } from './sync'
import { useStore } from './store'
import { applyDocumentLocale } from './i18n'

// ---------------------------------------------------------------
// DEMARRAGE — séquence organisée (voir src/boot.js)
//   0. fuseau horaire local (stockage GMT / affichage local)
//   A. chargement local  : 1. hiérarchie sanitaire (seed.json)
//                          → 2. menaces + évaluations
//   3. lancement de l'application (montage Vue)
//   4. NIVEAU 1 : pull initial (PULL UNIQUEMENT), attendu avant la
//      libération du préchargeur — l'app n'est fonctionnelle qu'ensuite.
//   5. NIVEAU 2 : cycle push + pull toutes les 120 s, démarré une fois
//      l'application fonctionnelle (ordonnanceur reprogrammé après chaque
//      cycle, donc 120 s après un échec/timeout).
// ---------------------------------------------------------------
const releasePreloader = () => {
  if (typeof window.releasePreloader === 'function') window.releasePreloader()
  else document.body.classList.add('loaded')
}

const start = async () => {
  // Langue enregistrée (ou français par défaut) appliquée avant tout rendu.
  applyDocumentLocale()
  try {
    await boot()
  } catch (err) {
    // Un échec de démarrage local ne doit pas empêcher l'application de
    // s'afficher : les vues reposent aussi sur Dexie (auto-réouverture).
    console.error(`[boot] échec du chargement local : ${err}`)
  }

  const app = createApp(App)
  const pinia = createPinia()
  app.use(pinia)
  // Session restaurée AVANT le premier cycle de navigation (garde de routes).
  const store = useStore()
  store.restoreSession()
  app.use(router)
  app.mount('#app')

  // Attendre la résolution de la navigation initiale AVANT de retirer le
  // préchargeur : sinon le RouterView est encore vide pendant un tick et on
  // voit un écran blanc entre le préchargeur et la page. Le double
  // requestAnimationFrame garantit que le premier écran est peint avant le
  // fondu de sortie.
  try {
    await router.isReady()
  } catch (err) {
    console.error('[router] navigation initiale échouée :', err)
  }
  await nextTick()

  // NIVEAU 1 — pull initial : PULL UNIQUEMENT, attendu avant de libérer le
  // préchargeur (l'« attente de chargement des données » est prévu à cet effet).
  // Les routes de synchronisation étant authentifiées, un visiteur non
  // connecté ne doit pas déclencher un 401 au démarrage : le pull initial
  // est rejoué après la connexion (Login.vue).
  if (store.isLoggedIn) {
    try {
      await initialPull()
    } catch (err) {
      console.error(`[sync] pull initial : ${err}`)
    }
  }

  requestAnimationFrame(() => requestAnimationFrame(() => {
    releasePreloader()
    // Détails lourds (aires + ESS) : après le premier rendu, pour ne pas
    // retarder l'affichage. Les écrans concernés les attendent au besoin.
    setTimeout(startReferenceLoad, 1000)
  }))

  // NIVEAU 2 — application fonctionnelle : cycle push/pull toutes les 120 s.
  // Démarré AVANT la vérification de session : si `auth/me` bloque, la
  // synchronisation ne doit pas attendre indéfiniment pour démarrer.
  // L'ordonnanceur reprogramme le cycle suivant APRÈS la fin du courant :
  // après un timeout de 45 s (connexion instable), on attend bien 120 s
  // avant la prochaine tentative. runSyncCycle() tient l'état du bouton du
  // footer à jour : la synchro automatique est visible pendant le processus.
  // Sans session ouverte, les routes de synchronisation refuseraient chaque
  // cycle : l'ordonnanceur attend donc une connexion pour travailler.
  startSyncScheduler(() => (store.isLoggedIn ? runSyncCycle() : Promise.resolve()))

  // La session locale n'est qu'un cache d'affichage : on demande au
  // serveur de confirmer que le jeton est toujours valable (mot de
  // passe changé, compte bloqué, session révoquée depuis un autre
  // poste). Un refus ferme la session ; la garde de routes renvoie
  // alors l'utilisateur vers /login.
  await store.refreshSession().catch(err => {
    console.error('[auth] vérification de session échouée :', err)
    return { ok: false }
  })
}

start()