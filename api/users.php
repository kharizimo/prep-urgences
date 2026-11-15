<?php
// ---------------------------------------------------------------
// DIRECTOIRE DES UTILISATEURS — CRUD sur la base EN LIGNE
// ---------------------------------------------------------------
//   Launch : api/index.php?c=users&action=<action>
//   Toutes les routes exigent un jeton valide ET la permission
//   correspondante (voir api/roles.php) :
//
//   GET  action=list     users.view    -> { ok, count, users:[…] }
//        ?q=&role=&etat= (filtres optionnels)
//   POST action=create   users.create  { id?, nom, email, role, province?, etat?, mot_de_passe }
//   POST action=update   users.edit    { id, nom?, email?, role?, province?, etat? }
//   POST action=etat     users.edit    { id, etat }
//   POST action=delete   users.delete  { id }        (suppression LOGIQUE)
//   POST action=password users.edit    { id, mot_de_passe, confirmation? }
//
//   Réponse : { ok:true, … } | { ok:false, error:"…" }
//   `pwd` n'est JAMAIS renvoyé : la projection `publicUser()`
//   (AuthApi) est la seule sortie possible de cette classe.
//
//   —— Règles métier (cahier des charges) ——
//     * « creer sans supprimer » : seul un Master supprime.
//     * « les comptes Master ne sont gérés que par un Master » :
//       un Admin ne peut ni lire-modifier, ni bloquer, ni supprimer,
//       ni deCONTOLE le mot de passe d'un compte Master.
//     * un Master ne peut ni se bloquer, ni se retirer son propre rôle,
//       ni se supprimer : sans cela un seul compte peut se verrouiller
//       hors de la base.
//     * l'email est la cle du compte : unicite garantie par
//       l'index unique SQL, on la verifie en amont pour renvoyer un
//       message lisible plutot qu'une erreur 1062.
//     * la suppression est LOGIQUE (colonne `deleted`) : le compte
//       reste identifiable et les evaluations qui le referencent
//       gardent un auteur. Le compte est deconnecte immediatement.
//
//   —— Cache local ——
//   Le client conserve une copie des profils dans sa table Dexie
//   `users` pour l'affichage hors ligne ; cette copie ne contient
//   AUCUN secret et n'autorise RIEN. Toute ecriture passe par ici.
// ---------------------------------------------------------------

require_once(__DIR__ . '/roles.php');

class UsersApi
{
    protected $db;
    protected $auth;

    public function __construct(\PDO $db, AuthApi $auth)
    {
        $this->db = $db;
        $this->auth = $auth;
    }

    // Projection : jamais de `pwd`, jamais de hash de session.
    protected function project(array $row)
    {
        return $this->auth->publicUser($row);
    }

    // -------------------------------------------------------------
    // action=list — annuaire complet (recherche cote serveur).
    // -------------------------------------------------------------
    public function list($payload = [])
    {
        $guard = $this->auth->require('users.view');
        if (!$guard['ok']) return $guard;

        $q = trim((string) ($payload['q'] ?? ''));
        $role = trim((string) ($payload['role'] ?? ''));
        $etat = trim((string) ($payload['etat'] ?? ''));

        $where = ['deleted = 0'];
        $args = [];

        if ($q !== '') {
            // jokers % et _ echappes : une recherche « a_b » ne doit pas
            // se comporter comme un motif regex sur la colonne.
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
            $where[] = '(nom like ? or email like ? or province like ?)';
            $args[] = $like;
            $args[] = $like;
            $args[] = $like;
        }
        if ($role !== '' && Roles::exists($role)) {
            $where[] = 'role = ?';
            $args[] = $role;
        }
        if ($etat !== '' && in_array($etat, Roles::states(), true)) {
            $where[] = 'etat = ?';
            $args[] = $etat;
        }

        $sql = "select * from `auth_users` where " . implode(' and ', $where)
            . ' order by (role = \'Master\') desc, nom asc';
        $stmt = $this->db->prepare($sql);
        $stmt->execute($args);

        $users = array_map([$this, 'project'], $stmt->fetchAll() ?: []);

        return [
            'ok' => true,
            'count' => count($users),
            'users' => $users,
            'roles' => Roles::order(),
            'states' => Roles::states()
        ];
    }

