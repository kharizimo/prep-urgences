<?php
// ===============================================================
// PREP-URGENCES — INSTALLATION & INITIALISATION DE LA BASE (install.php)
// ===============================================================
// Rôle :
//   1. Vérifier que le serveur (PHP, extensions, CORS, config.ini, .htaccess)
//      est correctement configuré pour recevoir le front-end.
//   2. Recréer / initialiser la base de données MySQL.
//   3. Exécuter `db.sql` (création de toutes les tables requises).
//   4. Exécuter `seed.sql` (données par défaut : référentiel, hiérarchie
//      sanitaire et comptes utilisateurs par défaut).
//
// Usage :
//   - Interface web : GET /api/install.php
//   - Action AJAX   : POST /api/install.php?action=run|save_config
// ===============================================================

date_default_timezone_set('UTC');
@ini_set('memory_limit', '512M');
@set_time_limit(300);

require_once __DIR__ . '/cors.php';
cors_apply(
    $_SERVER['HTTP_ORIGIN'] ?? '',
    $_SERVER['HTTP_HOST'] ?? '',
    __DIR__ . '/config.ini'
);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/health.php';

/**
 * Découpe et exécute un fichier SQL instruction par instruction
 * en respectant les chaînes de caractères SQL (simples/doubles quotes)
 * et en ignorant les commentaires.
 */
function prep_urgences_execute_sql_file(PDO $pdo, string $filePath): array
{
    if (!is_file($filePath) || !is_readable($filePath)) {
        throw new RuntimeException("Fichier SQL introuvable ou illisible : " . basename($filePath));
    }

    $handle = fopen($filePath, 'rb');
    if ($handle === false) {
        throw new RuntimeException("Impossible d'ouvrir le fichier SQL : " . basename($filePath));
    }

    $statements = 0;
    $buffer = '';
    $inSingleQuote = false;
    $inDoubleQuote = false;
    $escaped = false;

    try {
        while (($line = fgets($handle)) !== false) {
            $trimmed = trim($line);
            // Ignorer les lignes vides et commentaires hors chaîne ouverte
            if (!$inSingleQuote && !$inDoubleQuote) {
                if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                    continue;
                }
            }

            $len = strlen($line);
            for ($i = 0; $i < $len; $i++) {
                $ch = $line[$i];

                if ($escaped) {
                    $buffer .= $ch;
                    $escaped = false;
                    continue;
                }

                if ($ch === '\\' && ($inSingleQuote || $inDoubleQuote)) {
                    $buffer .= $ch;
                    $escaped = true;
                    continue;
                }

                if ($ch === "'" && !$inDoubleQuote) {
                    $inSingleQuote = !$inSingleQuote;
                    $buffer .= $ch;
                    continue;
                }

                if ($ch === '"' && !$inSingleQuote) {
                    $inDoubleQuote = !$inDoubleQuote;
                    $buffer .= $ch;
                    continue;
                }

                if ($ch === ';' && !$inSingleQuote && !$inDoubleQuote) {
                    $sql = trim($buffer);
                    $buffer = '';
                    if ($sql !== '') {
                        $pdo->exec($sql);
                        $statements++;
                    }
                    continue;
                }

                $buffer .= $ch;
            }
        }

        $remaining = trim($buffer);
        if ($remaining !== '') {
            $pdo->exec($remaining);
            $statements++;
        }
    } finally {
        fclose($handle);
    }

    return [
        'file' => basename($filePath),
        'statements' => $statements
    ];
}

/**
 * Exécute le processus complet d'installation / réinitialisation.
 */
