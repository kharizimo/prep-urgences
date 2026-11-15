<?php
// ---------------------------------------------------------------
// AUTHENTIFICATION SERVEUR — comptes, sessions, permissions
// ---------------------------------------------------------------
//   Launch : api/index.php?c=auth&action=<action>
//
//   POST action=login    { email, mot_de_passe }
//        -> { ok, token, token_type, expires_in, user:{…} }
//   GET  action=me       (Authorization: Bearer <token>)
//        -> { ok, user:{…} }
//   POST action=logout   (Authorization: Bearer <token>)
//        -> { ok }
//   POST action=password { ancien, nouveau, confirmation }
//        -> { ok }
//
//   TOUTE réponse suit la convention de l'API : { ok:true, … }
//   ou { ok:false, error:"…" } (+ `code` pour les refus d'accès).
//
//   Les COMPTES sont ici la seule source de verite : ils vivent dans
//   la base EN LIGNE (`auth_users`), plus dans une table locale du
//   navigateur. Un poste qui n'a jamais cree de compte peut donc se
//   connecter, et un compte bloque sur le serveur l'est pour tout le
//   monde, immediatement.
//
//   —— Choix de la table `auth_users` ——
//   On n'emploie PAS la table `users` du schema historique
//   (doc/sql/db.sql) : son `role` est un ENUM ('Administrateur',
//   'Superviseur', 'Evaluateur', 'Lecteur') incompatible avec les
//   roles de l'application (Master/Admin/Editeur/Observateur), ses
//   dates s'appellent created_at/updated_at, sa suppression est
//   `is_deleted` et ses `pwd` sont en clair ('admin', 'demo' dans
//   doc/sql/fixtures.sql). Migrer ce tableau detruirait des lignes
//   pour une collision de noms. `auth_users` est donc une table
//   dediee, creee a la volee : aucune donnee existante n'est touchee.
//
//   —— Mots de passe ——
//   bcrypt via password_hash()/password_verify(). Le client n'a plus
//   aucun secret a calculer ni a conserver : le hash ne transite
//   JAMAIS, il ne vit que dans la colonne `pwd` de la base en ligne.
//
//   —— Sessions ——
//   Jeton Bearer : 32 octets aleatoires, renvoye UNE fois au login puis
//   conserve par le client. Seule son empreinte SHA-256 est stockee
//   (auth_session.token_hash) : un vol de la table ne permet donc pas
//   de rejouer une session. Expiration (8 h) et révocation au logout
//   ou au changement de mot de passe.
//
//   —— Anti force brute ——
//   Les échecs sont journalisés (auth_attempt) et comptés par adresse
//   ET par IP. Message d'erreur identique que le compte existe ou non
//   (anti-enumeration). Le hachage d'un mot de passe est exécuté même
//   quand le compte est inconnu (hash factice) : sinon le temps de
//   réponse révélerait quels e-mails ont un compte.
// ---------------------------------------------------------------

require_once(__DIR__ . '/roles.php');

class AuthApi
{
    // Duree de vie d'une session (secondes).
    const SESSION_TTL = 28800;            // 8 heures

    // Anti force brute.
    const MAX_ATTEMPTS_EMAIL = 8;         // par adresse / 15 min
    const MAX_ATTEMPTS_IP = 50;           // par IP / heure
    const THROTTLE_WINDOW = 900;          // 15 min
    const IP_WINDOW = 3600;               // 1 heure

    // Politique de mot de passe (miroir de MIN_PASSWORD_LENGTH client).
    const MIN_PASSWORD_LENGTH = 8;
    // bcrypt ne hache que les 72 premiers octets : on refuse au-dela
    // plutot que de laisser croire a une securite que l'on n'a pas.
    const MAX_PASSWORD_LENGTH = 72;

    // Comptes crees au premier demarrage sur une base vide.
    // A false des que la base est peuplee par un Master.
    const SEED_ON_EMPTY = true;
    const SEED_PASSWORD = 'Prep@2026';

    protected $db;

    public function __construct(\PDO $db)
    {
        $this->db = $db;
        $this->ensureSchema();
        $this->ensureSeed();
    }

