<?php
// ---------------------------------------------------------------
// CORS — acces depuis n'importe quel serveur
// ---------------------------------------------------------------
//   cors_apply() reflechit l'origine de la demande dans
//   Access-Control-Allow-Origin (avec Vary: Origin), et accepte par
//   defaut toutes les origines ([common] allow_any_origin=true dans
//   config.ini). Le preflight OPTIONS est repondu plus bas. Voir
//   cors.php pour le detail et la liste blanche de secours.
require_once __DIR__ . '/cors.php';
cors_apply(
    $_SERVER['HTTP_ORIGIN'] ?? '',
    $_SERVER['HTTP_HOST'] ?? '',
    __DIR__ . '/config.ini'
);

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

$_c = $_GET['c'] ?? 'home';
$_action = $_GET['action'] ?? '';

// Pages autonomes de diagnostic / installation (HTML ou JSON selon la requête).
// On les inclut avant le mode "API JSON" car elles gèrent elles-mêmes leurs
// en-têtes, leur format de réponse et n'exigent pas d'authentification.
if ($_c === 'health') {
    require_once __DIR__ . '/health.php';
    exit;
}
if ($_c === 'install') {
    require_once __DIR__ . '/install.php';
    exit;
}

header('Content-Type: application/json; charset=utf-8');
// Les réponses de synchronisation ne doivent jamais être servies depuis un
// cache navigateur/proxy : un pull mis en cache renverrait des données périmées.
header('Cache-Control: no-store');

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

// Routes de donnees : authentification obligatoire. Le role et la
// province de l'acteur sont ensuite appliques par SyncApi (pull filtre,
// push controle). Les routes d'export/purge restent reservees aux
// profils ayant `remote.view` (Master, Admin).
$serverUser = null;
if (in_array($_c, ['sync', 'evaluations', 'admin'], true)) {
    $guard = $auth->require($_c === 'admin' ? 'remote.view' : null);
    if (!$guard['ok']) {
        http_response_code($guard['code'] === 'unauthenticated' ? 401 : 403);
        echo json_encode($guard);
        exit;
    }
    $serverUser = $guard['user'];
}

try {
    if ($_c === 'sync') {
        switch ($_action) {
            case 'push':
                $result = $sync->push($serverUser);
                break;
            case 'pull':
                $result = $sync->pull($serverUser);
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
                $result = $sync->evaluationsValidated($serverUser);
                break;
            case 'consolidation':
                $result = $sync->consolidation(filter_var($_GET['detail'] ?? false, FILTER_VALIDATE_BOOL), $serverUser);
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