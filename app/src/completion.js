// ---------------------------------------------------------------
// ÉTAT DES EXIGENCES D'UNE ÉVALUATION
//   statut 'OUI' / 'NON'   : exigence statuée
//   statut ''              : N/A — équivalent d'une exigence statuée
//   statut 'N/A' en base   : ancienne écriture, traitée comme ''
//   statut null / absent   : exigence NON statuée
//   cote de 1 à 5          : exigence statuée (axe Rapide)
//
// Une exigence non statuée est une réponse qui n'a pas encore été
// donnée : elle ne compte ni comme OUI/NON, ni comme N/A.
// ---------------------------------------------------------------
export const hasCote = response =>
  Number.isInteger(response?.cote) && response.cote >= 1 && response.cote <= 5

const STATUTS_TRAITES = ['OUI', 'NON', '', 'N/A']

export const isExigenceTraitee = exigence => {
  const statut = exigence?.statut
  if (typeof statut === 'string' && STATUTS_TRAITES.includes(statut.trim())) return true
  return hasCote(exigence)
}

export const countExigencesNonTraitees = exigences =>
  exigences.reduce((count, exigence) => count + (isExigenceTraitee(exigence) ? 0 : 1), 0)