    // -------------------------------------------------------------
    // action=create
    // -------------------------------------------------------------
    public function create($payload)
    {
        $guard = $this->auth->require('users.create');
        if (!$guard['ok']) return $guard;

        $actor = $guard['user'];
        $error = $this->validate($payload, null, $actor);
        if ($error !== null) {
            http_response_code(422);
            return $error;
        }

        $email = $this->auth->normalizeEmail($payload['email']);
        if ($this->emailTaken($email, null)) {
            http_response_code(409);
            return ['ok' => false, 'error' => "L’e-mail « {$email} » est déjà utilisé."];
        }

        // L'identifiant peut venir du client (UUID) : le cache local
        // et la ligne serveur portent alors la meme cle. Sinon il est
        // genere ici.
        $id = trim((string) ($payload['id'] ?? ''));
        if ($id === '' || !preg_match('/^[A-Za-z0-9_-]{8,64}$/', $id)) {
            $id = $this->auth->generateId();
        } elseif ($this->auth->findById($id, true) !== null) {
            http_response_code(409);
            return ['ok' => false, 'error' => 'Un compte porte déjà cet identifiant.'];
        }

        $now = $this->auth->timestamp();
        $stmt = $this->db->prepare("insert into `auth_users`
            (id, nom, email, pwd, province, role, etat, create_at, update_at, deleted)
            values (?, ?, ?, ?, ?, ?, ?, ?, ?, 0)");
        $stmt->execute([
            $id,
            trim((string) $payload['nom']),
            $email,
            password_hash((string) $payload['mot_de_passe'], PASSWORD_DEFAULT),
            $this->province($payload),
            (string) $payload['role'],
            (string) ($payload['etat'] ?? 'Actif'),
            $now,
            $now
        ]);

        $row = $this->auth->findById($id);
        return ['ok' => true, 'user' => $this->project($row)];
    }

    // -------------------------------------------------------------
    // action=update — champs partiels.
    // -------------------------------------------------------------
    public function update($payload)
    {
        $guard = $this->auth->require('users.edit');
        if (!$guard['ok']) return $guard;

        $target = $this->target($payload);
        if (isset($target['error'])) {
            http_response_code($target['code'] ?? 422);
            return ['ok' => false, 'error' => $target['error']];
        }

        $error = $this->validate($payload, $target['row'], $guard['user']);
        if ($error !== null) {
            http_response_code(422);
            return $error;
        }

        $sets = [];
        $args = [];
        foreach (['nom', 'role', 'etat'] as $field) {
            if (array_key_exists($field, $payload)) {
                $sets[] = "`{$field}` = ?";
                $args[] = trim((string) $payload[$field]);
            }
        }
        if (array_key_exists('province', $payload)) {
            $sets[] = 'province = ?';
            $args[] = $this->province($payload);
        }
        if (array_key_exists('email', $payload)) {
            $email = $this->auth->normalizeEmail($payload['email']);
            if ($this->emailTaken($email, $target['row']['id'])) {
                http_response_code(409);
                return ['ok' => false, 'error' => "L’e-mail « {$email} » est déjà utilisé."];
            }
            $sets[] = 'email = ?';
            $args[] = $email;
        }

        if (!$sets) {
            return ['ok' => true, 'user' => $this->project($target['row'])];
        }

        $sets[] = 'update_at = ?';
        $args[] = $this->auth->timestamp();
        $args[] = $target['row']['id'];

        $stmt = $this->db->prepare('update `auth_users` set ' . implode(', ', $sets) . ' where id = ?');
        $stmt->execute($args);

        // Un compte bloque ne doit pas rester connecte ailleurs.
        if (isset($payload['etat']) && $payload['etat'] !== 'Actif') {
            $this->auth->revokeAllFor($target['row']['id']);
        }

        return ['ok' => true, 'user' => $this->project($this->auth->findById($target['row']['id']))];
    }

    // -------------------------------------------------------------
    // action=etat — bloquer / debloquer.
    // -------------------------------------------------------------
    public function setEtat($payload)
    {
        $guard = $this->auth->require('users.edit');
        if (!$guard['ok']) return $guard;

        $target = $this->target($payload);
        if (isset($target['error'])) {
            http_response_code($target['code'] ?? 422);
            return ['ok' => false, 'error' => $target['error']];
        }
        if (Roles::isMaster($target['row']['role']) && !Roles::can($guard['user']['role'], 'users.manage.master')) {
            http_response_code(403);
            return ['ok' => false, 'error' => 'Seul un compte Master peut modifier un compte Master.'];
        }
        if (Roles::isMaster($guard['user']['role']) && $this->isSelf($guard['user'], $target['row'])) {
            http_response_code(422);
            return ['ok' => false, 'error' => 'Impossible de bloquer votre propre compte.'];
        }

        $etat = (string) ($payload['etat'] ?? '');
        if (!in_array($etat, Roles::states(), true)) {
            http_response_code(422);
            return ['ok' => false, 'error' => 'État invalide.'];
        }

        $stmt = $this->db->prepare("update `auth_users` set etat = ?, update_at = ? where id = ?");
        $stmt->execute([$etat, $this->auth->timestamp(), $target['row']['id']]);

        if ($etat !== 'Actif') {
            $this->auth->revokeAllFor($target['row']['id']);
        }

        return ['ok' => true, 'user' => $this->project($this->auth->findById($target['row']['id']))];
    }

    // -------------------------------------------------------------
    // action=delete — suppression LOGIQUE.
    // -------------------------------------------------------------
    public function delete($payload)
    {
        $guard = $this->auth->require('users.delete');
        if (!$guard['ok']) return $guard;

        $target = $this->target($payload);
        if (isset($target['error'])) {
            http_response_code($target['code'] ?? 422);
            return ['ok' => false, 'error' => $target['error']];
        }
        if (Roles::isMaster($target['row']['role']) && !Roles::can($guard['user']['role'], 'users.manage.master')) {
            http_response_code(403);
            return ['ok' => false, 'error' => 'Seul un compte Master peut supprimer un compte Master.'];
        }
        if ($this->isSelf($guard['user'], $target['row'])) {
            http_response_code(422);
            return ['ok' => false, 'error' => 'Impossible de supprimer votre propre compte.'];
        }

        $stmt = $this->db->prepare("update `auth_users` set deleted = 1, etat = ?, update_at = ? where id = ?");
        $stmt->execute([Roles::states()[1], $this->auth->timestamp(), $target['row']['id']]);

        // Un compte supprime est deconnecte partout immediatement.
        $this->auth->revokeAllFor($target['row']['id']);

        return ['ok' => true, 'id' => (string) $target['row']['id'], 'deleted' => true];
    }

    // -------------------------------------------------------------
    // action=password — reinitialisation par un administrateur.
    //   L'administrateur choisit le nouveau mot de passe et le
    //   communique hors application a l'interesse ; l'API se contente
    //   de l'ecrire et de revoquer les sessions ouvertes.
    // -------------------------------------------------------------
    public function resetPassword($payload)
    {
        $guard = $this->auth->require('users.edit');
        if (!$guard['ok']) return $guard;

        $target = $this->target($payload);
        if (isset($target['error'])) {
            http_response_code($target['code'] ?? 422);
            return ['ok' => false, 'error' => $target['error']];
        }
        if (Roles::isMaster($target['row']['role']) && !Roles::can($guard['user']['role'], 'users.manage.master')) {
            http_response_code(403);
            return ['ok' => false, 'error' => 'Seul un compte Master peut gérer le mot de passe d’un compte Master.'];
        }
        // Changer SON propre mot de passe sans connaitre l'ancien
        // transformerait cette page en porte de deroblement : la
        // session volee suffirait a reprendre le compte. On renvoie
        // vers la procedure dediee, qui exige la boite e-mail.
        if ($this->isSelf($guard['user'], $target['row'])) {
            http_response_code(422);
            return ['ok' => false, 'error' => 'Pour votre propre compte, utilisez la procédure « mot de passe oublié » : elle vérifie votre accès à la boîte e-mail.'];
        }

        $password = (string) ($payload['mot_de_passe'] ?? $payload['password'] ?? '');
        $confirmation = $payload['confirmation'] ?? null;
        $check = $this->auth->checkPassword($password, $confirmation);
        if (isset($check['error'])) {
            http_response_code(422);
            return $check;
        }

        // writePassword revoque les sessions : l'utilisateur doit se
        // reconnecter avec le nouveau mot de passe.
        $this->auth->writePassword($target['row']['id'], $password);

        return ['ok' => true, 'id' => (string) $target['row']['id']];
    }

    // -------------------------------------------------------------
    // INTERNE
    // -------------------------------------------------------------

    // Ligne visee par la requete + gardes de securite.
    protected function target($payload)
    {
        $id = trim((string) ($payload['id'] ?? ''));
        if ($id === '') {
            return ['error' => 'Identifiant de compte manquant.', 'code' => 422];
        }
        $row = $this->auth->findById($id, true);
        if ($row === null) {
            return ['error' => 'Compte introuvable.', 'code' => 404];
        }
        if ((int) ($row['deleted'] ?? 0) === 1) {
            return ['error' => 'Ce compte a été supprimé.', 'code' => 410];
        }
        return ['row' => $row];
    }

    protected function isSelf(array $actor, array $target)
    {
        return (string) $actor['id'] === (string) $target['id'];
    }

    protected function emailTaken($email, $exceptId = null)
    {
        $sql = "select id from `auth_users` where email = ?";
        $args = [$email];
        if ($exceptId !== null) {
            $sql .= ' and id <> ?';
            $args[] = (string) $exceptId;
        }
        // Un compte supprime conserve sa ligne : son email reste
        // reserve, on ne le reutilise pas pour un autre compte.
        $stmt = $this->db->prepare($sql . ' limit 1');
        $stmt->execute($args);
        return $stmt->fetchColumn() !== false;
    }

    // Province : chaine libre ou vide (« non rattache »).
    protected function province($payload)
    {
        $province = trim((string) ($payload['province'] ?? ''));
        return $province === '' ? null : mb_substr($province, 0, 150);
    }

    // Validation commune a create/update. Retourne null si tout va bien.
    protected function validate($payload, $row, array $actor)
    {
        $isCreate = $row === null;

        if ($isCreate) {
            if (trim((string) ($payload['nom'] ?? '')) === '') {
                return ['ok' => false, 'error' => 'Le nom est requis.'];
            }
            if ($this->auth->normalizeEmail($payload['email'] ?? '') === '') {
                return ['ok' => false, 'error' => 'L’e-mail est requis.'];
            }
        }

        if (array_key_exists('nom', $payload) && trim((string) $payload['nom']) === '') {
            return ['ok' => false, 'error' => 'Le nom est requis.'];
        }

        if (array_key_exists('email', $payload)) {
            $email = $this->auth->normalizeEmail($payload['email']);
            if (!$this->auth->isValidEmail($email)) {
                return ['ok' => false, 'error' => 'Adresse e-mail invalide.'];
            }
        }

        // Role : existe dans l'application et autorise par l'acteur.
        if ($isCreate || array_key_exists('role', $payload)) {
            $role = (string) ($payload['role'] ?? '');
            if (!Roles::exists($role)) {
                return ['ok' => false, 'error' => 'Rôle inconnu.'];
            }
            if (Roles::isMaster($role) && !Roles::can($actor['role'], 'users.manage.master')) {
                return ['ok' => false, 'error' => 'Seul un compte Master peut attribuer le rôle Master.'];
            }
        }

        // Etat : valeurAutorisee.
        if (array_key_exists('etat', $payload)) {
            $etat = (string) $payload['etat'];
            if (!in_array($etat, Roles::states(), true)) {
                return ['ok' => false, 'error' => 'État invalide.'];
            }
            // Un Admin ne gere pas un compte Master, quel que soit le champ modifie.
            if ($row !== null && Roles::isMaster($row['role']) && !Roles::can($actor['role'], 'users.manage.master')) {
                return ['ok' => false, 'error' => 'Seul un compte Master peut modifier un compte Master.'];
            }
            // Personne ne se bloque son propre compte.
            if ($etat !== 'Actif' && $row !== null && $this->isSelf($actor, $row)) {
                return ['ok' => false, 'error' => 'Impossible de bloquer votre propre compte.'];
            }
        }

        if ($isCreate) {
            $etat = (string) ($payload['etat'] ?? 'Actif');
            if (!in_array($etat, Roles::states(), true)) {
                return ['ok' => false, 'error' => 'État invalide.'];
            }
            $check = $this->auth->checkPassword((string) ($payload['mot_de_passe'] ?? ''));
            if (isset($check['error'])) return $check;
        }

        // Un Master ne peut pas se retirer son propre rôle Master.
        if ($row !== null && array_key_exists('role', $payload) && Roles::isMaster($row['role'])) {
            if (!Roles::isMaster((string) $payload['role']) && $this->isSelf($actor, $row)) {
                return ['ok' => false, 'error' => 'Impossible de retirer votre propre rôle Master.'];
            }
            if (!Roles::can($actor['role'], 'users.manage.master')) {
                return ['ok' => false, 'error' => 'Seul un compte Master peut modifier un compte Master.'];
            }
        }

        return null;
    }
}
