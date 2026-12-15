<?php
// ===============================================================
// PREP-URGENCES — DIAGNOSTIC DE SANTÉ DE L'APPLICATION (health.php)
// ===============================================================
// Usage :
//   - Navigateur : GET /api/health.php (interface visuelle de diagnostic)
//   - JSON / API : GET /api/health.php?format=json ou Accept: application/json
//   - Routeur    : GET /api/index.php?c=health
//
// Ce fichier expose prep_urgences_health_report() et peut aussi être inclus
// (ex. par install.php) sans effets de bord sur les en-têtes/réponse.
// ===============================================================

date_default_timezone_set('UTC');

if (!function_exists('prep_urgences_health_report')) {
    function prep_urgences_health_report(): array
    {
        $startTime = microtime(true);
        $checks = [];
        $warnings = 0;
        $errors = 0;

        $addCheck = static function (string $id, string $category, string $label, string $status, string $message, array $meta = []) use (&$checks, &$warnings, &$errors) {
            if ($status === 'error') {
                $errors++;
            } elseif ($status === 'warn') {
                $warnings++;
            }
            $checks[$id] = [
                'id' => $id,
                'category' => $category,
                'label' => $label,
                'status' => $status, // 'ok' | 'warn' | 'error'
                'ok' => $status === 'ok',
                'message' => $message,
                'meta' => $meta
            ];
        };

        // -----------------------------------------------------------
        // 1. ENVIRONNEMENT PHP & EXTENSIONS
        // -----------------------------------------------------------
        $phpVersion = PHP_VERSION;
        $phpOk = version_compare($phpVersion, '8.0.0', '>=');
        $addCheck(
            'php_version',
            'Système & PHP',
            'Version PHP',
            $phpOk ? 'ok' : 'error',
            "PHP {$phpVersion} (minimum requis : 8.0.0)",
            ['version' => $phpVersion, 'sapi' => PHP_SAPI, 'timezone' => date_default_timezone_get()]
        );

        $requiredExts = ['pdo', 'pdo_mysql', 'json', 'mbstring', 'openssl', 'filter'];
        $missingExts = [];
        foreach ($requiredExts as $ext) {
            if (!extension_loaded($ext)) {
                $missingExts[] = $ext;
            }
        }
        $addCheck(
            'php_extensions',
            'Système & PHP',
            'Extensions PHP requises',
            empty($missingExts) ? 'ok' : 'error',
            empty($missingExts)
                ? 'Toutes les extensions sont chargées (' . implode(', ', $requiredExts) . ')'
                : 'Extensions manquantes : ' . implode(', ', $missingExts),
            ['required' => $requiredExts, 'missing' => $missingExts]
        );

        // -----------------------------------------------------------
        // 2. FICHIERS DE CONFIGURATION, LOGS & SQL
        // -----------------------------------------------------------
        $configFile = __DIR__ . '/config.ini';
        $configData = is_file($configFile) ? @parse_ini_file($configFile, true) : false;
        $launcher = is_array($configData) ? ($configData['common']['launcher'] ?? '') : '';
        $dbParams = (is_array($configData) && $launcher !== '' && isset($configData[$launcher]))
            ? $configData[$launcher]
            : null;

        if (is_array($dbParams)) {
            $dbname = $dbParams['db'] ?? $dbParams['name'] ?? 'prep_urgences';
            $addCheck(
                'config_ini',
                'Configuration & Fichiers',
                'Fichier config.ini',
                'ok',
                "Mode actif : « {$launcher} » (hôte : " . ($dbParams['host'] ?? 'inconnu') . ", base : {$dbname})",
                [
                    'launcher' => $launcher,
                    'host' => $dbParams['host'] ?? '',
                    'db' => $dbname,
                    'allow_any_origin' => filter_var($configData['common']['allow_any_origin'] ?? false, FILTER_VALIDATE_BOOL),
                    'allowed_origins' => $configData['common']['allowed_origins'] ?? []
                ]
            );
        } else {
            $addCheck(
                'config_ini',
                'Configuration & Fichiers',
                'Fichier config.ini',
                'error',
                'Fichier config.ini absent, illisible ou section [launcher] invalide.'
            );
        }

        // CORS & .htaccess
        $htaccessFile = __DIR__ . '/.htaccess';
        $hasHtaccess = is_file($htaccessFile);
        $allowAnyOrigin = is_array($configData) ? filter_var($configData['common']['allow_any_origin'] ?? false, FILTER_VALIDATE_BOOL) : false;
        $allowedOrigins = is_array($configData) ? ($configData['common']['allowed_origins'] ?? []) : [];
        if (!is_array($allowedOrigins)) {
            $allowedOrigins = [$allowedOrigins];
        }
        $addCheck(
            'frontend_cors',
            'Configuration & Fichiers',
            'Configuration Front-end & CORS',
            'ok',
            ($allowAnyOrigin ? 'CORS permissif actif (toutes origines acceptées)' : 'CORS liste blanche (' . count($allowedOrigins) . ' origine(s))')
                . ($hasHtaccess ? ' • .htaccess présent' : ' • .htaccess absent'),
            ['allow_any_origin' => $allowAnyOrigin, 'allowed_origins' => $allowedOrigins, 'htaccess' => $hasHtaccess]
        );

        // Permissions d'écriture sur api.log
        $logFile = __DIR__ . '/api.log';
        $logWritable = (is_file($logFile) && is_writable($logFile)) || (!is_file($logFile) && is_writable(__DIR__));
        $addCheck(
            'api_log',
            'Configuration & Fichiers',
            'Journal applicatif (api.log)',
            $logWritable ? 'ok' : 'warn',
            $logWritable ? 'Écriture autorisée dans api/api.log' : 'Le fichier api.log ou le dossier api/ n\'est pas accessible en écriture.',
            ['writable' => $logWritable, 'exists' => is_file($logFile), 'size' => is_file($logFile) ? filesize($logFile) : 0]
        );

        // Présence des fichiers SQL (db.sql & seed.sql)
        $dbSqlPath = is_file(__DIR__ . '/db.sql') ? __DIR__ . '/db.sql' : (is_file(__DIR__ . '/db/db.sql') ? __DIR__ . '/db/db.sql' : null);
        $seedSqlPath = is_file(__DIR__ . '/seed.sql') ? __DIR__ . '/seed.sql' : (is_file(__DIR__ . '/db/seed.sql') ? __DIR__ . '/db/seed.sql' : null);

        $sqlFilesOk = $dbSqlPath !== null && $seedSqlPath !== null;
        $addCheck(
            'sql_files',
            'Configuration & Fichiers',
            'Scripts SQL (db.sql & seed.sql)',
            $sqlFilesOk ? 'ok' : 'error',
            $sqlFilesOk
                ? sprintf(
                    'db.sql (%s Ko) et seed.sql (%s Mo) disponibles.',
                    number_format(filesize($dbSqlPath) / 1024, 1, ',', ' '),
                    number_format(filesize($seedSqlPath) / 1048576, 2, ',', ' ')
                )
                : 'Fichier(s) manquant(s) : ' . implode(', ', array_filter([
                    $dbSqlPath === null ? 'db.sql' : null,
                    $seedSqlPath === null ? 'seed.sql' : null
                ])),
            [
                'db_sql' => $dbSqlPath ? basename($dbSqlPath) : null,
                'db_sql_size' => $dbSqlPath ? filesize($dbSqlPath) : 0,
                'seed_sql' => $seedSqlPath ? basename($seedSqlPath) : null,
                'seed_sql_size' => $seedSqlPath ? filesize($seedSqlPath) : 0
            ]
        );

        // Contrôleurs PHP essentiels
        $coreModules = ['config.php', 'cors.php', 'engine.php', 'roles.php', 'auth.php', 'users.php', 'password.php', 'index.php'];
        $missingModules = [];
        foreach ($coreModules as $mod) {
            if (!is_file(__DIR__ . '/' . $mod)) {
                $missingModules[] = $mod;
            }
        }
        $addCheck(
            'api_modules',
            'Configuration & Fichiers',
            'Contrôleurs API PHP',
            empty($missingModules) ? 'ok' : 'error',
            empty($missingModules)
                ? 'Tous les contrôleurs API sont présents (' . count($coreModules) . '/' . count($coreModules) . ')'
                : 'Contrôleurs manquants : ' . implode(', ', $missingModules),
            ['modules' => $coreModules, 'missing' => $missingModules]
        );

        // -----------------------------------------------------------
        // 3. BASE DE DONNÉES, TABLES ET DONNÉES PAR DÉFAUT
        // -----------------------------------------------------------
        $expectedTables = [
            // Authentification & Sécurité
            'auth_users' => ['group' => 'Sécurité & Comptes', 'min_seed' => 4, 'label' => 'Utilisateurs (auth_users)'],
            'auth_session' => ['group' => 'Sécurité & Comptes', 'min_seed' => 0, 'label' => 'Sessions actives (auth_session)'],
            'auth_attempt' => ['group' => 'Sécurité & Comptes', 'min_seed' => 0, 'label' => 'Tentatives de connexion (auth_attempt)'],
            'password_otp' => ['group' => 'Sécurité & Comptes', 'min_seed' => 0, 'label' => 'Codes OTP (password_otp)'],
            'password_reset' => ['group' => 'Sécurité & Comptes', 'min_seed' => 0, 'label' => 'Jetons de réinitialisation (password_reset)'],
            // Hiérarchie sanitaire
            'provinces' => ['group' => 'Hiérarchie sanitaire', 'min_seed' => 26, 'label' => 'Provinces (provinces)'],
            'zones_sante' => ['group' => 'Hiérarchie sanitaire', 'min_seed' => 500, 'label' => 'Zones de santé (zones_sante)'],
            'aires_sante' => ['group' => 'Hiérarchie sanitaire', 'min_seed' => 8000, 'label' => 'Aires de santé (aires_sante)'],
            'ess' => ['group' => 'Hiérarchie sanitaire', 'min_seed' => 20000, 'label' => 'Établissements de soins (ess)'],
            // Référentiel d'évaluation
            'menaces' => ['group' => 'Référentiel métier', 'min_seed' => 14, 'label' => 'Menaces (menaces)'],
            'piliers' => ['group' => 'Référentiel métier', 'min_seed' => 150, 'label' => 'Piliers (piliers)'],
            'exigences' => ['group' => 'Référentiel métier', 'min_seed' => 700, 'label' => 'Exigences (exigences)'],
            'questions' => ['group' => 'Référentiel métier', 'min_seed' => 700, 'label' => 'Questions (questions)'],
            // Évaluations
            'evaluations' => ['group' => 'Évaluations', 'min_seed' => 0, 'label' => 'Évaluations (evaluations)'],
            'evaluation_piliers' => ['group' => 'Évaluations', 'min_seed' => 0, 'label' => 'Piliers évalués (evaluation_piliers)'],
            'evaluation_exigences' => ['group' => 'Évaluations', 'min_seed' => 0, 'label' => 'Exigences évaluées (evaluation_exigences)'],
            'evaluation_questions' => ['group' => 'Évaluations', 'min_seed' => 0, 'label' => 'Questions évaluées (evaluation_questions)']
        ];

        $tableStats = [];
        $dbConnected = false;
        $dbExists = false;
        $serverVersion = null;
        $charsetOk = false;
        $tzOk = false;

        if (is_array($dbParams)) {
            $host = $dbParams['host'] ?? 'localhost';
            $user = $dbParams['user'] ?? 'root';
            $pwd = $dbParams['pwd'] ?? '';
            $dbname = $dbParams['db'] ?? $dbParams['name'] ?? 'prep_urgences';

            try {
                $pdo = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pwd, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_TIMEOUT => 5
                ]);
                $dbConnected = true;
                $serverVersion = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);

                $addCheck(
                    'mysql_server',
                    'Base de données MySQL',
                    'Connexion au serveur MySQL',
                    'ok',
                    "Connecté à {$host} (MySQL/MariaDB {$serverVersion})",
                    ['host' => $host, 'server_version' => $serverVersion]
                );

                // Vérifier l'existence de la base
                $stmt = $pdo->query("SHOW DATABASES LIKE " . $pdo->quote($dbname));
                $dbExists = $stmt !== false && $stmt->fetchColumn() !== false;

                if (!$dbExists) {
                    $addCheck(
                        'mysql_database',
                        'Base de données MySQL',
                        "Base de données « {$dbname} »",
                        'error',
                        "La base de données « {$dbname} » n'existe pas encore. Lancez install.php pour l'initialiser."
                    );
                } else {
                    $pdo->exec("USE `{$dbname}`");
                    $pdo->exec("SET NAMES utf8mb4");
                    $pdo->exec("SET time_zone = '+00:00'");

                    $csRow = $pdo->query("SELECT @@character_set_connection AS cs, @@time_zone AS tz")->fetch();
                    $charsetOk = ($csRow['cs'] ?? '') === 'utf8mb4';
                    $tzOk = ($csRow['tz'] ?? '') === '+00:00';

                    $addCheck(
                        'mysql_database',
                        'Base de données MySQL',
                        "Base de données « {$dbname} »",
                        ($charsetOk && $tzOk) ? 'ok' : 'warn',
                        "Base « {$dbname} » active (charset : " . ($csRow['cs'] ?? '?') . ", fuseau : " . ($csRow['tz'] ?? '?') . ")",
                        ['database' => $dbname, 'charset' => $csRow['cs'] ?? '', 'time_zone' => $csRow['tz'] ?? '']
                    );

                    // Vérification des 17 tables et du nombre de lignes
                    $existingTables = array_flip($pdo->query("SHOW TABLES")->fetchAll(PDO::FETCH_COLUMN) ?: []);
                    $missingTables = [];
                    $emptySeedTables = [];

                    foreach ($expectedTables as $tName => $tMeta) {
                        $present = isset($existingTables[$tName]);
                        $count = 0;
                        if ($present) {
                            $count = (int) $pdo->query("SELECT COUNT(*) FROM `{$tName}`")->fetchColumn();
                        } else {
                            $missingTables[] = $tName;
                        }
                        $seedOk = $present && $count >= $tMeta['min_seed'];
                        if ($present && $tMeta['min_seed'] > 0 && !$seedOk) {
                            $emptySeedTables[] = "{$tName} ({$count}/{$tMeta['min_seed']})";
                        }
                        $tableStats[$tName] = [
                            'name' => $tName,
                            'label' => $tMeta['label'],
                            'group' => $tMeta['group'],
                            'exists' => $present,
                            'rows' => $count,
                            'min_seed' => $tMeta['min_seed'],
                            'seed_ok' => $seedOk
                        ];
                    }

                    $addCheck(
                        'mysql_tables',
                        'Base de données MySQL',
                        'Schéma des tables (' . count($expectedTables) . ' tables)',
                        empty($missingTables) ? 'ok' : 'error',
                        empty($missingTables)
                            ? 'Les ' . count($expectedTables) . ' tables requises sont présentes.'
                            : 'Tables manquantes (' . count($missingTables) . ') : ' . implode(', ', $missingTables),
                        ['expected' => count($expectedTables), 'missing' => $missingTables]
                    );

                    $addCheck(
                        'mysql_seed',
                        'Base de données MySQL',
                        'Données de référence & Seed initial',
                        (empty($missingTables) && empty($emptySeedTables)) ? 'ok' : 'warn',
                        (empty($missingTables) && empty($emptySeedTables))
                            ? sprintf(
                                '%d menaces, %d piliers, %d exigences, %d questions, %d provinces, %d zones, %d aires, %d ESS.',
                                $tableStats['menaces']['rows'] ?? 0,
                                $tableStats['piliers']['rows'] ?? 0,
                                $tableStats['exigences']['rows'] ?? 0,
                                $tableStats['questions']['rows'] ?? 0,
                                $tableStats['provinces']['rows'] ?? 0,
                                $tableStats['zones_sante']['rows'] ?? 0,
                                $tableStats['aires_sante']['rows'] ?? 0,
                                $tableStats['ess']['rows'] ?? 0
                            )
                            : 'Données par défaut incomplètes ou absentes : ' . implode(', ', array_merge($missingTables, $emptySeedTables)),
                        ['incomplete' => $emptySeedTables]
                    );

                    // Vérification spécifique des utilisateurs par défaut (dont au moins 1 Master actif)
                    if (isset($existingTables['auth_users'])) {
                        $activeMasters = (int) $pdo->query("SELECT COUNT(*) FROM `auth_users` WHERE role = 'Master' AND etat = 'Actif' AND deleted = 0")->fetchColumn();
                        $activeUsers = (int) $pdo->query("SELECT COUNT(*) FROM `auth_users` WHERE etat = 'Actif' AND deleted = 0")->fetchColumn();
                        $addCheck(
                            'auth_users_check',
                            'Base de données MySQL',
                            'Comptes utilisateurs & Administrateur Master',
                            ($activeMasters > 0 && $activeUsers >= 1) ? 'ok' : 'error',
                            ($activeMasters > 0)
                                ? "{$activeUsers} compte(s) actif(s) dont {$activeMasters} compte(s) Master."
                                : 'Aucun compte Master actif trouvé dans auth_users. Lancez l\'initialisation.',
                            ['active_users' => $activeUsers, 'active_masters' => $activeMasters]
                        );
                    }
                }
            } catch (Throwable $e) {
                $addCheck(
                    'mysql_server',
                    'Base de données MySQL',
                    'Connexion au serveur MySQL',
                    'error',
                    'Échec de connexion MySQL : ' . $e->getMessage()
                );
            }
        }

        $durationMs = round((microtime(true) - $startTime) * 1000, 2);
        $overallStatus = $errors > 0 ? 'unhealthy' : ($warnings > 0 ? 'degraded' : 'healthy');

        return [
            'ok' => $errors === 0,
            'status' => $overallStatus,
            'service' => 'prep-urgences-api',
            'mode' => $launcher ?: 'unknown',
            'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'duration_ms' => $durationMs,
            'summary' => [
                'total_checks' => count($checks),
                'ok' => count($checks) - $warnings - $errors,
                'warnings' => $warnings,
                'errors' => $errors
            ],
            'database' => [
                'connected' => $dbConnected,
                'exists' => $dbExists,
                'name' => $dbParams['db'] ?? $dbParams['name'] ?? 'prep_urgences',
                'server_version' => $serverVersion,
                'tables' => $tableStats
            ],
            'checks' => $checks
        ];
    }
}

