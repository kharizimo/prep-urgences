import { computed, unref } from 'vue'

// ---------------------------------------------------------------
// ÉVALUATIONS COURANTES
// ---------------------------------------------------------------
//   Une évaluation est dite « courante » lorsqu'elle est la plus
//   récemment validée parmi TOUTES les évaluations qui partagent la
//   même identité :
//       axe | menace_id | province | niveau | entite
//
//   Les brouillons (etat !== 'Valide') et les enregistrements en
//   suppression logique (deleted = true) ne peuvent pas être courants.
//   La récence est donnée par update_at (horodatage posé lors de la
//   validation, cf. EvaluationDetail.vue), avec repli sur periode
//   puis create_at pour les anciennes lignes sans horodatage.
// ---------------------------------------------------------------

// Identité d'une évaluation : deux lignes avec la même clé sont deux
// versions successives de la même évaluation.
export const evaluationIdentityKey = evaluation => [
  evaluation?.axe,
  evaluation?.menace_id,
  evaluation?.province,
  evaluation?.niveau,
  evaluation?.entite
].map(value => String(value ?? '')).join('|')

const firstFilled = (...values) =>
  values.map(value => String(value ?? '')).find(value => value !== '') || ''

const validationTime = evaluation =>
  firstFilled(evaluation.update_at, evaluation.periode, evaluation.create_at)

// Sélecteur pur : ne garde que la version courante de chaque identité.
export const currentEvaluations = evaluations => {
  const latest = new Map()

  for (const evaluation of evaluations || []) {
    if (!evaluation || evaluation.deleted === true || evaluation.etat !== 'Valide') continue

    const key = evaluationIdentityKey(evaluation)
    const current = latest.get(key)

    if (!current || validationTime(evaluation) > validationTime(current)) {
      latest.set(key, evaluation)
    }
  }

  return [...latest.values()]
}

// Ancien nom conservé pour compatibilité : les écrans d'accueil
// parlaient de « dernière évaluation valide », c'est la même notion.
export const latestValidEvaluations = currentEvaluations

// ---------------------------------------------------------------
// REF COMPUTED — à utiliser depuis un composant / composable :
//
//   const courantes = useCurrentEvaluations(evaluations)   // ref provenant de Dexie
//   const courantes = useCurrentEvaluations(() => db.evaluations...) // getter
//   const filtrees  = useCurrentEvaluations(evaluations, e => e.province === 'Kwilu')
//   const filtrees  = useCurrentEvaluations(evaluations, {axe:'Rapide', province:'Kwilu'})
//
// `source` : tableau, ref, ou fonction retournant l'un des deux.
// `filter` : prédicat OU objet de critères (champs de l'évaluation ;
//            une valeur vide signifie « pas de filtre » sur ce champ).
// ---------------------------------------------------------------
const matchesCriteria = (evaluation, criteria) => {
  if (!criteria) return true
  if (typeof criteria === 'function') return criteria(evaluation)

  return Object.entries(criteria).every(([field, value]) => {
    if (value === '' || value === null || value === undefined) return true
    if (field === 'menace_id') return String(evaluation.menace_id) === String(value)
    return evaluation[field] === value
  })
}

export const useCurrentEvaluations = (source, filter) => computed(() => {
  const rows = unref(typeof source === 'function' ? source() : source)
  const courantes = currentEvaluations(rows)
  return filter ? courantes.filter(evaluation => matchesCriteria(evaluation, filter)) : courantes
})