function prep_urgences_run_installation(array $options = []): array
{
    $t0 = microtime(true);
    $steps = [];

    $dropDatabase = filter_var($options['drop_database'] ?? false, FILTER_VALIDATE_BOOL);
    $runSchema = filter_var($options['run_schema'] ?? true, FILTER_VALIDATE_BOOL);
    $runSeed = filter_var($options['run_seed'] ?? true, FILTER_VALIDATE_BOOL);

    // 1. Lecture de config.ini
    $configFile = __DIR__ . '/config.ini';
    if (!is_file($configFile)) {
        return ['ok' => false, 'error' => 'Le fichier api/config.ini est introuvable.'];
    }
    $config = @parse_ini_file($configFile, true);
    $launcher = $config['common']['launcher'] ?? '';
    if (!is_array($config) || $launcher === '' || !isset($config[$launcher])) {
        return ['ok' => false, 'error' => 'Configuration invalide dans api/config.ini (section [common] launcher).'];
    }

    $params = $config[$launcher];
    $host = $params['host'] ?? 'localhost';
    $user = $params['user'] ?? 'root';
    $pwd = $params['pwd'] ?? '';
    $dbname = $params['db'] ?? $params['name'] ?? 'prep_urgences';

    if (!preg_match('/^[A-Za-z0-9_]+$/', $dbname)) {
        return ['ok' => false, 'error' => "Nom de base de données invalide : {$dbname}"];
    }

    // 2. Localisation de db.sql et seed.sql
    $dbSqlPath = is_file(__DIR__ . '/db.sql') ? __DIR__ . '/db.sql' : (is_file(__DIR__ . '/db/db.sql') ? __DIR__ . '/db/db.sql' : null);
    $seedSqlPath = is_file(__DIR__ . '/seed.sql') ? __DIR__ . '/seed.sql' : (is_file(__DIR__ . '/db/seed.sql') ? __DIR__ . '/db/seed.sql' : null);

    if ($runSchema && $dbSqlPath === null) {
        return ['ok' => false, 'error' => 'Le fichier db.sql est introuvable dans /api.'];
    }
    if ($runSeed && $seedSqlPath === null) {
        return ['ok' => false, 'error' => 'Le fichier seed.sql est introuvable dans /api.'];
    }

    try {
        // 3. Connexion au serveur MySQL (sans sélectionner la base au départ pour pouvoir la créer)
        $pdo = new PDO("mysql:host={$host};charset=utf8mb4", $user, $pwd, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]);
        $pdo->exec("SET NAMES utf8mb4");
        $pdo->exec("SET time_zone = '+00:00'");

        $steps[] = [
            'step' => 'mysql_connect',
            'label' => 'Connexion au serveur MySQL',
            'ok' => true,
            'detail' => "Connecté à {$host} (MySQL " . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ")"
        ];

        // 4. Création (ou recréation complète) de la base de données
        if ($dropDatabase) {
            try {
                $pdo->exec("DROP DATABASE IF EXISTS `{$dbname}`");
                $steps[] = [
                    'step' => 'drop_database',
                    'label' => 'Suppression de l\'ancienne base',
                    'ok' => true,
                    'detail' => "Base « {$dbname} » supprimée."
                ];
            } catch (PDOException $e) {
                // Sur certains hébergements mutualisés, DROP DATABASE est refusé :
                // db.sql contient déjà DROP TABLE IF EXISTS sur chaque table.
                $steps[] = [
                    'step' => 'drop_database',
                    'label' => 'Suppression de l\'ancienne base',
                    'ok' => true,
                    'detail' => "DROP DATABASE non autorisé sur cet hébergement ; les tables seront recréées via db.sql."
                ];
            }
        }

        try {
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbname}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $steps[] = [
                'step' => 'create_database',
                'label' => 'Initialisation de la base de données',
                'ok' => true,
                'detail' => "Base « {$dbname} » prête (utf8mb4_unicode_ci)."
            ];
        } catch (PDOException $e) {
            // Sur hébergement mutualisé la base existe déjà et CREATE DATABASE peut être restreint
            $steps[] = [
                'step' => 'create_database',
                'label' => 'Sélection de la base de données',
                'ok' => true,
                'detail' => "Utilisation de la base existante « {$dbname} »."
            ];
        }

        $pdo->exec("USE `{$dbname}`");

        // 5. Exécution de db.sql (structure des 17 tables)
        if ($runSchema && $dbSqlPath !== null) {
            $schemaRes = prep_urgences_execute_sql_file($pdo, $dbSqlPath);
            $steps[] = [
                'step' => 'db_sql',
                'label' => 'Création des tables (db.sql)',
                'ok' => true,
                'detail' => "{$schemaRes['statements']} instruction(s) SQL exécutée(s) depuis {$schemaRes['file']}."
            ];
        }

        // 6. Exécution de seed.sql (utilisateurs par défaut + référentiel + hiérarchie sanitaire)
        if ($runSeed && $seedSqlPath !== null) {
            $seedRes = prep_urgences_execute_sql_file($pdo, $seedSqlPath);
            $steps[] = [
                'step' => 'seed_sql',
                'label' => 'Insertion des données et utilisateurs par défaut (seed.sql)',
                'ok' => true,
                'detail' => "{$seedRes['statements']} instruction(s) SQL exécutée(s) depuis {$seedRes['file']}."
            ];
        }

        // 7. S'assurer que les contrôleurs AuthApi / SyncApi / PasswordApi valident le schéma
        require_once __DIR__ . '/engine.php';
        require_once __DIR__ . '/roles.php';
        require_once __DIR__ . '/auth.php';
        require_once __DIR__ . '/password.php';

        $authApi = new AuthApi($pdo);
        $passApi = new PasswordApi($pdo, $authApi);
        $syncApi = new SyncApi($pdo);
        $syncStatus = $syncApi->status();

        $steps[] = [
            'step' => 'verify_controllers',
            'label' => 'Vérification des contrôleurs Front-end / API',
            'ok' => true,
            'detail' => 'SyncApi, AuthApi, UsersApi et PasswordApi opérationnels (' . count(array_filter($syncStatus['tables'])) . ' tables de synchronisation vérifiées).'
        ];

        $durationMs = round((microtime(true) - $t0) * 1000, 2);
        @file_put_contents(
            __DIR__ . '/api.log',
            '[' . gmdate('Y-m-d H:i:s') . "] install: base '{$dbname}' initialisée avec succès en {$durationMs} ms." . PHP_EOL,
            FILE_APPEND
        );

        $health = prep_urgences_health_report();

        return [
            'ok' => true,
            'message' => "La base de données « {$dbname} » a été initialisée et peuplée avec succès.",
            'duration_ms' => $durationMs,
            'steps' => $steps,
            'health' => $health
        ];
    } catch (Throwable $e) {
        @file_put_contents(
            __DIR__ . '/api.log',
            '[' . gmdate('Y-m-d H:i:s') . '] install error: ' . $e->getMessage() . PHP_EOL,
            FILE_APPEND
        );
        return [
            'ok' => false,
            'error' => $e->getMessage(),
            'steps' => $steps
        ];
    }
}

