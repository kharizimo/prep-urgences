<?php
// ---------------------------------------------------------------
// CORS — plusieurs origines autorisees
// ---------------------------------------------------------------
//   Les origines autorisees sont listees dans config.ini
//   ([common] allowed_origins[], une par ligne), en plus des motifs
//   internes : localhost/LAN, file:// ("null"), *.digi-maturity.com
//   et la meme origine que l'API. Voir cors.php.
//   On reflechit l'origine exacte qui a fait la demande (avec
//   Vary: Origin). En l'absence d'Origin (curl/postman), aucun
//   en-tete permissif n'est envoye.
require_once __DIR__ . '/cors.php';
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    header('Vary: Origin');
    $allowedOrigin = cors_allowed_origin(
        $origin,
        cors_read_allowed_origins(__DIR__ . '/config.ini'),
        $_SERVER['HTTP_HOST'] ?? ''
    );
    if ($allowedOrigin !== null) {
        header('Access-Control-Allow-Origin: ' . $allowedOrigin);
    }
}
// Si aucune origine envoyée (curl/postman/server-to-server), on ne pose pas
// d'en-tête CORS (ce n'est pas requis et évite un fallback trop large).
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Requested-With');
header('Access-Control-Max-Age: 86400');

// Réponse aux pré-vérifications CORS (requêtes OPTIONS envoyées par le navigateur)
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once("config.php");
require_once("engine.php");
require_once("roles.php");
require_once("auth.php");
require_once("users.php");
require_once("password.php");

header('Content-Type: application/json; charset=utf-8');
// Les réponses de synchronisation ne doivent jamais être servies depuis un
// cache navigateur/proxy : un pull mis en cache renverrait des données périmées.
header('Cache-Control: no-store');

$_c = $_GET['c'] ?? 'home';
$_action = $_GET['action'] ?? '';

// Corps JSON unique, lu une seule fois et transmis aux controleurs :
// un POST peut porter ses parametres dans le corps (usage normal) ou
// dans la chaine de requete (liens, formulaires GET).
$raw = file_get_contents('php://input');
$body = json_decode($raw, true);
if (!is_array($body)) $body = [];
// Donner la priorité au corps JSON pour les champs envoyés explicitement
$body = array_merge($_GET, $body);

$sync = new SyncApi($db);
// Les controleurs d'authentification partagent la meme connexion :
// AuthApi porte le schema `auth_users` et la gestion des sessions,
// les deux autres s'y referent pour l'authentification et l'ecriture
// des mots de passe (une seule definition de la regle).
$auth = new AuthApi($db);
$users = new UsersApi($db, $auth);
$password = new PasswordApi($db, $auth);

try {
    if ($_c === 'sync') {
        switch ($_action) {
            case 'push':
                $result = $sync->push();
                break;
            case 'pull':
                $result = $sync->pull();
                break;
            case 'status':
                $result = $sync->status();
                break;
            default:
                $result = ['ok' => false, 'error' => "action inconnue : {$_action}"];
        }
    } elseif ($_c === 'auth') {
        // Authentification : c'est le serveur qui possede les comptes
        // (`auth_users`) et qui verifie les mots de passe (bcrypt).
        // Aucune table de comptes ne subsiste dans le navigateur.
        switch ($_action) {
            case 'login':
                $result = $auth->login($body);
                break;
            case 'me':
                $result = $auth->me();
                break;
            case 'logout':
                $result = $auth->logout();
                break;
            case 'password':
                $result = $auth->changePassword($body);
                break;
            default:
                $result = ['ok' => false, 'error' => "action inconnue : {$_action}"];
        }
    } elseif ($_c === 'users') {
        // Annuaire des comptes, servi depuis la base en ligne.
        // Chaque route exige un jeton ET la permission adequate
        // (api/roles.php) : l'interface n'est pas une protection.
        switch ($_action) {
            case 'list':
                $result = $users->list($body);
                break;
            case 'create':
                $result = $users->create($body);
                break;
            case 'update':
                $result = $users->update($body);
                break;
            case 'etat':
                $result = $users->setEtat($body);
                break;
            case 'delete':
                $result = $users->delete($body);
                break;
            case 'password':
                $result = $users->resetPassword($body);
                break;
            default:
                $result = ['ok' => false, 'error' => "action inconnue : {$_action}"];
        }
    } elseif ($_c === 'password') {
        // Reinitialisation par OTP : le serveur genere/verifie le code
        // et le jeton, PUIS ecrit lui-meme le nouveau mot de passe
        // (action=apply) — le client ne calcule plus aucun hash.
        switch ($_action) {
            case 'request':
                $result = $password->request($body);
                break;
            case 'verify':
                $result = $password->verify($body);
                break;
            case 'apply':
                $result = $password->apply($body);
                break;
            case 'consume':
                $result = $password->consume($body);
                break;
            default:
                $result = ['ok' => false, 'error' => "action inconnue : {$_action}"];
        }
    } elseif ($_c === 'evaluations') {
        switch ($_action) {
            case 'validated':
                $result = $sync->evaluationsValidated();
                break;
            case 'consolidation':
                $result = $sync->consolidation(filter_var($_GET['detail'] ?? false, FILTER_VALIDATE_BOOL));
                break;
            default:
                $result = ['ok' => false, 'error' => "action inconnue : {$_action}"];
        }
    } elseif ($_c === 'admin') {
        switch ($_action) {
            case 'export':
                $result = $sync->exportAll();
                break;
            case 'export_evaluations':
                $result = $sync->exportEvaluations();
                break;
            case 'purge':
                $result = $sync->purgeAll();
                break;
            case 'purge_evaluations':
                $result = $sync->purgeEvaluations();
                break;
            default:
                $result = ['ok' => false, 'error' => "action inconnue : {$_action}"];
        }
    } else {
        $result = [
            'ok' => true,
            'service' => 'persistance-sync',
            'mode' => $config['common']['launcher'],
            'routes' => [
                'sync/push', 'sync/pull', 'sync/status',
                'evaluations/validated', 'evaluations/consolidation',
                'admin/export', 'admin/export_evaluations', 'admin/purge', 'admin/purge_evaluations',
                'auth/login', 'auth/me', 'auth/logout', 'auth/password',
                'users/list', 'users/create', 'users/update', 'users/etat', 'users/delete', 'users/password',
                'password/request', 'password/verify', 'password/apply', 'password/consume'
            ]
        ];
    }
} catch (Throwable $e) {
    http_response_code(500);
    $result = ['ok' => false, 'error' => $e->getMessage()];
}

echo json_encode($result);