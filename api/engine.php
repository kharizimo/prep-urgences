<?php
// ---------------------------------------------------------------
// ENGINE — CONTRAT SERVEUR (miroir du modèle IndexedDB du client)
// ---------------------------------------------------------------
//   Launch : api/index.php?c=<c>&action=<action>
//            (config.ini : launcher=offline => base `prep_urgences`)
//
//   Endpoint synchronisation :
//     POST api/index.php?c=sync&action=push
//     Content-Type: application/json
//     Body : { <table>: [ <enregistrements...>, ... ], ... }
//            (provinces, zones_sante, aires_sante, ess, menaces,
//             piliers, exigences, questions, evaluations,
//             evaluation_piliers, evaluation_exigences,
//             evaluation_questions)
//
//   Règles appliquées (miroir de src/db.js) :
//     - Chaque enregistrement porte id + create_at, update_at,
//       sync_status + deleted.
//     - Les tables sont créées automatiquement si absentes
//       (CREATE TABLE IF NOT EXISTS — Colonnes = champs du payload).
//     - Les colonnes manquantes d'une table déjà créée (évolution du
//       schéma) sont ajoutées à la volée (ensureColumns).
//     - Upsert générique : INSERT ... ON DUPLICATE KEY UPDATE.
//       Un id déjà présent est mis à jour, sinon inséré.
//     - sync_status est TOUJOURS forcé à 'synced' côté serveur
//       (l'état 'pending_*' est une notion purement locale).
//     - deleted (soft-delete) est normalisé en 0/1.
//     - Réponse 200 : { "ok": true, "confirmed": { <table>: [ids...], ... } }
//       Les ids confirmés sont marqués 'synced' côté client.
//       Un enregistrement en erreur n'est PAS renvoyé => il restera
//       en attente localement (retry au prochain push).
//   Référence : doc/sql/db.sql reste le schéma historique MySQL ;
//   ce moteur garantit la compatibilité descendante en créant les
//   tables-miroir manquantes.
// ---------------------------------------------------------------

class SyncApi
{
    protected $db;

    public function __construct(\PDO $db)
    {
        $this->db = $db;
    }