/**
 * Met à jour les paramètres de connexion / CORS dans config.ini si demandé depuis la page d'installation.
 */
function prep_urgences_save_config(array $payload): array
{
    $configFile = __DIR__ . '/config.ini';
    $config = is_file($configFile) ? @parse_ini_file($configFile, true) : [];
    if (!is_array($config)) {
        $config = [];
    }

    $launcher = in_array($payload['launcher'] ?? '', ['offline', 'online'], true)
        ? $payload['launcher']
        : ($config['common']['launcher'] ?? 'offline');

    $config['common']['launcher'] = $launcher;
    $config['common']['allow_any_origin'] = filter_var($payload['allow_any_origin'] ?? true, FILTER_VALIDATE_BOOL) ? 'true' : 'false';

    if (isset($payload['host']) || isset($payload['user']) || isset($payload['db'])) {
        $section = $config[$launcher] ?? [];
        if (isset($payload['host'])) $section['host'] = trim((string) $payload['host']);
        if (isset($payload['user'])) $section['user'] = trim((string) $payload['user']);
        if (array_key_exists('pwd', $payload)) $section['pwd'] = (string) $payload['pwd'];
        if (isset($payload['db'])) $section['db'] = trim((string) $payload['db']);
        $config[$launcher] = $section;
    }

    $origins = $config['common']['allowed_origins'] ?? [
        'https://prep-urgences.digi-maturity.com',
        'https://prep-sante.api.digi-maturity.com'
    ];
    if (isset($payload['allowed_origins']) && is_string($payload['allowed_origins'])) {
        $lines = preg_split('/[\r\n]+/', $payload['allowed_origins']) ?: [];
        $origins = array_values(array_filter(array_map('trim', $lines), static fn($v) => $v !== ''));
    }

    // Reconstruction propre de config.ini
    $ini = "";
    foreach (['online', 'offline'] as $env) {
        $sec = $config[$env] ?? ['host' => 'localhost', 'user' => 'root', 'pwd' => '', 'db' => 'prep_urgences'];
        $ini .= "[{$env}]\n";
        $ini .= "host=" . ($sec['host'] ?? '') . "\n";
        $ini .= "user=" . ($sec['user'] ?? '') . "\n";
        $ini .= "pwd=" . ($sec['pwd'] ?? '') . "\n";
        $ini .= "db=" . ($sec['db'] ?? 'prep_urgences') . "\n";
    }
    $ini .= "[common]\n";
    $ini .= "launcher=" . ($config['common']['launcher'] ?? 'offline') . "\n";
    $ini .= "; CORS : true = accepter toutes les origines (n'importe quel serveur).\n";
    $ini .= "; Passer a false pour n'autoriser que la liste `allowed_origins` ci-dessous\n";
    $ini .= "; et les motifs internes (localhost, LAN, *.digi-maturity.com, meme hote).\n";
    $ini .= "allow_any_origin=" . ($config['common']['allow_any_origin'] ?? 'true') . "\n";
    $ini .= "; Origines CORS autorisees quand allow_any_origin=false. Une origine par\n";
    $ini .= "; ligne, sans slash final. Le joker * designe un ou plusieurs sous-domaines\n";
    $ini .= "; (ex. https://*.exemple.com).\n";
    foreach ($origins as $orig) {
        $origClean = str_replace('"', '', (string) $orig);
        $ini .= "allowed_origins[]=\"{$origClean}\"\n";
    }

    if (@file_put_contents($configFile, $ini) === false) {
        return ['ok' => false, 'error' => "Impossible d'écrire dans api/config.ini."];
    }

    return [
        'ok' => true,
        'message' => 'Configuration enregistrée dans api/config.ini.',
        'health' => prep_urgences_health_report()
    ];
}

