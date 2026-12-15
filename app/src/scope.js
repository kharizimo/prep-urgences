// ---------------------------------------------------------------
// PÉRIMÈTRE PROVINCIAL DES ÉVALUATIONS
// ---------------------------------------------------------------
//   Règle : un utilisateur dont le compte porte une province ne voit
//   que les évaluations de cette province. Le rôle Master conserve
//   une vue nationale. Une province vide ne restreint rien.
//
//   « Niveau Central » est une province virtuelle : un compte qui la
//   porte ne voit donc QUE les évaluations de niveau central.
//
//   Les libellés stockés ne sont pas normalisés (« Nord-Kivu » dans
//   les comptes, « Nord Kivu » dans le référentiel) : toute
//   comparaison passe par normalizeProvince() pour éviter qu'une
//   différence d'accent, de tiret ou de casse ouvre ou ferme à tort
//   l'accès. Le serveur (api/engine.php) applique la même règle.
// ---------------------------------------------------------------
import { db } from './db'

export const CENTRAL_PROVINCE = 'Niveau Central'

// Minuscules, sans accents, séparateurs ramenés à un espace.
export const normalizeProvince = value => String(value ?? '')
    .normalize('NFD')
    .replace(/[\u0300-\u036f]/g, '')
    .toLowerCase()
    .replace(/[^a-z0-9]+/g, ' ')
    .trim()

export const sameProvince = (a, b) =>
    normalizeProvince(a) === normalizeProvince(b)

// null = aucune restriction (Master, ou compte sans province).
export const provinceScope = user => {
    if (!user || user.role === 'Master') return null
    const province = String(user.province ?? '').trim()
    if (!province) return null
    return normalizeProvince(province)
}

export const evaluationInScope = (evaluation, user) => {
    const scope = provinceScope(user)
    if (scope === null) return true
    return normalizeProvince(evaluation?.province) === scope
}

// Filtre d'écran (sélecteur de province) : reste distinct du périmètre
// de sécurité, mais compare les libellés de la même façon.
export const matchesProvinceFilter = (evaluation, province) =>
    !province || sameProvince(evaluation?.province, province)

export const aliveEvaluation = evaluation =>
    !!evaluation && evaluation.deleted !== true

// Évaluations visibles par l'utilisateur : vivantes + dans son périmètre.
export const loadScopedEvaluations = async user => {
    const rows = await db.evaluations.toArray()
    return rows.filter(row =>
        aliveEvaluation(row) && evaluationInScope(row, user)
    )
}

// Liste de provinces proposée dans les filtres : réduite à celle du
// compte lorsque celui-ci est restreint.
export const scopedProvinces = (user, provinces) => {
    if (provinceScope(user) === null) return provinces
    return [String(user.province)]
}
