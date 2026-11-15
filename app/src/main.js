import { createApp, nextTick } from 'vue'
import { router } from './route.js'
import { createPinia } from 'pinia'

import App from './App.vue'
import { boot, backgroundSync, startReferenceLoad } from './boot'
import { syncInterval } from './sync'
import { useStore } from './store'

// ---------------------------------------------------------------
// DEMARRAGE — séquence organisée (voir src/boot.js)
//   0. fuseau horaire local (stockage GMT / affichage local)
//   A. chargement local  : 1. hiérarchie sanitaire (seed.json)
//                          → 2. menaces + évaluations
//   3. lancement de l'application (montage Vue)
//   4. synchronisation d'arrière-plan (push + pull), sans bloquer l'UI
// ---------------------------------------------------------------
const releasePreloader = () => {
  if (typeof window.releasePreloader === 'function') window.releasePreloader()
  else document.body.classList.add('loaded')
}

const start = async () => {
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
  requestAnimationFrame(() => requestAnimationFrame(() => {
    releasePreloader()
    // Détails lourds (aires + ESS) : après le premier rendu, pour ne pas
    // retarder l'affichage. Les écrans concernés les attendent au besoin.
    setTimeout(startReferenceLoad, 1000)
  }))

  // La session locale n'est qu'un cache d'affichage : on demande au
  // serveur de confirmer que le jeton est toujours valable (mot de
  // passe changé, compte bloqué, session révoquée depuis un autre
  // poste). Un refus ferme la session ; la garde de routes renvoie
  // alors l'utilisateur vers /login.
  const sessionResult = await store.refreshSession().catch(err => {
    console.error('[auth] vérification de session échouée :', err)
    return { ok: false }
  })

  // Ne pas lancer le push massif des fixtures depuis l'écran de connexion :
  // il peut monopoliser PHP et retarder la requête d'authentification.
  if (sessionResult.ok) backgroundSync()
  setInterval(() => {
    if (store.isLoggedIn) backgroundSync()
  }, syncInterval())
}

start()