import { watch } from 'vue'
import { dataRevision } from './sync'

// ---------------------------------------------------------------
// RECHARGEMENT TEMPS RÉEL (dashboard + liste des évaluations)
//   À appeler depuis setup() avec la fonction de chargement de l'écran :
//     onMounted(load)
//     useRefreshOnPull(load)
//   Le watcher est enregistré dans le contexte du composant : Vue
//   l'arrête automatiquement lorsque le composant est détruit.
//   `dataRevision` n'avance qu'après un pull ayant réellement écrit
//   des lignes en IndexedDB (voir src/sync.js#pull).
// ---------------------------------------------------------------
export const useRefreshOnPull = load => watch(dataRevision, load)
