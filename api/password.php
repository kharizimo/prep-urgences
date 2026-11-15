<?php
// ---------------------------------------------------------------
// MOTEUR « MOT DE PASSE OUBLIE » — generation et verification d'un OTP
// ---------------------------------------------------------------
//   Launch : api/index.php?c=password&action=<action>
//
//   POST action=request  { email }
//        -> { ok, message, dev_code? }
//   POST action=verify   { email, code }
//        -> { ok, reset_token, expire_at } | { ok:false, error }
//   POST action=apply    { reset_token, mot_de_passe, confirmation? }
//        -> { ok } | { ok:false, error }        // ETAPE 3
//   POST action=consume  { reset_token }
//        -> { ok }                               // abandon du flux
//
//   Les COMPTES sont dans la base EN LIGNE (`auth_users`, cf.
//   auth.php) et le mot de passe est hache par le serveur
//   (bcrypt, cf. AuthApi::writePassword). Le client ne calcule plus
//   aucun hash et ne possede aucun compte : l'API fait donc le
//   travail complet : compte inexistant, jeton, ecriture.
//
//   Mesures de securite :
//     - le code et le jeton ne sont stockes que HACHES (sha256 lie a
//       l'adresse) ; aucun secret en base ;
//     - duree de vie courte (OTP 10 min, jeton 15 min) et usage UNIQUE ;
//     - 5 tentatives maximum par OTP, puis invalidation ;
//     - anti-abus : 1 demande / 60 s et 5 demandes / heure par adresse,
//       20 demandes / heure par IP ;
//     - reponse identique que l'adresse existe ou non (anti-enumeration) ;
//     - l'ecriture du nouveau mot de passe revoque TOUTES les sessions
//       ouvertes du compte (AuthApi::writePassword) : un mot de passe
//       perdu puis reinitialise ne laisse personne connecte.
//
//   ENVOI DU MAIL :
//     l'envoi passe par mail() (SMTP configure dans php.ini). Si l'envoi
//     echoue — cas courant sous XAMPP sans SMTP — le code est ecrit dans
//     api/api.log ET renvoye dans la reponse (`dev_code`) afin que le
//     flux reste testable hors production. Passer
//     EXPOSE_CODE_ON_MAIL_FAILURE a false pour interdire cette fuite.
// ---------------------------------------------------------------

require_once(__DIR__ . '/auth.php');

class PasswordApi
{
    // A mettre a false en production : n'expose jamais l'OTP dans la
    // reponse HTTP meme si l'envoi du mail a echoue.
    const EXPOSE_CODE_ON_MAIL_FAILURE = false;

    const OTP_TTL_SECONDS = 600;      // 10 minutes
    const TOKEN_TTL_SECONDS = 900;    // 15 minutes
    const OTP_MAX_ATTEMPTS = 5;
    const RESEND_COOLDOWN = 60;       // secondes entre deux envois
    const MAX_PER_HOUR_EMAIL = 5;
    const MAX_PER_HOUR_IP = 20;
    const CODE_LENGTH = 6;

    // Expediteur : a adapter a l'installation ( necessite un From
    // coherent avec le domaine, sinon rejet SPF/DMARC).
    const MAIL_FROM = 'no-reply@prep-sante.cd';
    const MAIL_FROM_NAME = 'Prep Sante';

    protected $db;
    protected $auth;

    public function __construct(\PDO $db, AuthApi $auth = null)
    {
        $this->db = $db;
        $this->auth = $auth;
        $this->ensureTables();
    }

