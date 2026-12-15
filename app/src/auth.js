// ---------------------------------------------------------------
// RÔLES ET PERMISSIONS — vue côté client
// ---------------------------------------------------------------
// Les COMPTES ne sont plus gérés en local : ils vivent dans la base en
// ligne (`auth_users`) et sont administrés par les routes /api
// (voir src/authApi.js et src/usersApi.js). Ce fichier ne décrit plus
// que ce que l'interface doit AFFICHER à partir du rôle reçu.
//
// Conséquence directe : le hachage du mot de passe (SHA-256 salé) et la
// création de comptes de démonstration ont disparu du navigateur.
// Aucun secret n'est calculé, stocké ni vérifié ici — le serveur le
// fait en base (bcrypt), et c'est lui seul qui décide.
//
// Rôles (cf. cahier des charges) :
//   Master      : tous les droits
//   Admin       : créer les utilisateurs (sans supprimer) ; créer, modifier,
//                 supprimer et valider les évaluations
//   Editeur     : modifier les évaluations
//   Observateur : visualisation seule
//
// La matrice ci-dessous est le MIROIR de api/roles.php. Elle sert
// uniquement à masquer l'interface : une route refusée par le serveur
// le reste, quoi que l'écran affiche.
// ---------------------------------------------------------------

// Libellés courts affichés dans l'interface.
export const ROLE_LABELS = {
    Master: 'Master',
    Admin: 'Admin',
    Editeur: 'Editeur',
    Observateur: 'Observateur'
}

// Ordre de présentation dans les menus déroulants.
export const ROLE_ORDER = ['Master', 'Admin', 'Editeur', 'Observateur']

// Droits par rôle. Ajouter une permission ici la rend disponible via store.can().
// (et, impérativement, dans api/roles.php).
export const ROLE_PERMISSIONS = {
    // --- utilisateurs ---
    'users.view': ['Master', 'Admin'],
    'users.create': ['Master', 'Admin'],
    'users.edit': ['Master', 'Admin'],
    'users.delete': ['Master'],                // "créer sans supprimer"
    'users.manage.master': ['Master'],         // créer/modifier un compte Master
    // --- évaluations ---
    'evaluation.create': ['Master', 'Admin'],
    'evaluation.edit': ['Master', 'Admin', 'Editeur'],
    'evaluation.delete': ['Master', 'Admin'],
    'evaluation.validate': ['Master', 'Admin'],
    // --- référentiel sanitaire (provinces, zones, aires, ESS) ---
    'sanitaire.view': ['Master', 'Admin'],
    'sanitaire.create': ['Master', 'Admin'],
    'sanitaire.edit': ['Master', 'Admin'],
    'sanitaire.delete': ['Master'],            // "créer sans supprimer"
    // --- remote / sauvegarde serveur ---
    'remote.view': ['Master', 'Admin']
}

// Règle de mot de passe — purement indicative : la longueur minimale
// est aussi vérifiée par l'API (AuthApi::MIN_PASSWORD_LENGTH), qui
// reste l'arbitre.
export const MIN_PASSWORD_LENGTH = 8

export const ROLE_OPTIONS = (allowed = ROLE_PERMISSIONS['users.create']) =>
    ROLE_ORDER.filter(role => allowed.includes(role))