// Exécution directe si appelé en point d'entrée (et non simplement inclus par un autre script)
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__ || ($_GET['c'] ?? '') === 'health') {
    $report = prep_urgences_health_report();

    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $format = strtolower((string) ($_GET['format'] ?? ''));
    $wantsJson = $format === 'json'
        || ($_GET['c'] ?? '') === 'health'
        || (strpos($accept, 'application/json') !== false && strpos($accept, 'text/html') === false);

    if ($wantsJson) {
        if (!$report['ok']) {
            http_response_code(503);
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        exit;
    }

    // Affichage HTML de la page de santé
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $statusBadge = [
        'healthy' => ['class' => 'bg-success', 'icon' => 'bi-check-circle-fill', 'text' => 'Opérationnel (Healthy)'],
        'degraded' => ['class' => 'bg-warning text-dark', 'icon' => 'bi-exclamation-triangle-fill', 'text' => 'Dégradé (Avertissements)'],
        'unhealthy' => ['class' => 'bg-danger', 'icon' => 'bi-x-circle-fill', 'text' => 'Non opérationnel (Erreurs)']
    ][$report['status']];
    ?>
<!doctype html>
<html lang="fr">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>État de santé (Health Check) — API Prep-Urgences</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
      body { background: #f4f6fb; color: #1e293b; }
      .card { border: 0; border-radius: 12px; box-shadow: 0 2px 6px rgba(15, 23, 42, .07); }
      .stat-num { font-size: 1.65rem; font-weight: 700; line-height: 1.1; }
      .table-sm td, .table-sm th { padding: .5rem .75rem; vertical-align: middle; }
      code { color: #0f4c81; }
    </style>
  </head>
  <body>
    <nav class="navbar navbar-expand-lg navbar-light bg-white shadow-sm mb-4">
      <div class="container">
        <a class="navbar-brand fw-semibold d-flex align-items-center gap-2" href="health.php">
          <i class="bi bi-heart-pulse-fill text-danger"></i>
          <span>API Prep-Urgences — Health Check</span>
        </a>
        <div class="d-flex align-items-center gap-2">
          <a href="install.php" class="btn btn-outline-primary btn-sm">
            <i class="bi bi-gear-wide-connected me-1"></i> Page d'installation
          </a>
          <a href="health.php?format=json" target="_blank" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-braces me-1"></i> JSON
          </a>
          <a href="health.php" class="btn btn-primary btn-sm">
            <i class="bi bi-arrow-clockwise me-1"></i> Actualiser
          </a>
        </div>
      </div>
    </nav>

    <main class="container pb-5">
      <!-- Bandeau de statut global -->
      <div class="card mb-4">
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
          <div>
            <div class="text-uppercase small fw-semibold text-secondary mb-1">Diagnostic système & base de données</div>
            <h1 class="h4 mb-1 d-flex align-items-center gap-2">
              <span class="badge <?php echo $statusBadge['class']; ?>">
                <i class="bi <?php echo $statusBadge['icon']; ?> me-1"></i><?php echo htmlspecialchars($statusBadge['text']); ?>
              </span>
            </h1>
            <p class="text-secondary small mb-0">
              Mode : <strong><?php echo htmlspecialchars($report['mode']); ?></strong>
              • Base : <code><?php echo htmlspecialchars($report['database']['name']); ?></code>
              • Vérifié à <code><?php echo htmlspecialchars($report['timestamp']); ?></code>
              en <strong><?php echo $report['duration_ms']; ?> ms</strong>
            </p>
          </div>
          <div class="d-flex gap-3 text-center">
            <div class="px-3 py-2 rounded bg-light">
              <div class="stat-num text-success"><?php echo (int) $report['summary']['ok']; ?></div>
              <div class="small text-secondary">Conformes</div>
            </div>
            <div class="px-3 py-2 rounded bg-light">
              <div class="stat-num text-warning"><?php echo (int) $report['summary']['warnings']; ?></div>
              <div class="small text-secondary">Alertes</div>
            </div>
            <div class="px-3 py-2 rounded bg-light">
              <div class="stat-num text-danger"><?php echo (int) $report['summary']['errors']; ?></div>
              <div class="small text-secondary">Erreurs</div>
            </div>
          </div>
        </div>
      </div>

      <div class="row g-4">
        <!-- Liste des contrôles -->
        <div class="col-lg-6">
          <div class="card h-100">
            <div class="card-header bg-white py-3 fw-semibold">
              <i class="bi bi-shield-check me-1 text-primary"></i> Contrôles de l'environnement et de la configuration
            </div>
            <div class="list-group list-group-flush">
              <?php foreach ($report['checks'] as $check): ?>
                <?php
                  $badge = $check['status'] === 'ok'
                      ? '<span class="badge bg-success-subtle text-success border border-success-subtle"><i class="bi bi-check-lg me-1"></i>OK</span>'
                      : ($check['status'] === 'warn'
                          ? '<span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle"><i class="bi bi-exclamation-triangle me-1"></i>Attention</span>'
                          : '<span class="badge bg-danger-subtle text-danger border border-danger-subtle"><i class="bi bi-x-lg me-1"></i>Erreur</span>');
                ?>
                <div class="list-group-item py-3">
                  <div class="d-flex justify-content-between align-items-start mb-1">
                    <div>
                      <span class="text-secondary small d-block"><?php echo htmlspecialchars($check['category']); ?></span>
                      <strong class="d-block"><?php echo htmlspecialchars($check['label']); ?></strong>
                    </div>
                    <?php echo $badge; ?>
                  </div>
                  <div class="small text-secondary"><?php echo htmlspecialchars($check['message']); ?></div>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>

        <!-- État détaillé des tables MySQL -->
        <div class="col-lg-6">
          <div class="card h-100">
            <div class="card-header bg-white py-3 d-flex justify-content-between align-items-center">
              <span class="fw-semibold"><i class="bi bi-database-check me-1 text-primary"></i> État des tables de la base de données</span>
              <span class="badge text-bg-secondary"><?php echo count($report['database']['tables']); ?> tables</span>
            </div>
            <div class="card-body p-0">
              <?php if (empty($report['database']['tables'])): ?>
                <div class="p-4 text-center text-danger">
                  <i class="bi bi-database-exclamation fs-2 d-block mb-2"></i>
                  Impossible d'inspecter les tables. Vérifiez que MySQL est démarré et lancez <a href="install.php">la page d'installation</a>.
                </div>
              <?php else: ?>
                <div class="table-responsive">
                  <table class="table table-sm table-hover mb-0">
                    <thead class="table-light">
                      <tr>
                        <th>Table</th>
                        <th>Groupe</th>
                        <th class="text-end">Enregistrements</th>
                        <th class="text-center">Statut</th>
                      </tr>
                    </thead>
                    <tbody>
                      <?php foreach ($report['database']['tables'] as $t): ?>
                        <tr>
                          <td>
                            <code><?php echo htmlspecialchars($t['name']); ?></code>
                          </td>
                          <td class="small text-secondary"><?php echo htmlspecialchars($t['group']); ?></td>
                          <td class="text-end fw-semibold">
                            <?php echo number_format($t['rows'], 0, ',', ' '); ?>
                            <?php if ($t['min_seed'] > 0): ?>
                              <span class="text-secondary fw-normal small">/ <?php echo number_format($t['min_seed'], 0, ',', ' '); ?></span>
                            <?php endif; ?>
                          </td>
                          <td class="text-center">
                            <?php if (!$t['exists']): ?>
                              <span class="badge bg-danger">Absente</span>
                            <?php elseif (!$t['seed_ok']): ?>
                              <span class="badge bg-warning text-dark">Seed incomplet</span>
                            <?php else: ?>
                              <span class="badge bg-success">Prête</span>
                            <?php endif; ?>
                          </td>
                        </tr>
                      <?php endforeach; ?>
                    </tbody>
                  </table>
                </div>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    </main>
  </body>
</html>
    <?php
}
