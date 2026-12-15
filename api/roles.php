<?php
// ---------------------------------------------------------------
// ROLES ET PERMISSIONS — COPIE SERVEUR de app/src/auth.js
// ---------------------------------------------------------------
//   Le client garde la main sur l'AFFICHAGE (libelles, menus,
//   options de formulaires) ; le serveur garde la main sur
//   l'AUTORISATION. Une route refuse TOUJOURS l'appel, meme si
//   l'interface a laisse passer : masquer un bouton n'est pas une
//   mesure de securite.
//
//   Toute evolution de la matrice doit etre appliquee dans LES DEUX
//   fichiers (app/src/auth.js et api/roles.php) ; sinon un role peut
//   se voir granted cote interface et refuse cote serveur, ou
//   l'inverse.
//
//   Roles (cahier des charges) :
//     Master      : tous les droits
//     Admin       : creer les utilisateurs (sans supprimer) ; creer,
//                   modifier, supprimer et valider les evaluations
//     Editeur     : modifier les evaluations
//     Observateur : visualisation seule
// ---------------------------------------------------------------

class Roles
{
    // Ordre de presentation (miroir de ROLE_ORDER cote client).
    public static function order()
    {
        return ['Master', 'Admin', 'Editeur', 'Observateur'];
    }

    // Libelles courts affiches (miroir de ROLE_LABELS cote client).
    public static function labels()
    {
        return [
            'Master' => 'Master',
            'Admin' => 'Admin',
            'Editeur' => 'Editeur',
            'Observateur' => 'Observateur'
        ];
    }

    // Etats possibles d'un compte. Les LIBELLES sont volontairement
    // identiques a ceux du client (table Dexie `users`) : la colonne
    // `etat` circule telle quelle entre l'API et l'interface, un
    // libelle different afficherait « Bloque » la ou l'utilisateur
    // attend « Bloqué ». La connexion MySQL est en utf8mb4
    // (cf. config.php), l'aller-retour est donc sans perte.
    public static function states()
    {
        return ['Actif', 'Bloqué'];
    }

    // Matrice des droits. Une permission absente vaut refus.
    public static function permissions()
    {
        return [
            // --- utilisateurs ---
            'users.view' => ['Master', 'Admin'],
            'users.create' => ['Master', 'Admin'],
            'users.edit' => ['Master', 'Admin'],
            'users.delete' => ['Master'],
            'users.manage.master' => ['Master'],
            // --- evaluations ---
            'evaluation.create' => ['Master', 'Admin'],
            'evaluation.edit' => ['Master', 'Admin', 'Editeur'],
            'evaluation.delete' => ['Master', 'Admin'],
            'evaluation.validate' => ['Master', 'Admin'],
            // --- referentiel sanitaire (provinces, zones, aires, ESS) ---
            'sanitaire.view' => ['Master', 'Admin'],
            'sanitaire.create' => ['Master', 'Admin'],
            'sanitaire.edit' => ['Master', 'Admin'],
            'sanitaire.delete' => ['Master'],
            // --- remote / sauvegarde serveur ---
            'remote.view' => ['Master', 'Admin']
        ];
    }

    // Le role porte-t-il la permission ?
    public static function can($role, $permission)
    {
        $map = self::permissions();
        if (!isset($map[$permission])) return false;
        return in_array((string) $role, $map[$permission], true);
    }

    // Role connu de l'application ?
    public static function exists($role)
    {
        return in_array((string) $role, self::order(), true);
    }

    // Libelle affichable d'un role (fallback : le role brut).
    public static function label($role)
    {
        $labels = self::labels();
        return $labels[(string) $role] ?? (string) $role;
    }

    public static function isMaster($role)
    {
        return (string) $role === 'Master';
    }
}