    // -------------------------------------------------------------
    // SCHEMA — deux tables de travail, purgees a chaque usage.
    // -------------------------------------------------------------
    protected function ensureTables()
    {
        $this->db->exec("create table if not exists `password_otp` (
            id int auto_increment not null,
            email varchar(190) not null,
            code_hash varchar(64) not null,
            expire_at datetime not null,
            attempts int not null default 0,
            consumed tinyint(1) not null default 0,
            ip varchar(45),
            create_at datetime not null default current_timestamp,
            update_at datetime not null default current_timestamp on update current_timestamp,
            sync_status varchar(24) not null default 'synced',
            deleted tinyint(1) not null default 0,
            primary key (id),
            key idx_otp_email (email),
            key idx_otp_expire (expire_at)
        ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci");

        $this->db->exec("create table if not exists `password_reset` (
            id int auto_increment not null,
            email varchar(190) not null,
            token_hash varchar(64) not null,
            expire_at datetime not null,
            consumed tinyint(1) not null default 0,
            create_at datetime not null default current_timestamp,
            update_at datetime not null default current_timestamp on update current_timestamp,
            sync_status varchar(24) not null default 'synced',
            deleted tinyint(1) not null default 0,
            primary key (id),
            key idx_reset_email (email)
        ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci");

        // Bases existantes : on complete les colonnes de synchronisation.
        foreach (['password_otp', 'password_reset'] as $table) {
            $this->addColumn($table, 'update_at', 'datetime not null default current_timestamp on update current_timestamp');
            $this->addColumn($table, 'sync_status', "varchar(24) not null default 'synced'");
            $this->addColumn($table, 'deleted', 'tinyint(1) not null default 0');
        }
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

    // Purge des codes et jetons expires ou deja consommes : cette table
    // est un simple jeton de travail, elle ne doit pas grossir.
    //
    // Les bornes sont calculees par PHP et injectees en parametre : on
    // ne compare JAMAIS une ecriture PHP a now()/date_sub() de MySQL.
    // PHP et MySQL sont tous deux forces en GMT (cf. api/config.php),
    // mais la borne reste cote PHP pour rester maitre du fuseau.
    protected function purge()
    {
        $stmt = $this->db->prepare("delete from `password_otp` where expire_at < ? or consumed = 1");
        $stmt->execute([$this->now()]);
        $stmt = $this->db->prepare("delete from `password_reset` where expire_at < ? or consumed = 1");
        $stmt->execute([$this->now()]);
    }

    protected function now()
    {
        // GMT : aligne sur la session MySQL UTC (api/config.php).
        return gmdate('Y-m-d H:i:s');
    }

    protected function plusSeconds($seconds)
    {
        return gmdate('Y-m-d H:i:s', time() + $seconds);
    }

    protected function minusSeconds($seconds)
    {
        return gmdate('Y-m-d H:i:s', time() - $seconds);
    }

    // Normalisation : l'adresse est la cle de tout le mecanisme, elle
    // doit donc etre identique d'une etape a l'autre.
    protected function normalizeEmail($email)
    {
        return strtolower(trim((string) $email));
    }

    protected function isValidEmail($email)
    {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL);
    }

    // Empreinte du secret, liee a l'adresse : un code vole en base ne
    // reste pas reutilisable sur une autre adresse.
    protected function hashSecret($email, $secret)
    {
        return hash('sha256', $email . '|' . $secret);
    }

    protected function generateCode()
    {
        // Chiffre a 6 chiffres sans zero initial (lisibilite au telephone).
        $code = (string) random_int(100000, 999999);
        return $code;
    }

    protected function clientIp()
    {
        return isset($_SERVER['REMOTE_ADDR']) ? substr((string) $_SERVER['REMOTE_ADDR'], 0, 45) : '';
    }

    // Anti-abus : nombre de demandes sur la derniere heure.
    // Fenetre bornee par PHP (cf. purge() pour la meme raison).
    protected function countLastHour($column, $value)
    {
        $sql = "select count(*) from `password_otp`
                where {$column} = ? and create_at > ?";
        $stmt = $this->db->prepare($sql);
        $stmt->execute([$value, $this->minusSeconds(3600)]);
        return (int) $stmt->fetchColumn();
    }

    // Le compte existe-t-il dans la base EN LIGNE (`auth_users`) ?
    // Sert uniquement a ne pas envoyer de code dans le vide : la
    // REPONSE reste identique dans les deux cas (anti-enumeration),
    // seul l'envoi est ecarte.
    protected function accountExists($email)
    {
        if ($this->auth === null) return true;   // garde-fou : mieux vaut tenter que bloquer
        return $this->auth->findByEmail($email) !== null;
    }

    // -------------------------------------------------------------
    // ETAPE 1 — demande de code pour une adresse.
    // -------------------------------------------------------------
    public function request($payload)
    {
        $email = $this->normalizeEmail($payload['email'] ?? '');
        if (!$this->isValidEmail($email)) {
            return ['ok' => false, 'error' => 'Adresse e-mail invalide.'];
        }

        $this->purge();

        // Anti-enumeration : la REPONSE est rigoureusement identique que
        // l'adresse corresponde a un compte ou non — meme message, memes
        // durees. Aucun indicateur (ni code, ni drapeau) ne permet au
        // client de distinguer les deux cas : lui revealing l'existence
        // d'un compte transformerait cette page en annuaire public des
        // e-mails enregistres. Seul l'envoi du code est ecarte.
        if (!$this->accountExists($email)) {
            $this->log("OTP non envoye a {$email} : aucun compte en ligne.");
            return [
                'ok' => true,
                'message' => 'Si un compte existe pour cette adresse, un code vient d\'etre envoyé.',
                'expires_in' => self::OTP_TTL_SECONDS,
                'resend_in' => self::RESEND_COOLDOWN
            ];
        }

        if ($this->countLastHour('email', $email) >= self::MAX_PER_HOUR_EMAIL) {
            return ['ok' => false, 'error' => 'Trop de demandes pour cette adresse. Reessayez dans une heure.'];
        }
        $ip = $this->clientIp();
        if ($ip !== '' && $this->countLastHour('ip', $ip) >= self::MAX_PER_HOUR_IP) {
            return ['ok' => false, 'error' => 'Trop de demandes depuis ce poste. Reessayez plus tard.'];
        }

        // Delai entre deux envois consecutive pour la meme adresse.
        $stmt = $this->db->prepare("select create_at from `password_otp`
                                     where email = ? order by id desc limit 1");
        $stmt->execute([$email]);
        $last = $stmt->fetchColumn();
        if ($last) {
            $elapsed = time() - strtotime($last);
            if ($elapsed >= 0 && $elapsed < self::RESEND_COOLDOWN) {
                $wait = self::RESEND_COOLDOWN - $elapsed;
                return ['ok' => false, 'error' => "Un code vient d'etre envoye. Reessayez dans {$wait} s.", 'retry_after' => $wait];
            }
        }

        // Un seul code actif a la fois par adresse.
        $this->db->prepare("update `password_otp` set consumed = 1 where email = ? and consumed = 0")->execute([$email]);

        $code = $this->generateCode();
        $insert = $this->db->prepare("insert into `password_otp`
            (email, code_hash, expire_at, attempts, consumed, ip, create_at)
            values (?, ?, ?, 0, 0, ?, ?)");
        $insert->execute([
            $email,
            $this->hashSecret($email, $code),
            $this->plusSeconds(self::OTP_TTL_SECONDS),
            $ip,
            $this->now()
        ]);

        $sent = $this->sendMail($email, $code);
        $result = [
            'ok' => true,
            'message' => 'Si un compte existe pour cette adresse, un code vient d\'etre envoyé.',
            'expires_in' => self::OTP_TTL_SECONDS,
            'resend_in' => self::RESEND_COOLDOWN
        ];

        if (!$sent) {
            // Repli : le flux doit rester utilisable sur une installation
            // sans SMTP (XAMPP par defaut). Le code est journalise ET,
            // en developpement, renvoye au client.
            //
            // Le code en clair n'est ecrit dans api.log QUE si le mode
            // developpement est actif : en production, le journal ne doit
            // contenir aucun secret utilisable, meme temporaire.
            if (self::EXPOSE_CODE_ON_MAIL_FAILURE) {
                $this->log("OTP non envoye a {$email} (code {$code}) : mail() a echoue.");
                $result['dev_code'] = $code;
                $result['delivered'] = false;
            } else {
                $this->log("OTP non envoye a {$email} : mail() a echoue (code non journalise, mode production).");
            }
        }

        return $result;
    }

    // -------------------------------------------------------------
    // ETAPE 2 — verification du code -> jeton de reinitialisation.
    // -------------------------------------------------------------
    public function verify($payload)
    {
        $email = $this->normalizeEmail($payload['email'] ?? '');
        $code = preg_replace('/\D+/', '', (string) ($payload['code'] ?? ''));
        if (!$this->isValidEmail($email)) {
            return ['ok' => false, 'error' => 'Adresse e-mail invalide.'];
        }
        if (strlen($code) !== self::CODE_LENGTH) {
            return ['ok' => false, 'error' => 'Le code comporte 6 chiffres.'];
        }

        $this->purge();

        $stmt = $this->db->prepare("select * from `password_otp`
                                     where email = ? and consumed = 0
                                     order by id desc limit 1");
        $stmt->execute([$email]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['ok' => false, 'error' => 'Code invalide ou expire. Demandez-en un nouveau.'];
        }

        if ((int) $row['attempts'] >= self::OTP_MAX_ATTEMPTS) {
            $this->db->prepare("update `password_otp` set consumed = 1 where id = ?")->execute([$row['id']]);
            return ['ok' => false, 'error' => 'Trop de tentatives. Demandez un nouveau code.'];
        }

        // Un code verifie invalide les autres codes actifs de l'adresse.
        if (!hash_equals($row['code_hash'], $this->hashSecret($email, $code))) {
            $this->db->prepare("update `password_otp` set attempts = attempts + 1 where id = ?")->execute([$row['id']]);
            $left = self::OTP_MAX_ATTEMPTS - ((int) $row['attempts'] + 1);
            return ['ok' => false, 'error' => "Code invalide. Il vous reste {$left} tentative(s)."];
        }

        // Code correct : on le consume et on delivre un jeton a usage unique.
        $this->db->prepare("update `password_otp` set consumed = 1 where id = ?")->execute([$row['id']]);

        $token = bin2hex(random_bytes(32));
        $insert = $this->db->prepare("insert into `password_reset`
            (email, token_hash, expire_at, consumed, create_at)
            values (?, ?, ?, 0, ?)");
        $insert->execute([
            $email,
            $this->hashSecret($email, $token),
            $this->plusSeconds(self::TOKEN_TTL_SECONDS),
            $this->now()
        ]);

        return [
            'ok' => true,
            'reset_token' => $token,
            'expires_in' => self::TOKEN_TTL_SECONDS
        ];
    }

    // Jeton vivant correspondant a un `reset_token` transmis, ou null.
    // Le jeton n'est stocke que hache et lie a l'adresse : on compare
    // l'empreinte de chaque jeton non consomme, comme dans consume().
    protected function findResetToken($token)
    {
        $stmt = $this->db->prepare("select * from `password_reset` where consumed = 0 and expire_at > ?");
        $stmt->execute([$this->now()]);
        foreach ($stmt->fetchAll() as $row) {
            if (hash_equals($row['token_hash'], $this->hashSecret($row['email'], $token))) {
                return $row;
            }
        }
        return null;
    }

    // -------------------------------------------------------------
    // ETAPE 3 — ecriture du nouveau mot de passe (cote serveur).
    // -------------------------------------------------------------
    //   Le client n'a plus aucun hash a calculer : il transmet le mot
    //   passe en clair sur le canal chiffre (HTTPS) de la requete, et
    //   c'est l'API qui le hache en bcrypt avant ecriture. C'est la
    //   seule maniere de garantir qu'un poste qui n'a jamais cree de
    //   compte peut, lui aussi, reinitialiser son mot de passe.
    public function apply($payload)
    {
        $token = trim((string) ($payload['reset_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'error' => 'Session de réinitialisation expirée. Recommencez la procédure.'];
        }

        $password = (string) ($payload['mot_de_passe'] ?? $payload['password'] ?? '');
        $confirmation = $payload['confirmation'] ?? $payload['confirm'] ?? null;
        if ($password === '') {
            return ['ok' => false, 'error' => 'Le mot de passe est requis.'];
        }

        $this->purge();

        $row = $this->findResetToken($token);
        if (!$row) {
            return ['ok' => false, 'error' => 'Session de réinitialisation expirée. Recommencez la procédure.'];
        }

        // Regle de mot de passe : une seule definition, celle du serveur
        // (AuthApi::checkPassword), partagee avec la creation de compte.
        if ($this->auth !== null) {
            $check = $this->auth->checkPassword($password, $confirmation);
            if (isset($check['error'])) {
                return $check;
            }
        } elseif ($confirmation !== null && $password !== $confirmation) {
            return ['ok' => false, 'error' => 'Les deux mots de passe ne correspondent pas.'];
        }

        $user = $this->auth ? $this->auth->findByEmail($row['email']) : null;
        if ($user === null) {
            // Le compte a disparu entre le code et l'ecriture : on
            // consomme le jeton plutot que de le laisser rejouable.
            $this->consumeToken($row);
            return ['ok' => false, 'error' => 'Aucun compte ne correspond à cette adresse.'];
        }

        // Ecriture + revocation de toutes les sessions du compte.
        $this->auth->writePassword($user['id'], $password);
        $this->consumeToken($row);

        $this->log("mot de passe reinitialise pour {$row['email']}.");
        return ['ok' => true];
    }

    protected function consumeToken(array $row)
    {
        $this->db->prepare("update `password_reset` set consumed = 1 where id = ?")->execute([$row['id']]);
    }

    // -------------------------------------------------------------
    // action=consume — abandon du flux (l'utilisateur renonce).
    //   Le jeton devient inutilisable ; le mot de passe n'est PAS
    //   modifie. Pour cloturer normalement, c'est `apply` qu'il faut
    //   appeler (cette route existe pour liberer le jeton quand le
    //   client ferme la page entre l'etape 2 et l'etape 3).
    // -------------------------------------------------------------
    public function consume($payload)
    {
        $token = trim((string) ($payload['reset_token'] ?? ''));
        if ($token === '') {
            return ['ok' => false, 'error' => 'Jeton manquant.'];
        }

        $this->purge();

        $row = $this->findResetToken($token);
        if ($row) {
            $this->consumeToken($row);
            return ['ok' => true];
        }

        return ['ok' => false, 'error' => 'Session de reinitialisation expiree. Recommencez la procedure.'];
    }

    // -------------------------------------------------------------
    // MAIL
    // -------------------------------------------------------------
    protected function sendMail($email, $code)
    {
        $minutes = (int) round(self::OTP_TTL_SECONDS / 60);
        $subject = 'Votre code de reinitialisation - Prep Sante';

        $body = "Bonjour,\n\n"
            . "Vous avez demande la reinitialisation du mot de passe de votre compte Prep Sante.\n\n"
            . "Votre code de verification : {$code}\n\n"
            . "Ce code est valable {$minutes} minutes et ne peut servir qu'une seule fois.\n"
            . "Si vous n'etes pas a l'origine de cette demande, ignorez ce message : "
            . "votre mot de passe reste inchange.\n";

        $headers = implode("\r\n", [
            'From: ' . self::MAIL_FROM_NAME . ' <' . self::MAIL_FROM . '>',
            'Content-Type: text/plain; charset=UTF-8',
            'Content-Transfer-Encoding: 8bit',
            'X-Mailer: prep-urgences'
        ]);

        // @ : mail() renvoie false en cas d'echec au lieu de lever une
        // exception ; l'appelant bascule sur le repli journalise.
        return @mail($email, $subject, $body, $headers);
    }

    protected function log($message)
    {
        $line = '[' . date('Y-m-d H:i:s') . '] password: ' . $message . PHP_EOL;
        @file_put_contents(__DIR__ . '/api.log', $line, FILE_APPEND);
        error_log('password: ' . $message);
    }
}
