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
//             piliers, exigences, evaluations,
//             evaluation_piliers, evaluation_exigences)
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
    public function push()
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
    public function pull()
    {
        $data = [];
        foreach (['provinces', 'zones_sante', 'aires_sante', 'ess', 'menaces', 'piliers', 'exigences', 'evaluations', 'evaluation_piliers', 'evaluation_exigences'] as $name) {
            $this->ensureTable($name);
            $this->ensureColumns($name, $this->schemas()[$name]['cols']);
            $rows = $this->db->query("select * from `$name`")->fetchAll() ?: [];
            $data[$name] = array_map(static function ($r) {
                $r['deleted'] = (int)($r['deleted'] ?? 0) === 1;
                return $r;
            }, $rows);
        }
        return ['ok' => true, 'data' => $data];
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
        foreach (['evaluations', 'evaluation_piliers', 'evaluation_exigences'] as $name) {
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

    // Liste de TOUTES les évaluations validées (publier au format JSON).
    public function evaluationsValidated()
    {
        $this->ensureTable('evaluations');
        $rows = $this->db->query(
            "select * from `evaluations` where etat = 'Valide' and deleted = 0 order by update_at desc"
        )->fetchAll() ?: [];
        return ['ok' => true, 'count' => count($rows), 'evaluations' => $rows];
    }

    // Évaluations retenues pour la consolidation (la plus récente par clé).
    public function consolidation($withDetail = false)
    {
        $this->ensureTable('evaluations');
        $rows = $this->db->query(
            "select * from `evaluations` where etat = 'Valide' and deleted = 0"
        )->fetchAll() ?: [];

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
            if ($ids) {
                $this->ensureTable('evaluation_piliers');
                $this->ensureTable('evaluation_exigences');
                $in = implode(',', array_map([$this->db, 'quote'], $ids));
                $piliers = $this->db->query("select * from `evaluation_piliers` where evaluation_id in ($in)")->fetchAll() ?: [];
                $result['piliers'] = $piliers;
                if ($piliers) {
                    $pilierIds = array_map(static fn($p) => $p['id'], $piliers);
                    $inP = implode(',', array_map([$this->db, 'quote'], $pilierIds));
                    $result['exigences'] = $this->db->query("select * from `evaluation_exigences` where evaluation_pilier_id in ($inP)")->fetchAll() ?: [];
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
        foreach (['evaluation_exigences', 'evaluation_piliers', 'evaluations'] as $name) {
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