    // Schémas miroirs : structure identique aux tables IndexedDB du client.
    public function schemas()
    {
        return [
            'provinces' => [
                'create' => "create table if not exists `provinces` (
                    id varchar(64) not null,
                    lib text,
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'lib', 'create_at', 'update_at', 'sync_status', 'deleted']
            ],
            'zones_sante' => [
                'create' => "create table if not exists `zones_sante` (
                    id varchar(64) not null,
                    lib text,
                    province_id varchar(64),
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id),
                    key idx_zs_province (province_id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'lib', 'province_id', 'create_at', 'update_at', 'sync_status', 'deleted']
            ],
            'aires_sante' => [
                'create' => "create table if not exists `aires_sante` (
                    id varchar(64) not null,
                    lib text,
                    province_id varchar(64),
                    zone_sante_id varchar(64),
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id),
                    key idx_as_province (province_id),
                    key idx_as_zone (zone_sante_id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'lib', 'province_id', 'zone_sante_id', 'create_at', 'update_at', 'sync_status', 'deleted']
            ],
            'menaces' => [
                'create' => "create table if not exists `menaces` (
                    id varchar(64) not null,
                    lib text,
                    groupe varchar(100),
                    axe varchar(32),
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'lib', 'groupe', 'axe', 'create_at', 'update_at', 'sync_status', 'deleted']
            ],
            'piliers' => [
                'create' => "create table if not exists `piliers` (
                    id varchar(64) not null,
                    menace_id varchar(64),
                    code varchar(16),
                    lib text,
                    niveau varchar(100) not null default '',
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'menace_id', 'code', 'lib', 'niveau', 'create_at', 'update_at', 'sync_status', 'deleted']
            ],
            'exigences' => [
                'create' => "create table if not exists `exigences` (
                    id varchar(64) not null,
                    pilier_id varchar(64),
                    code varchar(16),
                    lib text,
                    description text,
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'pilier_id', 'code', 'lib', 'description', 'create_at', 'update_at', 'sync_status', 'deleted']
            ],
            'questions' => [
                'create' => "create table if not exists `questions` (
                    id varchar(64) not null,
                    lib text,
                    exigence_id varchar(64),
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id),
                    key idx_questions_exigence (exigence_id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'lib', 'exigence_id', 'create_at', 'update_at', 'sync_status', 'deleted']
            ],
            'evaluations' => [
                'create' => "create table if not exists `evaluations` (
                    id varchar(64) not null,
                    axe varchar(32),
                    menace_id varchar(64),
                    menace_lib text,
                    niveau varchar(32),
                    province varchar(100),
                    entite varchar(150),
                    periode varchar(16),
                    participants text,
                    commentaires text,
                    score double not null default 0,
                    etat varchar(16),
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'axe', 'menace_id', 'menace_lib', 'niveau', 'province', 'entite', 'periode', 'participants', 'commentaires', 'score', 'etat', 'create_at', 'update_at', 'sync_status', 'deleted'],
                'numeric' => ['score' => 'double']
            ],
            'evaluation_piliers' => [
                'create' => "create table if not exists `evaluation_piliers` (
                    id varchar(64) not null,
                    evaluation_id varchar(64),
                    pilier_id varchar(64),
                    code varchar(16),
                    lib text,
                    niveau varchar(100) not null default '',
                    score double not null default 0,
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'evaluation_id', 'pilier_id', 'code', 'lib', 'niveau', 'score', 'create_at', 'update_at', 'sync_status', 'deleted'],
                'numeric' => ['score' => 'double']
            ],
            'evaluation_exigences' => [
                'create' => "create table if not exists `evaluation_exigences` (
                    id varchar(64) not null,
                    evaluation_pilier_id varchar(64),
                    exigence_id varchar(64),
                    code varchar(16),
                    lib text,
                    statut varchar(8),
                    cote int null,
                    argument text,
                    preuve text,
                    commentaires text,
                    lacunes text,
                    actions text,
                    responsables text,
                    delai varchar(16),
                    ressources text,
                    partenaires text,
                    observation text,
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id),
                    key idx_ee_pilier (evaluation_pilier_id),
                    key idx_ee_exigence (exigence_id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'evaluation_pilier_id', 'exigence_id', 'code', 'lib', 'statut', 'cote', 'argument', 'preuve', 'commentaires', 'lacunes', 'actions', 'responsables', 'delai', 'ressources', 'partenaires', 'observation', 'create_at', 'update_at', 'sync_status', 'deleted'],
                'numeric' => ['cote' => 'int']
            ],
            'evaluation_questions' => [
                'create' => "create table if not exists `evaluation_questions` (
                    id varchar(64) not null,
                    lib text,
                    exigence_id varchar(64),
                    statut tinyint(1) not null default 0,
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id),
                    key idx_eq_exigence (exigence_id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'lib', 'exigence_id', 'statut', 'create_at', 'update_at', 'sync_status', 'deleted'],
                'bool' => ['statut']
            ],
            // La hiérarchie sanitaire vit dans des tables dédiées (provinces,
            // zones_sante, aires_sante) ; "ess" ne porte plus qu'un libellé
            // et ses références *_id (l'ancien format texte est conservé en
            // lecture pour la compatibilité des lignes historiques).
            'ess' => [
                'create' => "create table if not exists `ess` (
                    id varchar(64) not null,
                    lib text,
                    nature varchar(100),
                    province_id varchar(64),
                    zone_sante_id varchar(64),
                    aire_sante_id varchar(64),
                    province varchar(100),
                    zone_sante varchar(150),
                    aire_sante varchar(150),
                    ess text,
                    create_at varchar(32),
                    update_at varchar(32),
                    sync_status varchar(24) not null default 'synced',
                    deleted tinyint(1) not null default 0,
                    primary key (id),
                    key idx_ess_province (province_id),
                    key idx_ess_zone (zone_sante_id),
                    key idx_ess_aire (aire_sante_id)
                ) engine=InnoDB default charset=utf8mb4 collate=utf8mb4_unicode_ci",
                'cols' => ['id', 'lib', 'nature', 'province_id', 'zone_sante_id', 'aire_sante_id', 'province', 'zone_sante', 'aire_sante', 'ess', 'create_at', 'update_at', 'sync_status', 'deleted']
            ]
        ];
    }

    // Ping de disponibilité + présence des tables.
    public function status()
    {
        $tables = [];
        foreach ($this->schemas() as $name => $def) {
            $stmt = $this->db->query("show tables like " . $this->db->quote($name));
            $tables[$name] = $stmt !== false && $stmt->fetch() !== false;
        }
        return ['ok' => true, 'tables' => $tables];
    }

    // Point d'entrée du push : { <table>: [ <enregistrements>, … ] } -> { ok, confirmed }
    //   $user : acteur authentifié (index.php). Les lignes d'évaluation
    //   sont contrôlées en rôle ET en province ; les lignes refusées ne
    //   sont pas confirmées, le client les rejouera ou les signalera.
    public function push($user = null)
    {
        $raw = file_get_contents('php://input');
        $payload = json_decode($raw, true);

        if (!is_array($payload)) {
            return ['ok' => false, 'error' => 'Corps JSON invalide'];
        }

        $schemas = $this->schemas();
        $confirmed = [];

        foreach ($payload as $table => $rows) {
            if (!isset($schemas[$table]) || !is_array($rows) || count($rows) === 0) {
                $confirmed[$table] = [];
                continue;
            }

            $this->db->exec($schemas[$table]['create']);
            $this->ensureColumns($table, $schemas[$table]['cols']);

            if (in_array($table, ['evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions'], true)) {
                $rows = $this->authorizedEvaluationRows($table, $rows, $user);
                if (!$rows) {
                    $confirmed[$table] = [];
                    continue;
                }
            }

            $confirmed[$table] = $this->upsert($table, $rows, $schemas[$table]);
        }

        return ['ok' => true, 'confirmed' => $confirmed];
    }

    // ---------------------------------------------------------------
    // PULL — réception des tables (miroir de src/sync.js)
    // ---------------------------------------------------------------
    //   Retourne les tables de référence + les évaluations pour permettre la
    //   synchronisation entre différents terminaux/navigateurs.
    //   Les TOMBSTONES (`deleted=1`) sont inclus : sans eux, une suppression
    //   effectuée sur un terminal ne serait jamais répercutée sur les autres
    //   (le client filtre déjà les lignes supprimées à l'affichage).
    //   `deleted` est normalisé en booléen pour le client IndexedDB.
    //   $user : acteur authentifié ; un compte provincial ne reçoit que
    //   ses évaluations (et leurs piliers/exigences). Master : tout.
    public function pull($user = null)
    {
        $data = [];
        foreach (['provinces', 'zones_sante', 'aires_sante', 'ess', 'menaces', 'piliers', 'exigences', 'questions', 'evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions'] as $name) {
            $this->ensureTable($name);
            $this->ensureColumns($name, $this->schemas()[$name]['cols']);
            $rows = $this->db->query("select * from `$name`")->fetchAll() ?: [];
            $data[$name] = array_map(static function ($r) use ($name) {
                $r['deleted'] = (int)($r['deleted'] ?? 0) === 1;
                if ($name === 'evaluation_questions') {
                    $r['statut'] = (int)($r['statut'] ?? 0) === 1;
                }
                return $r;
            }, $rows);
        }

        $scope = $this->userProvinceScope($user);
        if ($scope !== null) {
            $data['evaluations'] = array_values(array_filter(
                $data['evaluations'],
                fn($row) => $this->normalizeProvince($row['province'] ?? '') === $scope
            ));

            // Les enfants ne sont renvoyés que si leur parent est autorisé.
            $evaluationIds = array_fill_keys(
                array_map(static fn($row) => (string)($row['id'] ?? ''), $data['evaluations']),
                true
            );
            $data['evaluation_piliers'] = array_values(array_filter(
                $data['evaluation_piliers'],
                fn($row) => isset($evaluationIds[(string)($row['evaluation_id'] ?? '')])
            ));

            $pilierIds = array_fill_keys(
                array_map(static fn($row) => (string)($row['id'] ?? ''), $data['evaluation_piliers']),
                true
            );
            $data['evaluation_exigences'] = array_values(array_filter(
                $data['evaluation_exigences'],
                fn($row) => isset($pilierIds[(string)($row['evaluation_pilier_id'] ?? '')])
            ));
            $exigenceIds = array_fill_keys(
                array_map(static fn($row) => (string)($row['id'] ?? ''), $data['evaluation_exigences']),
                true
            );
            $data['evaluation_questions'] = array_values(array_filter(
                $data['evaluation_questions'],
                fn($row) => isset($exigenceIds[(string)($row['exigence_id'] ?? '')])
            ));
        }

        return ['ok' => true, 'data' => $data];
    }

    // ---------------------------------------------------------------
    // PÉRIMÈTRE PROVINCIAL ET AUTORISATION DES LIGNES D'ÉVALUATION
    // ---------------------------------------------------------------
    //   Miroir de app/src/scope.js : libellés comparés sans accents, sans
    //   casse et sans séparateurs, car les comptes utilisent parfois
    //   « Nord-Kivu » là où le référentiel écrit « Nord Kivu ».
    //   Master (ou un compte sans province) n'est jamais restreint.
    protected function normalizeProvince($value)
    {
        $text = (string)($value ?? '');
        if ($text === '') return '';

        // Translittération des caractères français avant le passage en
        // minuscules : iconv n'est pas garanti sur tous les hébergements.
        $text = strtr($text, [
            'à' => 'a', 'á' => 'a', 'â' => 'a', 'ä' => 'a', 'ã' => 'a', 'å' => 'a',
            'ç' => 'c',
            'è' => 'e', 'é' => 'e', 'ê' => 'e', 'ë' => 'e',
            'ì' => 'i', 'í' => 'i', 'î' => 'i', 'ï' => 'i',
            'ñ' => 'n',
            'ò' => 'o', 'ó' => 'o', 'ô' => 'o', 'ö' => 'o', 'õ' => 'o',
            'ù' => 'u', 'ú' => 'u', 'û' => 'u', 'ü' => 'u',
            'ý' => 'y', 'ÿ' => 'y',
            'À' => 'A', 'Á' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Ã' => 'A', 'Å' => 'A',
            'Ç' => 'C',
            'È' => 'E', 'É' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Ì' => 'I', 'Í' => 'I', 'Î' => 'I', 'Ï' => 'I',
            'Ñ' => 'N',
            'Ò' => 'O', 'Ó' => 'O', 'Ô' => 'O', 'Ö' => 'O', 'Õ' => 'O',
            'Ù' => 'U', 'Ú' => 'U', 'Û' => 'U', 'Ü' => 'U',
            'Ý' => 'Y', 'Ÿ' => 'Y',
            'œ' => 'oe', 'Œ' => 'OE', 'æ' => 'ae', 'Æ' => 'AE'
        ]);

        $text = strtolower($text);
        $text = preg_replace('/[^a-z0-9]+/', ' ', $text) ?? '';
        return trim($text);
    }

    // null = aucune restriction (Master ou compte sans province).
    protected function userProvinceScope($user)
    {
        if (!is_array($user)) return null;
        if ((string)($user['role'] ?? '') === 'Master') return null;

        $province = trim((string)($user['province'] ?? ''));
        if ($province === '') return null;
        return $this->normalizeProvince($province);
    }

    protected function isDeletedValue($value)
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    // Ligne d'évaluation déjà stockée (null si absente).
    protected function evaluationRow($id)
    {
        $id = (string)($id ?? '');
        if ($id === '') return null;
        $this->ensureTable('evaluations');
        $stmt = $this->db->prepare("select * from `evaluations` where id = ? limit 1");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    // Ligne enfant déjà stockée (piliers / exigences).
    protected function childRow($table, $id)
    {
        if (!in_array($table, ['evaluation_piliers', 'evaluation_exigences', 'evaluation_questions'], true)) return null;
        $id = (string)($id ?? '');
        if ($id === '') return null;
        $this->ensureTable($table);
        $stmt = $this->db->prepare("select * from `$table` where id = ? limit 1");
        $stmt->execute([$id]);
        return $stmt->fetch() ?: null;
    }

    // Évaluation à laquelle se rattache une ligne enfant.
    protected function evaluationIdForChild($table, array $row)
    {
        if ($table === 'evaluation_piliers') {
            return (string)($row['evaluation_id'] ?? '');
        }
        if ($table === 'evaluation_exigences') {
            $pilierId = (string)($row['evaluation_pilier_id'] ?? '');
            if ($pilierId === '') return '';
            $this->ensureTable('evaluation_piliers');
            $stmt = $this->db->prepare("select evaluation_id from `evaluation_piliers` where id = ? limit 1");
            $stmt->execute([$pilierId]);
            $value = $stmt->fetchColumn();
            return $value === false ? '' : (string)$value;
        }
        if ($table === 'evaluation_questions') {
            $exigenceId = (string)($row['exigence_id'] ?? '');
            if ($exigenceId === '') return '';
            $this->ensureTable('evaluation_exigences');
            $this->ensureTable('evaluation_piliers');
            $stmt = $this->db->prepare("
                select p.evaluation_id
                from `evaluation_exigences` e
                join `evaluation_piliers` p on p.id = e.evaluation_pilier_id
                where e.id = ? limit 1
            ");
            $stmt->execute([$exigenceId]);
            $value = $stmt->fetchColumn();
            return $value === false ? '' : (string)$value;
        }
        return '';
    }

    // Filtre les lignes d'évaluation envoyées par le client : rôle requis
    // pour l'action (création / modification / suppression / validation)
    // ET périmètre provincial du parent. Une ligne refusée n'est pas
    // confirmée : elle reste en attente côté client.
    protected function authorizedEvaluationRows($table, array $rows, $user)
    {
        if (!is_array($user) || (string)($user['role'] ?? '') === '') return [];

        $role = (string)$user['role'];
        $scope = $this->userProvinceScope($user);
        $allowed = [];

        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $id = (string)($row['id'] ?? '');
            if ($id === '') continue;

            $deleted = $this->isDeletedValue($row['deleted'] ?? false);

            if ($table === 'evaluations') {
                $existing = $this->evaluationRow($id);

                $permission = $deleted
                    ? 'evaluation.delete'
                    : ($existing ? 'evaluation.edit' : 'evaluation.create');
                if (!Roles::can($role, $permission)) continue;

                // Le passage à l'état validé est une action distincte :
                // la permission d'édition ne suffit pas (règle Editeur).
                if (!$deleted) {
                    $nextState = (string)($row['etat'] ?? ($existing['etat'] ?? ''));
                    $previousState = (string)($existing['etat'] ?? '');
                    if ($nextState === 'Valide' && $previousState !== 'Valide'
                        && !Roles::can($role, 'evaluation.validate')) {
                        continue;
                    }
                }

                if ($scope !== null) {
                    $province = (string)($row['province'] ?? '');
                    if ($province === '' && $existing) {
                        $province = (string)($existing['province'] ?? '');
                    }
                    // La ligne entrante ET la ligne déjà stockée doivent
                    // rester dans le périmètre : impossible d'aller modifier
                    // une évaluation hors zone en devinant son identifiant.
                    if ($this->normalizeProvince($province) !== $scope) continue;
                    if ($existing && $this->normalizeProvince($existing['province'] ?? '') !== $scope) continue;
                }

                $allowed[] = $row;
                continue;
            }

            // Enfants : l'autorisation se déduit du parent.
            $parentId = $this->evaluationIdForChild($table, $row);
            if ($parentId === '') continue;
            $parent = $this->evaluationRow($parentId);
            if (!$parent) continue;

            $existing = $this->childRow($table, $id);
            $previousParentId = $existing
                ? $this->evaluationIdForChild($table, $existing)
                : '';
            $previousParent = $previousParentId !== ''
                ? $this->evaluationRow($previousParentId)
                : null;

            $permission = $deleted
                ? 'evaluation.delete'
                : ($existing ? 'evaluation.edit' : 'evaluation.create');
            if (!Roles::can($role, $permission)) continue;

            // Une création / modification ne doit pas ressusciter des
            // enfants sous une évaluation supprimée. La suppression en
            // cascade, elle, doit pouvoir finir (parent déjà tombstone).
            if (!$deleted && $this->isDeletedValue($parent['deleted'] ?? false)) continue;

            if ($scope !== null) {
                if ($this->normalizeProvince($parent['province'] ?? '') !== $scope) continue;
                if ($previousParent
                    && $this->normalizeProvince($previousParent['province'] ?? '') !== $scope) {
                    continue;
                }
            }

            $allowed[] = $row;
        }

        return $allowed;
    }

    // ---------------------------------------------------------------
    // ADMINISTRATION / GESTION DISTANTE (c=admin&action=…)
    // ---------------------------------------------------------------

    protected function ensureTable($name)
    {
        $def = $this->schemas()[$name] ?? null;
        if ($def) $this->db->exec($def['create']);
    }

    // Ajoute les colonnes manquantes d'une table déjà créée (évolution
    // de schéma) sans toucher aux lignes existantes. Type choisi par
    // convention sur le nom du champ.
    protected function ensureColumns($name, array $cols)
    {
        $typeFor = static function ($col) {
            if ($col === 'id' || str_ends_with($col, '_id')) return "varchar(64) null";
            if ($col === 'deleted') return "tinyint(1) not null default 0";
            if ($col === 'sync_status') return "varchar(24) not null default 'synced'";
            if ($col === 'niveau') return "varchar(100) not null default ''";
            if ($col === 'lib') return "text";
            return "text";
        };

        $existing = [];
        $row = $this->db->query(
            "select column_name from information_schema.columns
             where table_schema = database() and table_name = " . $this->db->quote($name)
        );
        foreach ($row ?: [] as $r) {
            $existing[$r['column_name']] = true;
        }

        foreach ($cols as $col) {
            if (isset($existing[$col])) continue;
            $sql = "alter table `$name` add column `$col` " . $typeFor($col);
            try {
                $this->db->exec($sql);
            } catch (\PDOException $e) {
                error_log("schema/$name add $col : " . $e->getMessage());
            }
        }
    }

    // Export JSON de TOUTES les tables.
    public function exportAll()
    {
        $data = [];
        foreach ($this->schemas() as $name => $def) {
            $this->ensureTable($name);
            $data[$name] = $this->db->query("select * from `$name`")->fetchAll();
        }
        return ['ok' => true, 'data' => $data];
    }

    // Export JSON des seules tables d'évaluation.
    public function exportEvaluations()
    {
        $data = [];
        foreach (['evaluations', 'evaluation_piliers', 'evaluation_exigences', 'evaluation_questions'] as $name) {
            $this->ensureTable($name);
            $data[$name] = $this->db->query("select * from `$name`")->fetchAll();
        }
        return ['ok' => true, 'data' => $data];
    }

    // ---------------------------------------------------------------
    // PUBLICATION / CONSOLIDATION (c=evaluations&action=…)
    // ---------------------------------------------------------------
    //   evaluation = enregistrement `evaluations` avec etat='Valide'
    //                et deleted=0.
    //   Clé de consolidation (miroir de app/src/consolidation.js) :
    //                axe | menace_id | niveau | province | entite.
    //   Consolidation = pour chaque clé, la version la plus récente
    //                (update_at le plus grand) parmi les validées.
    // ---------------------------------------------------------------

    // Liste des évaluations validées (publier au format JSON), restreinte
    // au périmètre provincial de l'acteur (Master : tout).
    public function evaluationsValidated($user = null)
    {
        $this->ensureTable('evaluations');
        $rows = $this->db->query(
            "select * from `evaluations` where etat = 'Valide' and deleted = 0 order by update_at desc"
        )->fetchAll() ?: [];

        $scope = $this->userProvinceScope($user);
        if ($scope !== null) {
            $rows = array_values(array_filter(
                $rows,
                fn($row) => $this->normalizeProvince($row['province'] ?? '') === $scope
            ));
        }

        return ['ok' => true, 'count' => count($rows), 'evaluations' => $rows];
    }

    // Évaluations retenues pour la consolidation (la plus récente par clé),
    // dans le périmètre provincial de l'acteur (Master : tout).
    public function consolidation($withDetail = false, $user = null)
    {
        $this->ensureTable('evaluations');
        $rows = $this->db->query(
            "select * from `evaluations` where etat = 'Valide' and deleted = 0"
        )->fetchAll() ?: [];

        $scope = $this->userProvinceScope($user);
        if ($scope !== null) {
            $rows = array_values(array_filter(
                $rows,
                fn($row) => $this->normalizeProvince($row['province'] ?? '') === $scope
            ));
        }

        $latest = [];
        foreach ($rows as $row) {
            $key = implode('|', [
                $row['axe'] ?? '',
                $row['menace_id'] ?? '',
                $row['niveau'] ?? '',
                $row['province'] ?? '',
                $row['entite'] ?? ''
            ]);
            $updateAt = (string)($row['update_at'] ?? '');
            $current = isset($latest[$key]) ? (string)($latest[$key]['update_at'] ?? '') : '';
            if ($current === '' || $updateAt > $current) {
                $latest[$key] = $row;
            }
        }

        $evaluations = array_values($latest);
        usort($evaluations, static function ($a, $b) {
            return strcmp((string)($b['update_at'] ?? ''), (string)($a['update_at'] ?? ''));
        });

        $result = ['ok' => true, 'count' => count($evaluations), 'evaluations' => $evaluations];

        if ($withDetail) {
            $ids = array_map(static fn($e) => $e['id'], $evaluations);
            $result['piliers'] = [];
            $result['exigences'] = [];
            $result['questions'] = [];
            if ($ids) {
                $this->ensureTable('evaluation_piliers');
                $this->ensureTable('evaluation_exigences');
                $this->ensureTable('evaluation_questions');
                $in = implode(',', array_map([$this->db, 'quote'], $ids));
                $piliers = $this->db->query("select * from `evaluation_piliers` where evaluation_id in ($in)")->fetchAll() ?: [];
                $result['piliers'] = $piliers;
                if ($piliers) {
                    $pilierIds = array_map(static fn($p) => $p['id'], $piliers);
                    $inP = implode(',', array_map([$this->db, 'quote'], $pilierIds));
                    $exigences = $this->db->query("select * from `evaluation_exigences` where evaluation_pilier_id in ($inP)")->fetchAll() ?: [];
                    $result['exigences'] = $exigences;
                    if ($exigences) {
                        $exigenceIds = array_map(static fn($e) => $e['id'], $exigences);
                        $inE = implode(',', array_map([$this->db, 'quote'], $exigenceIds));
                        $result['questions'] = $this->db->query("select * from `evaluation_questions` where exigence_id in ($inE)")->fetchAll() ?: [];
                    }
                }
            }
            $result['count'] = count($evaluations);
        }

        return $result;
    }

    // Vide TOUTES les tables (suppression réelle côté serveur).
    public function purgeAll()
    {
        return $this->purge(array_keys($this->schemas()));
    }

    // « Vide » les tables d'évaluation côté serveur en SUPPRESSION LOGIQUE.
    //   Un TRUNCATE ne serait pas propagé : les autres terminaux conserveraient
    //   leurs copies et pourraient même les repousser. En passant deleted=1,
    //   le pull renvoie des tombstones que chaque terminal applique.
    public function purgeEvaluations()
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $purged = [];
        foreach (['evaluation_questions', 'evaluation_exigences', 'evaluation_piliers', 'evaluations'] as $name) {
            $this->ensureTable($name);
            $stmt = $this->db->prepare(
                "update `$name` set deleted = 1, sync_status = 'synced', update_at = ? where deleted = 0"
            );
            $stmt->execute([$now]);
            $purged[$name] = $stmt->rowCount();
        }
        return ['ok' => true, 'purged' => $purged, 'soft' => true];
    }

    protected function purge(array $tables)
    {
        $this->db->exec("set foreign_key_checks = 0");
        $purged = [];
        foreach ($tables as $name) {
            $this->ensureTable($name);
            $purged[$name] = (int)$this->db->exec("truncate table `$name`");
        }
        $this->db->exec("set foreign_key_checks = 1");
        return ['ok' => true, 'purged' => $purged];
    }

    protected function upsert($table, array $rows, array $def)
    {
        $allowed = array_fill_keys($def['cols'], true);
        $fields = [];

        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            foreach (array_keys($row) as $f) {
                if (isset($allowed[$f]) && !in_array($f, $fields, true)) {
                    $fields[] = $f;
                }
            }
        }
        if (!$fields) return [];

        // Id en tête (déterminisme → requête INSERT stable), puis ordre
        // alphabétique : comparateur valide (transitif, antisymétrique).
        usort($fields, static function ($a, $b) {
            if ($a === 'id' && $b !== 'id') return -1;
            if ($b === 'id' && $a !== 'id') return 1;
            return strcmp($a, $b);
        });

        $cols = implode('`,`', $fields);
        $assign = implode(',', array_map(static function ($f) {
            return "`$f` = values(`$f`)";
        }, $fields));
        $rowMarks = '(' . implode(',', array_fill(0, count($fields), '?')) . ')';
        $sqlForCount = static function ($count) use ($table, $cols, $rowMarks, $assign) {
            return "insert into `$table` (`$cols`) values "
                . implode(',', array_fill(0, $count, $rowMarks))
                . " on duplicate key update $assign";
        };
        $singleStmt = $this->db->prepare($sqlForCount(1));
        $confirmed = [];
        $validRows = array_values(array_filter($rows, static function ($row) {
            return is_array($row) && !empty($row['id']);
        }));

        foreach (array_chunk($validRows, 250) as $chunk) {
            $values = [];
            foreach ($chunk as $row) {
                array_push($values, ...$this->valuesForRow($row, $fields, $def));
            }

            try {
                $this->db->beginTransaction();
                $this->db->prepare($sqlForCount(count($chunk)))->execute($values);
                $this->db->commit();
                foreach ($chunk as $row) {
                    $confirmed[] = (string)$row['id'];
                }
            } catch (\PDOException $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                foreach ($chunk as $row) {
                    try {
                        $singleStmt->execute($this->valuesForRow($row, $fields, $def));
                        $confirmed[] = (string)$row['id'];
                    } catch (\PDOException $rowError) {
                        error_log("sync/$table id=" . (string)$row['id'] . " : " . $rowError->getMessage());
                    }
                }
            }
        }

        return $confirmed;
    }

    protected function valuesForRow(array $row, array $fields, array $def)
    {
        $values = [];
        foreach ($fields as $field) {
            $value = $row[$field] ?? null;
            if ($field === 'deleted') $value = $this->toBool($value);
            if (in_array($field, $def['bool'] ?? [], true)) $value = $this->toBool($value);
            if ($field === 'sync_status') $value = 'synced';
            if (isset($def['numeric'][$field]) && $value !== null) {
                $value = $this->toNumeric($value, $def['numeric'][$field]);
            }
            $values[] = $value;
        }
        return $values;
    }

    protected function toBool($v)
    {
        if ($v === null) return 0;
        if (is_bool($v)) return $v ? 1 : 0;
        if (is_string($v)) {
            return in_array(strtolower(trim($v)), ['1', 'true', 'yes', 'on'], true) ? 1 : 0;
        }
        return $v ? 1 : 0;
    }

    protected function toNumeric($v, $type)
    {
        if (is_bool($v)) return $v ? 1 : 0;
        if (!is_numeric($v)) return $type === 'double' ? 0.0 : 0;
        return $type === 'double' ? (float)$v : (int)$v;
    }
}