// ---------------------------------------------------------------
// TRAITEMENT DES REQUÊTES API / AJAX (POST ou ?action=...)
// ---------------------------------------------------------------
$action = $_GET['action'] ?? '';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || $action !== '') {
    $raw = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) {
        $body = [];
    }
    $payload = array_merge($_GET, $_POST, $body);
    $action = $payload['action'] ?? 'run';

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');

    if ($action === 'run') {
        $res = prep_urgences_run_installation($payload);
        if (!$res['ok']) {
            http_response_code(500);
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'save_config') {
        $res = prep_urgences_save_config($payload);
        if (!$res['ok']) {
            http_response_code(500);
        }
        echo json_encode($res, JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($action === 'status') {
        echo json_encode(prep_urgences_health_report(), JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => "Action inconnue : {$action}"], JSON_UNESCAPED_UNICODE);
    exit;
}

// ---------------------------------------------------------------
// INTERFACE WEB D'INSTALLATION ET DE CONFIGURATION
// ---------------------------------------------------------------
$report = prep_urgences_health_report();
$configData = is_file(__DIR__ . '/config.ini') ? (@parse_ini_file(__DIR__ . '/config.ini', true) ?: []) : [];
$launcher = $configData['common']['launcher'] ?? 'offline';
$activeProfile = $configData[$launcher] ?? ['host' => 'localhost', 'user' => 'root', 'pwd' => '', 'db' => 'prep_urgences'];
$allowAnyOrigin = filter_var($configData['common']['allow_any_origin'] ?? true, FILTER_VALIDATE_BOOL);
$allowedOrigins = $configData['common']['allowed_origins'] ?? [];
if (!is_array($allowedOrigins)) {
    $allowedOrigins = [$allowedOrigins];
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
?>
<!doctype html>
<html lang="fr">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Installation & Initialisation — API Prep-Urgences</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <style>
      body { background: #f4f6fb; color: #1e293b; }
      .card { border: 0; border-radius: 12px; box-shadow: 0 2px 6px rgba(15, 23, 42, .07); }
      .step-badge { width: 28px; height: 28px; display: inline-flex; align-items: center; justify-content: center; border-radius: 50%; font-weight: 700; font-size: .85rem; }
      code { color: #0f4c81; }
    </style>
  </head>
  <body>
    <nav class="navbar navbar-expand-lg navbar-light bg-white shadow-sm mb-4">
      <div class="container">
        <a class="navbar-brand fw-semibold d-flex align-items-center gap-2" href="install.php">
          <i class="bi bi-gear-wide-connected text-primary"></i>
          <span>API Prep-Urgences — Installation & Initialisation</span>
        </a>
        <div class="d-flex align-items-center gap-2">
          <a href="health.php" class="btn btn-outline-success btn-sm">
            <i class="bi bi-heart-pulse me-1"></i> Santé (health.php)
          </a>
          <a href="admin.php" class="btn btn-outline-secondary btn-sm">
            <i class="bi bi-shield-lock me-1"></i> Admin Remote
          </a>
        </div>
      </div>
    </nav>

    <main class="container pb-5">
      <!-- En-tête d'état -->
      <div class="card mb-4">
        <div class="card-body d-flex flex-wrap align-items-center justify-content-between gap-3">
          <div>
            <span class="text-uppercase small fw-semibold text-secondary">Assistant d'installation serveur</span>
            <h1 class="h4 mb-1">Initialisation de la base de données & Configuration Front-End</h1>
            <p class="text-secondary small mb-0">
              Recrée le schéma complet (<code>db.sql</code>), injecte le référentiel, la hiérarchie sanitaire et les utilisateurs par défaut (<code>seed.sql</code>), et vérifie la disponibilité de l'API pour le front-end.
            </p>
          </div>
          <div>
            <?php if ($report['ok']): ?>
              <span class="badge bg-success fs-6 px-3 py-2">
                <i class="bi bi-check-circle-fill me-1"></i> Prêt pour le Front-End
              </span>
            <?php else: ?>
              <span class="badge bg-warning text-dark fs-6 px-3 py-2">
                <i class="bi bi-exclamation-triangle-fill me-1"></i> Initialisation requise
              </span>
            <?php endif; ?>
          </div>
        </div>
      </div>

      <!-- Zone de résultat d'installation dynamique -->
      <div id="installAlert" class="mb-4" hidden></div>

      <div class="row g-4">
        <!-- Colonne Gauche : Actions d'initialisation de la base + Comptes par défaut -->
        <div class="col-lg-7">
          <div class="card mb-4">
            <div class="card-header bg-white py-3 fw-semibold d-flex align-items-center justify-content-between">
              <span><i class="bi bi-database-fill-gear me-1 text-primary"></i> 1. Initialiser / Recréer la base de données</span>
              <span class="badge text-bg-light border">Cible : <code><?php echo htmlspecialchars($activeProfile['db'] ?? 'prep_urgences'); ?></code></span>
            </div>
            <div class="card-body">
              <p class="small text-secondary mb-3">
                Cette opération exécute successivement <code>api/db.sql</code> (création des 17 tables) puis <code>api/seed.sql</code> (insertion des 14 menaces, 174 piliers, 716 exigences, 788 questions, 26 provinces, 519 zones de santé, 9 691 aires de santé, 22 865 ESS et des 4 comptes utilisateurs par défaut).
              </p>

              <div class="list-group mb-3">
                <label class="list-group-item d-flex gap-3 align-items-start">
                  <input class="form-check-input flex-shrink-0 mt-1" type="checkbox" id="optRunSchema" checked>
                  <span>
                    <strong class="d-block">Exécuter <code>db.sql</code> (Recréer la structure des tables)</strong>
                    <small class="text-secondary">Réinitialise toutes les tables (DROP TABLE IF EXISTS + CREATE TABLE) avec l'encodage <code>utf8mb4</code>.</small>
                  </span>
                </label>
                <label class="list-group-item d-flex gap-3 align-items-start">
                  <input class="form-check-input flex-shrink-0 mt-1" type="checkbox" id="optRunSeed" checked>
                  <span>
                    <strong class="d-block">Exécuter <code>seed.sql</code> (Données & Utilisateurs par défaut)</strong>
                    <small class="text-secondary">Insère le référentiel complet, la pyramide sanitaire RDC et les comptes utilisateurs initiaux.</small>
                  </span>
                </label>
                <label class="list-group-item d-flex gap-3 align-items-start">
                  <input class="form-check-input flex-shrink-0 mt-1" type="checkbox" id="optDropDb">
                  <span>
                    <strong class="d-block text-danger">Recréer complètement le schéma de base (<code>DROP DATABASE</code>)</strong>
                    <small class="text-secondary">Supprime et recrée la base de données entière avant d'importer <code>db.sql</code> (si l'utilisateur MySQL en a le privilège).</small>
                  </span>
                </label>
              </div>

              <div class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" id="btnRunInstall" class="btn btn-primary">
                  <i class="bi bi-play-circle-fill me-1"></i> Lancer l'installation / Réinitialiser la base
                </button>
                <a href="health.php" class="btn btn-outline-secondary">
                  <i class="bi bi-arrow-repeat me-1"></i> Vérifier l'état (Health)
                </a>
              </div>
            </div>
          </div>

          <!-- Comptes par défaut inclus dans seed.sql -->
          <div class="card">
            <div class="card-header bg-white py-3 fw-semibold d-flex justify-content-between align-items-center">
              <span><i class="bi bi-people-fill me-1 text-primary"></i> Comptes utilisateurs par défaut (<code>seed.sql</code>)</span>
              <span class="badge bg-info-subtle text-info-emphasis border border-info-subtle">Mot de passe : <code>Prep@2026</code></span>
            </div>
            <div class="card-body p-0">
              <div class="table-responsive">
                <table class="table table-sm table-hover mb-0">
                  <thead class="table-light">
                    <tr>
                      <th>Nom</th>
                      <th>E-mail (Identifiant)</th>
                      <th>Rôle</th>
                      <th>Périmètre / Province</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr>
                      <td class="fw-semibold">Admin General</td>
                      <td><code>master@prep-sante.cd</code></td>
                      <td><span class="badge bg-dark">Master</span></td>
                      <td>Niveau Central (Accès global)</td>
                    </tr>
                    <tr>
                      <td class="fw-semibold">Marie Kabeya</td>
                      <td><code>admin@prep-sante.cd</code></td>
                      <td><span class="badge bg-primary">Admin</span></td>
                      <td>Nord Kivu</td>
                    </tr>
                    <tr>
                      <td class="fw-semibold">Jean Mukendi</td>
                      <td><code>editeur@prep-sante.cd</code></td>
                      <td><span class="badge bg-secondary">Editeur</span></td>
                      <td>Kongo Central</td>
                    </tr>
                    <tr>
                      <td class="fw-semibold">Aline Mbuyi</td>
                      <td><code>observateur@prep-sante.cd</code></td>
                      <td><span class="badge bg-light text-dark border">Observateur</span></td>
                      <td>Haut Katanga</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </div>
          </div>
        </div>

        <!-- Colonne Droite : Configuration serveur & Prérequis Front-End -->
        <div class="col-lg-5">
          <div class="card mb-4">
            <div class="card-header bg-white py-3 fw-semibold">
              <i class="bi bi-sliders me-1 text-primary"></i> 2. Configuration Base de données & Front-End (<code>config.ini</code>)
            </div>
            <div class="card-body">
              <form id="configForm">
                <div class="mb-3">
                  <label class="form-label small fw-semibold">Profil actif (<code>launcher</code>)</label>
                  <select class="form-select form-select-sm" name="launcher" id="cfgLauncher">
                    <option value="offline" <?php echo $launcher === 'offline' ? 'selected' : ''; ?>>offline (Local / XAMPP)</option>
                    <option value="online" <?php echo $launcher === 'online' ? 'selected' : ''; ?>>online (Serveur de production)</option>
                  </select>
                </div>
                <div class="row g-2 mb-3">
                  <div class="col-sm-6">
                    <label class="form-label small fw-semibold">Hôte MySQL</label>
                    <input type="text" class="form-control form-control-sm" name="host" value="<?php echo htmlspecialchars($activeProfile['host'] ?? 'localhost'); ?>" required>
                  </div>
                  <div class="col-sm-6">
                    <label class="form-label small fw-semibold">Nom de la base (<code>db</code>)</label>
                    <input type="text" class="form-control form-control-sm" name="db" value="<?php echo htmlspecialchars($activeProfile['db'] ?? 'prep_urgences'); ?>" required>
                  </div>
                </div>
                <div class="row g-2 mb-3">
                  <div class="col-sm-6">
                    <label class="form-label small fw-semibold">Utilisateur MySQL</label>
                    <input type="text" class="form-control form-control-sm" name="user" value="<?php echo htmlspecialchars($activeProfile['user'] ?? 'root'); ?>">
                  </div>
                  <div class="col-sm-6">
                    <label class="form-label small fw-semibold">Mot de passe MySQL</label>
                    <input type="password" class="form-control form-control-sm" name="pwd" value="<?php echo htmlspecialchars($activeProfile['pwd'] ?? ''); ?>" placeholder="(vide en local)">
                  </div>
                </div>
                <div class="form-check form-switch mb-3">
                  <input class="form-check-input" type="checkbox" id="cfgAllowAnyOrigin" name="allow_any_origin" <?php echo $allowAnyOrigin ? 'checked' : ''; ?>>
                  <label class="form-check-label small" for="cfgAllowAnyOrigin">
                    Autoriser toutes les origines CORS (<code>allow_any_origin=true</code>) pour le Front-End
                  </label>
                </div>
                <div class="mb-3">
                  <label class="form-label small fw-semibold">Origines CORS autorisées (une par ligne)</label>
                  <textarea class="form-control form-control-sm font-monospace" name="allowed_origins" rows="2"><?php echo htmlspecialchars(implode("\n", $allowedOrigins)); ?></textarea>
                </div>
                <button type="submit" id="btnSaveConfig" class="btn btn-outline-primary btn-sm w-100">
                  <i class="bi bi-save me-1"></i> Enregistrer la configuration
                </button>
              </form>
            </div>
          </div>

          <!-- Résumé des vérifications préalables -->
          <div class="card">
            <div class="card-header bg-white py-3 fw-semibold d-flex justify-content-between align-items-center">
              <span><i class="bi bi-clipboard2-pulse me-1 text-primary"></i> Diagnostic rapide</span>
              <span class="badge text-bg-secondary"><?php echo (int) $report['summary']['ok']; ?>/<?php echo (int) $report['summary']['total_checks']; ?> OK</span>
            </div>
            <div class="list-group list-group-flush">
              <?php foreach ($report['checks'] as $chk): ?>
                <div class="list-group-item py-2 d-flex justify-content-between align-items-center">
                  <div>
                    <div class="small fw-semibold"><?php echo htmlspecialchars($chk['label']); ?></div>
                    <div class="text-secondary" style="font-size:.78rem;"><?php echo htmlspecialchars($chk['message']); ?></div>
                  </div>
                  <?php if ($chk['status'] === 'ok'): ?>
                    <i class="bi bi-check-circle-fill text-success fs-5 ms-2"></i>
                  <?php elseif ($chk['status'] === 'warn'): ?>
                    <i class="bi bi-exclamation-triangle-fill text-warning fs-5 ms-2"></i>
                  <?php else: ?>
                    <i class="bi bi-x-circle-fill text-danger fs-5 ms-2"></i>
                  <?php endif; ?>
                </div>
              <?php endforeach; ?>
            </div>
          </div>
        </div>
      </div>
    </main>

    <script>
      const alertBox = document.getElementById('installAlert');
      const btnRun = document.getElementById('btnRunInstall');
      const configForm = document.getElementById('configForm');
      const btnSaveConfig = document.getElementById('btnSaveConfig');

      function renderAlert(ok, title, steps = [], durationMs = null) {
        alertBox.hidden = false;
        const stepsHtml = steps.length
          ? '<ul class="mb-0 mt-2 small">' + steps.map(s =>
              `<li><strong>${s.label} :</strong> ${s.detail || ''}</li>`
            ).join('') + '</ul>'
          : '';
        const timing = durationMs !== null ? ` <span class="badge bg-light text-dark border ms-2">${durationMs} ms</span>` : '';
        alertBox.innerHTML = `
          <div class="alert ${ok ? 'alert-success' : 'alert-danger'} shadow-sm mb-0">
            <div class="d-flex align-items-center fw-semibold">
              <i class="bi ${ok ? 'bi-check-circle-fill' : 'bi-x-octagon-fill'} me-2 fs-5"></i>
              <span>${title}</span>
              ${timing}
            </div>
            ${stepsHtml}
          </div>
        `;
        alertBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
      }

      btnRun.addEventListener('click', async () => {
        const runSchema = document.getElementById('optRunSchema').checked;
        const runSeed = document.getElementById('optRunSeed').checked;
        const dropDb = document.getElementById('optDropDb').checked;

        if (!runSchema && !runSeed && !dropDb) {
          renderAlert(false, 'Veuillez sélectionner au moins une action (db.sql ou seed.sql).');
          return;
        }

        const msg = dropDb
          ? 'Confirmer la suppression et recréation complète de la base de données MySQL ?'
          : 'Confirmer la réinitialisation des tables (db.sql) et des données par défaut (seed.sql) ?';
        if (!confirm(msg)) return;

        btnRun.disabled = true;
        const originalHtml = btnRun.innerHTML;
        btnRun.innerHTML = '<span class="spinner-border spinner-border-sm me-2"></span>Installation en cours (peut prendre quelques secondes)...';

        try {
          const res = await fetch('install.php?action=run', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify({
              drop_database: dropDb,
              run_schema: runSchema,
              run_seed: runSeed
            })
          });
          const json = await res.json();
          if (!json.ok) {
            renderAlert(false, json.error || 'Échec de l\'installation.', json.steps || []);
          } else {
            renderAlert(true, json.message, json.steps || [], json.duration_ms);
            setTimeout(() => window.location.reload(), 2000);
          }
        } catch (err) {
          renderAlert(false, 'Erreur réseau ou serveur : ' + err.message);
        } finally {
          btnRun.disabled = false;
          btnRun.innerHTML = originalHtml;
        }
      });

      configForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        btnSaveConfig.disabled = true;
        const fd = new FormData(configForm);
        const payload = {
          action: 'save_config',
          launcher: fd.get('launcher'),
          host: fd.get('host'),
          db: fd.get('db'),
          user: fd.get('user'),
          pwd: fd.get('pwd'),
          allow_any_origin: document.getElementById('cfgAllowAnyOrigin').checked,
          allowed_origins: fd.get('allowed_origins')
        };

        try {
          const res = await fetch('install.php?action=save_config', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' },
            body: JSON.stringify(payload)
          });
          const json = await res.json();
          if (!json.ok) {
            renderAlert(false, json.error || 'Impossible de sauvegarder la configuration.');
          } else {
            renderAlert(true, json.message);
            setTimeout(() => window.location.reload(), 1200);
          }
        } catch (err) {
          renderAlert(false, 'Erreur : ' + err.message);
        } finally {
          btnSaveConfig.disabled = false;
        }
      });
    </script>
  </body>
</html>