    // -------------------------------------------------------------
    // SCHEMA
    // -------------------------------------------------------------
    protected function ensureSchema()
    {
        $this->db->exec("create table if not exists `auth_users` (
            id varchar(64) not null,
            nom varchar(150) not null,
            email varchar(190) not null,
            pwd varchar(255) not null,
            province varchar(150) null,
            role varchar(24) not null default 'Observateur',
            etat varchar(16) not null default 'Actif',
            deleted tinyint(1) not null default 0,
            sync_status varchar(24) not null default 'synced',
            create_at varchar(32) not null,
            update_at varchar(32) not null,
            primary key (id),
            unique key uq_auth_users_email (email),
            key idx_auth_users_role (role)
        ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci");

        // `email varchar(190)` : 190*4 = 760 octets, sous le plafond de
        // 767 impose a une clef utf8mb4 par les vieux MySQL/MariaDB.
        // Au-dela, la creation de la table echouerait en production.

        $this->db->exec("create table if not exists `auth_session` (
            id int auto_increment not null,
            user_id varchar(64) not null,
            token_hash char(64) not null,
            expire_at datetime not null,
            revoked tinyint(1) not null default 0,
            ip varchar(45) null,
            user_agent varchar(255) null,
            create_at datetime not null default current_timestamp,
            update_at datetime not null default current_timestamp on update current_timestamp,
            sync_status varchar(24) not null default 'synced',
            deleted tinyint(1) not null default 0,
            primary key (id),
            unique key uq_auth_session_token (token_hash),
            key idx_auth_session_user (user_id),
            key idx_auth_session_expire (expire_at)
        ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci");

        $this->db->exec("create table if not exists `auth_attempt` (
            id int auto_increment not null,
            email varchar(190) not null,
            ip varchar(45) null,
            success tinyint(1) not null default 0,
            create_at datetime not null default current_timestamp,
            update_at datetime not null default current_timestamp on update current_timestamp,
            sync_status varchar(24) not null default 'synced',
            deleted tinyint(1) not null default 0,
            primary key (id),
            key idx_auth_attempt_email (email),
            key idx_auth_attempt_ip (ip),
            key idx_auth_attempt_create (create_at)
        ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci");

        // Bases deja creees : `create table if not exists` ne rajoute pas
        // les colonnes. On complete donc les tables existantes pour que
        // TOUTES portent les champs de synchronisation.
        $this->addColumn('auth_users', 'sync_status', "varchar(24) not null default 'synced'");
        $this->addColumn('auth_session', 'update_at', 'datetime not null default current_timestamp on update current_timestamp');
        $this->addColumn('auth_session', 'sync_status', "varchar(24) not null default 'synced'");
        $this->addColumn('auth_session', 'deleted', 'tinyint(1) not null default 0');
        $this->addColumn('auth_attempt', 'update_at', 'datetime not null default current_timestamp on update current_timestamp');
        $this->addColumn('auth_attempt', 'sync_status', "varchar(24) not null default 'synced'");
        $this->addColumn('auth_attempt', 'deleted', 'tinyint(1) not null default 0');
    }

    // Ajoute une colonne si elle manque, sans echouer sur une base a jour.
    protected function addColumn($table, $column, $definition)
    {
        $stmt = $this->db->prepare("select count(*) from information_schema.columns
            where table_schema = database() and table_name = ? and column_name = ?");
        $stmt->execute([$table, $column]);
        if ((int) $stmt->fetchColumn() === 0) {
            $this->db->exec("alter table `{$table}` add column `{$column}` {$definition}");
        }
    }

    // -------------------------------------------------------------
    // COMPTES PAR DEFAUT — uniquement sur une base vide.
    // -------------------------------------------------------------
    protected function ensureSeed()
    {
        if (!self::SEED_ON_EMPTY) return;
        $count = (int) $this->db->query("select count(*) from `auth_users`")->fetchColumn();
        if ($count > 0) return;

        $defaults = [
            ['nom' => 'Admin General', 'email' => 'master@prep-sante.cd', 'province' => 'Niveau Central', 'role' => 'Master'],
            ['nom' => 'Marie Kabeya', 'email' => 'admin@prep-sante.cd', 'province' => 'Nord-Kivu', 'role' => 'Admin'],
            ['nom' => 'Jean Mukendi', 'email' => 'editeur@prep-sante.cd', 'province' => 'Kongo Central', 'role' => 'Editeur'],
            ['nom' => 'Aline Mbuyi', 'email' => 'observateur@prep-sante.cd', 'province' => 'Haut-Katanga', 'role' => 'Observateur']
        ];

        $insert = $this->db->prepare("insert into `auth_users`
            (id, nom, email, pwd, province, role, etat, create_at, update_at)
            values (?, ?, ?, ?, ?, ?, 'Actif', ?, ?)");

        foreach ($defaults as $u) {
            $now = $this->nowStamp();
            $insert->execute([
                $this->newId(),
                $u['nom'],
                $u['email'],
                password_hash(self::SEED_PASSWORD, PASSWORD_DEFAULT),
                $u['province'],
                $u['role'],
                $now,
                $now
            ]);
        }

        $this->log("base vide : " . count($defaults) . " comptes par defaut crees.");
    }

    // -------------------------------------------------------------
    // OUTILS
    // -------------------------------------------------------------
    protected function now()
    {
        // GMT : coherent avec `nowStamp()` et avec la session MySQL UTC.
        return gmdate('Y-m-d H:i:s');
    }

    protected function nowStamp()
    {
        // Horodatage des lignes `auth_users` : meme format que le
        // reste de l'API (create_at/update_at, cf. engine.php) et
        // meme convention que le client (ISO 8601 UTC, suffixe Z).
        return gmdate('Y-m-d\TH:i:s\Z');
    }

    protected function plusSeconds($seconds)
    {
        return gmdate('Y-m-d H:i:s', time() + $seconds);
    }

    protected function minusSeconds($seconds)
    {
        return gmdate('Y-m-d H:i:s', time() - $seconds);
    }

    // L'adresse est la cle de tout le dispositif : elle doit etre
    // rigoureusement identique d'une requete a l'autre.
    public function normalizeEmail($email)
    {
        return strtolower(trim((string) $email));
    }

    public function isValidEmail($email)
    {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    protected function newId()
    {
        // 32 caracteres hex (16 octets) : meme gabarit que le VARCHAR(64)
        // des autres tables miroir. Un UUID envoye par le client est
        // accepte tel quel (voir UsersApi::create) pour que le cache
        // local et la ligne serveur portent le meme identifiant.
        return bin2hex(random_bytes(16));
    }

    public function clientIp()
    {
        return isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : '';
    }

    public function clientUserAgent()
    {
        return isset($_SERVER['HTTP_USER_AGENT']) ? substr((string) $_SERVER['HTTP_USER_AGENT'], 0, 255) : '';
    }

    // Hash factice : sert a egaliser le temps de reponse quand
    // l'adresse n'a aucun compte (cf. commentaire d'en-tete).
    protected function dummyHash()
    {
        return '$2y$10$usesomesillystringfore7hnbRJHxXVLeakoG8K30oukPsA.ztMG';
    }

    // Projection publique d'un compte : JAMAIS `pwd`.
    public function publicUser(array $row)
    {
        return [
            'id' => (string)($row['id'] ?? ''),
            'nom' => (string)($row['nom'] ?? ''),
            'email' => (string)($row['email'] ?? ''),
            'province' => $row['province'] === null ? '' : (string)$row['province'],
            'role' => (string)($row['role'] ?? 'Observateur'),
            'etat' => (string)($row['etat'] ?? 'Actif'),
            'create_at' => $row['create_at'] ?? null,
            'update_at' => $row['update_at'] ?? null
        ];
    }

    // Ligne complete (usage interne uniquement).
    // Un compte supprime (deleted=1) reste adressable par identifiant
    // — c'est ce qui permet de dire « ce compte a ete supprime » —
    // mais n'est plus un compte actif.
    public function findByEmail($email)
    {
        $stmt = $this->db->prepare("select * from `auth_users` where email = ? and deleted = 0 limit 1");
        $stmt->execute([$this->normalizeEmail($email)]);
        return $stmt->fetch() ?: null;
    }

    public function findById($id, $includeDeleted = false)
    {
        $sql = "select * from `auth_users` where id = ?";
        if (!$includeDeleted) $sql .= ' and deleted = 0';
        $stmt = $this->db->prepare($sql . ' limit 1');
        $stmt->execute([(string) $id]);
        return $stmt->fetch() ?: null;
    }

    protected function countAttempts($column, $value, $since)
    {
        if ($value === null || $value === '') return 0;
        $sql = "select count(*) from `auth_attempt` where {$column} = ? and success = 0 and create_at > ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$value, $since]);
        return (int) $stmt->fetchColumn();
    }

    protected function recordAttempt($email, $success)
    {
        $stmt = $this->db->prepare("insert into `auth_attempt` (email, ip, success, create_at) values (?, ?, ?, ?)");
        $stmt->execute([$email, $this->clientIp(), $success ? 1 : 0, $this->now()]);
    }

    // Purge des journaux : une table de travail ne doit pas grossir.
    protected function purge()
    {
        $stmt = $this->db->prepare("delete from `auth_attempt` where create_at < ?");
        $stmt->execute([$this->minusSeconds(86400)]);
        $stmt = $this->db->prepare("delete from `auth_session` where expire_at < ? or revoked = 1");
        $stmt->execute([$this->now()]);
    }

    // -------------------------------------------------------------
    // SESSIONS
    // -------------------------------------------------------------
    // Jeton brut lu dans l'en-tete `Authorization: Bearer <token>`.
    public function bearerToken()
    {
        $header = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $header = (string) $_SERVER['HTTP_AUTHORIZATION'];
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            // Apache/CGI masquent parfois l'en-tete : on le relit.
            $header = (string) $_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        } elseif (function_exists('apache_request_headers')) {
            $headers = apache_request_headers();
            if (is_array($headers)) {
                foreach ($headers as $name => $value) {
                    if (strcasecmp((string) $name, 'Authorization') === 0) {
                        $header = (string) $value;
                        break;
                    }
                }
            }
        }

        if ($header === '') return '';
        if (stripos($header, 'Bearer ') === 0) return trim(substr($header, 7));
        return '';
    }

    // Le jeton n'est jamais stocke en clair : seule son empreinte l'est.
    protected function hashToken($token)
    {
        return hash('sha256', (string) $token);
    }

    protected function createSession($userId)
    {
        $token = bin2hex(random_bytes(32));
        $stmt = $this->db->prepare("insert into `auth_session`
            (user_id, token_hash, expire_at, revoked, ip, user_agent, create_at)
            values (?, ?, ?, 0, ?, ?, ?)");
        $stmt->execute([
            $userId,
            $this->hashToken($token),
            $this->plusSeconds(self::SESSION_TTL),
            $this->clientIp(),
            $this->clientUserAgent(),
            $this->now()
        ]);
        return $token;
    }

    // Compte associe au jeton present, ou null.
    // Une session revoquee, expiree ou dont le compte a disparu
    // (supprime entre-temps) est rejetee.
    public function currentUser()
    {
        $token = $this->bearerToken();
        if ($token === '') return null;

        $stmt = $this->db->prepare("select * from `auth_session` where token_hash = ? and revoked = 0 and expire_at > ? limit 1");
        $stmt->execute([$this->hashToken($token), $this->now()]);
        $session = $stmt->fetch();
        if (!$session) return null;

        $user = $this->findById($session['user_id']);
        if (!$user) return null;

        return $user;
    }

    // Garde de route : { ok, user } | { ok:false, error, code }.
    // $permission = null : authentification seule.
    public function require($permission = null)
    {
        $user = $this->currentUser();
        if (!$user) {
            http_response_code(401);
            return ['ok' => false, 'error' => 'Session absente ou expirée. Reconnectez-vous.', 'code' => 'unauthenticated'];
        }
        if (($user['etat'] ?? '') !== 'Actif') {
            $this->revokeAllFor($user['id']);
            http_response_code(403);
            return ['ok' => false, 'error' => 'Compte bloqué. Contactez un administrateur.', 'code' => 'blocked'];
        }
        if ($permission !== null && !Roles::can($user['role'], $permission)) {
            http_response_code(403);
            return ['ok' => false, 'error' => 'Droits insuffisants pour cette opération.', 'code' => 'forbidden'];
        }
        return ['ok' => true, 'user' => $user];
    }

    public function revokeAllFor($userId)
    {
        $stmt = $this->db->prepare("update `auth_session` set revoked = 1 where user_id = ?");
        $stmt->execute([(string) $userId]);
    }

    // Revoque la session du jeton courant et laisse les autres ouvertes.
    protected function revokeCurrent()
    {
        $token = $this->bearerToken();
        if ($token === '') return;
        $stmt = $this->db->prepare("update `auth_session` set revoked = 1 where token_hash = ?");
        $stmt->execute([$this->hashToken($token)]);
    }

    // -------------------------------------------------------------
    // action=login
    // -------------------------------------------------------------
    public function login($payload)
    {
        $this->purge();

        $email = $this->normalizeEmail($payload['email'] ?? '');
        $password = (string) ($payload['mot_de_passe'] ?? $payload['password'] ?? '');

        if (!$this->isValidEmail($email)) {
            http_response_code(422);
            return ['ok' => false, 'error' => 'Adresse e-mail invalide.'];
        }
        if ($password === '') {
            http_response_code(422);
            return ['ok' => false, 'error' => 'Mot de passe requis.'];
        }

        $ip = $this->clientIp();
        if ($this->countAttempts('email', $email, $this->minusSeconds(self::THROTTLE_WINDOW)) >= self::MAX_ATTEMPTS_EMAIL) {
            http_response_code(429);
            return ['ok' => false, 'error' => 'Trop de tentatives. Reessayez dans quelques minutes.'];
        }
        if ($ip !== '' && $this->countAttempts('ip', $ip, $this->minusSeconds(self::IP_WINDOW)) >= self::MAX_ATTEMPTS_IP) {
            http_response_code(429);
            return ['ok' => false, 'error' => 'Trop de tentatives depuis ce poste. Reessayez plus tard.'];
        }

        $row = $this->findByEmail($email);

        // Compte inexistant : on execute malgre tout un hachage pour que
        // le temps de reponse ne distingue pas « compte inconnu » de
        // « mauvais mot de passe ».
        $hash = $row ? (string) $row['pwd'] : $this->dummyHash();
        $valid = password_verify($password, $hash);

        if (!$row || !$valid) {
            $this->recordAttempt($email, false);
            http_response_code(401);
            return ['ok' => false, 'error' => 'Identifiants incorrects.'];
        }

        // Le mot de passe est correct : on peut donc se permettre de
        // nommer la cause reelle du refus (et invalider les sessions
        // d'un compte bloque) sans servir d'oracle d'enumeration.
        if (($row['etat'] ?? '') !== 'Actif') {
            $this->recordAttempt($email, false);
            http_response_code(403);
            return ['ok' => false, 'error' => 'Compte bloqué. Contactez un administrateur.'];
        }

        // Rehachage opportuniste : si le cout par defaut de PHP a
        // change depuis la creation du compte, le secret est reecrit
        // au passage, sans action de l'utilisateur.
        if (password_needs_rehash((string) $row['pwd'], PASSWORD_DEFAULT)) {
            $upd = $this->db->prepare("update `auth_users` set pwd = ?, update_at = ? where id = ?");
            $upd->execute([password_hash($password, PASSWORD_DEFAULT), $this->nowStamp(), $row['id']]);
        }

        $this->recordAttempt($email, true);
        $token = $this->createSession($row['id']);

        return [
            'ok' => true,
            'token' => $token,
            'token_type' => 'Bearer',
            'expires_in' => self::SESSION_TTL,
            'user' => $this->publicUser($row)
        ];
    }

    // -------------------------------------------------------------
    // action=me — profil du porteur du jeton.
    // -------------------------------------------------------------
    public function me()
    {
        $guard = $this->require();
        if (!$guard['ok']) return $guard;

        return [
            'ok' => true,
            'user' => $this->publicUser($guard['user']),
            'permissions' => $this->permissionsOf($guard['user']['role'])
        ];
    }

    // Liste des permissions du role : le client s'en sert pour
    // aligner ses menus sur la decision du serveur, sans jamais
    // remplacer le controle serveur.
    public function permissionsOf($role)
    {
        $granted = [];
        foreach (array_keys(Roles::permissions()) as $permission) {
            if (Roles::can($role, $permission)) $granted[] = $permission;
        }
        return $granted;
    }

    // -------------------------------------------------------------
    // action=logout
    // -------------------------------------------------------------
    public function logout()
    {
        // Un logout sans jeton n'est pas une erreur : le client
        // appelle logout en fin de session quoi qu'il arrive, et un
        // jeton deja expire doit pouvoir etre efface sans bruit.
        $this->revokeCurrent();
        return ['ok' => true];
    }

    // -------------------------------------------------------------
    // action=password — changement par l'utilisateur connecté.
    // -------------------------------------------------------------
    public function changePassword($payload)
    {
        $guard = $this->require();
        if (!$guard['ok']) return $guard;

        $user = $guard['user'];
        $ancien = (string) ($payload['ancien'] ?? $payload['current'] ?? '');
        $nouveau = (string) ($payload['nouveau'] ?? $payload['password'] ?? '');
        $confirmation = (string) ($payload['confirmation'] ?? $payload['confirm'] ?? '');

        if ($ancien === '' || $nouveau === '') {
            http_response_code(422);
            return ['ok' => false, 'error' => 'Mot de passe actuel et nouveau mot de passe requis.'];
        }
        if (!password_verify($ancien, (string) $user['pwd'])) {
            $this->recordAttempt($this->normalizeEmail($user['email']), false);
            http_response_code(401);
            return ['ok' => false, 'error' => 'Mot de passe actuel incorrect.'];
        }
        $check = $this->checkPassword($nouveau, $confirmation);
        if (isset($check['error'])) {
            http_response_code(422);
            return $check;
        }

        $this->writePassword($user['id'], $nouveau, true);

        return ['ok' => true, 'message' => 'Mot de passe modifié.'];
    }

    // -------------------------------------------------------------
    // VALIDATION / ECRITURE DU MOT DE PASSE ( reutilisees par
    // UsersApi et PasswordApi : une seule definition de la regle ).
    // -------------------------------------------------------------
    public function checkPassword($password, $confirmation = null)
    {
        $length = strlen((string) $password);
        if ($length < self::MIN_PASSWORD_LENGTH) {
            return ['ok' => false, 'error' => 'Le mot de passe doit contenir au moins ' . self::MIN_PASSWORD_LENGTH . ' caractères.'];
        }
        if ($length > self::MAX_PASSWORD_LENGTH) {
            return ['ok' => false, 'error' => 'Le mot de passe ne peut pas dépasser ' . self::MAX_PASSWORD_LENGTH . ' caractères.'];
        }
        if ($confirmation !== null && $password !== $confirmation) {
            return ['ok' => false, 'error' => 'Les deux mots de passe ne correspondent pas.'];
        }
        return ['ok' => true];
    }

    // Ecrit le hash et revoque les sessions.
    //
    // Changer de mot de passe doit deconnecter les postes qui auraient
    // conserve l'ancien : on revoque donc TOUTES les sessions du
    // compte. Exception `$keepCurrentSession`, reservee au changement
    // par l'interesse lui-meme (action=auth/password) : il vient de
    // prouver son mot de passe actuel, se déconnecter dans la foulée
    // serait une pénalité sans gain de securite.
    public function writePassword($userId, $password, $keepCurrentSession = false)
    {
        $stmt = $this->db->prepare("update `auth_users` set pwd = ?, update_at = ? where id = ?");
        $stmt->execute([password_hash((string) $password, PASSWORD_DEFAULT), $this->nowStamp(), (string) $userId]);

        if ($keepCurrentSession) {
            $token = $this->bearerToken();
            if ($token !== '') {
                $keep = $this->db->prepare("update `auth_session` set revoked = 1
                    where user_id = ? and token_hash <> ?");
                $keep->execute([(string) $userId, $this->hashToken($token)]);
                return;
            }
        }

        $this->revokeAllFor($userId);
    }

    // Generateur d'identifiant, expose pour UsersApi.
    public function generateId()
    {
        return $this->newId();
    }

    public function timestamp()
    {
        return $this->nowStamp();
    }

    protected function log($message)
    {
        $line = '[' . date('Y-m-d H:i:s') . '] auth: ' . $message . PHP_EOL;
        @file_put_contents(__DIR__ . '/api.log', $line, FILE_APPEND);
    }
}
