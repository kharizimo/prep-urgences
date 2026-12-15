<?php
// ---------------------------------------------------------------
// CORS — acces depuis n'importe quel serveur
// ---------------------------------------------------------------
//   Comportement par defaut : toute origine est acceptee. L'origine
//   recue est refletee telle quelle dans Access-Control-Allow-Origin
//   (avec Vary: Origin), ce qui fonctionne aussi pour les requetes
//   envoyees avec credentials, contrairement au joker "*".
//
//   Le reglage se fait dans [common] de config.ini :
//     allow_any_origin=true   -> toute origine (defaut recommande ici)
//     allow_any_origin=false  -> liste blanche ci-dessous uniquement
//
//   Si le mode permissif est desactive, une origine est autorisee si
//   elle correspond :
//     - a la liste `allowed_origins` de config.ini (une origine par
//       ligne). Le joker `*` designe un ou plusieurs sous-domaines,
//       ex. https://*.exemple.com ;
//     - aux motifs internes : localhost / 127.0.0.1 / [::1] (tous
//       ports), "null" (page ouverte en file://), adresses LAN
//       privees, *.digi-maturity.com, et la meme origine que l'API.
//   La fonction renvoie l'origine exacte a refleter dans
//   Access-Control-Allow-Origin, ou null si elle est refusee.
// ---------------------------------------------------------------

// Lit la liste `allowed_origins` de la section [common] de config.ini.
function cors_read_allowed_origins(string $configFile): array
{
    if (!is_file($configFile)) return [];

    $config = @parse_ini_file($configFile, true);
    if (!is_array($config)) return [];

    $origins = $config['common']['allowed_origins'] ?? [];
    if (!is_array($origins)) $origins = [$origins];

    $out = [];
    foreach ($origins as $origin) {
        $origin = rtrim(trim((string) $origin), '/');
        if ($origin !== '') $out[] = $origin;
    }
    return $out;
}

// Indique si toutes les origines sont acceptees ([common] allow_any_origin).
function cors_read_allow_any_origin(string $configFile): bool
{
    if (!is_file($configFile)) return false;

    $config = @parse_ini_file($configFile, true);
    if (!is_array($config)) return false;

    $value = $config['common']['allow_any_origin'] ?? false;
    if (is_array($value)) return false;

    return filter_var($value, FILTER_VALIDATE_BOOL);
}

// Compare une origine a une entree de la liste (exacte ou avec joker).
function cors_origin_matches(string $origin, string $allowed): bool
{
    if ($allowed === '*') return true;
    if (strpos($allowed, '*') === false) return $origin === $allowed;

    $pattern = preg_quote($allowed, '#');
    // "*.domaine" : zero ou plusieurs sous-domaines (le point qui suit
    // le joker est absorbe par le motif).
    $pattern = str_replace('\*\.', '([^.]+\.)*', $pattern);
    // Joker restant (ex. "https://domaine.*") : un seul label.
    $pattern = str_replace('\*', '[^.]+', $pattern);

    $hasPort = (bool) preg_match('#:\d+$#', $allowed);
    $suffix = $hasPort ? '' : '(?::\d+)?';
    return (bool) preg_match('#^' . $pattern . $suffix . '$#i', $origin);
}

// Renvoie l'origine a autoriser, ou null si elle est refusee.
function cors_allowed_origin(string $origin, array $allowedOrigins, string $host, bool $allowAny = false): ?string
{
    // Une origine ne peut pas contenir de saut de ligne : on refuse
    // toute valeur douteuse avant de la refleter dans un en-tete.
    if ($origin === '' || preg_match('/[\r\n]/', $origin)) return null;
    $origin = rtrim($origin, '/');

    // Mode permissif : toute origine est acceptee telle quelle.
    if ($allowAny) return $origin;

    // Page ouverte en file:// : le navigateur envoie "null".
    if ($origin === 'null') return 'null';

    // Liste configurable (plusieurs domaines, jokers acceptes).
    foreach ($allowedOrigins as $allowed) {
        if (cors_origin_matches($origin, $allowed)) return $origin;
    }

    // Motifs internes.
    $host = preg_replace('#:\d+$#', '', $host);
    $isLocal = preg_match('#^https?://(localhost|127\.0\.0\.1|\[::1\])(:\d+)?$#i', $origin);
    $isLan = preg_match('#^https?://(10\.\d+\.\d+\.\d+|192\.168\.\d+\.\d+|172\.(1[6-9]|2\d|3[01])\.\d+\.\d+)(:\d+)?$#', $origin);
    $isProd = preg_match('#^https?://([a-z0-9-]+\.)*digi-maturity\.com(:\d+)?$#i', $origin);
    $isSameHost = $host !== '' && preg_match('#^https?://' . preg_quote($host, '#') . '(:\d+)?$#i', $origin);

    return ($isLocal || $isLan || $isProd || $isSameHost) ? $origin : null;
}

// Pose tous les en-tetes CORS de la reponse (y compris le preflight).
// A appeler avant toute sortie, puis repondre 204 aux requetes OPTIONS.
function cors_apply(string $origin, string $host, string $configFile): void
{
    // La reponse depend de l'origine refletee : indispensable pour que
    // les caches (navigateur/proxy) ne servent pas la mauvaise valeur.
    header('Vary: Origin');

    if ($origin !== '') {
        $allowedOrigin = cors_allowed_origin(
            $origin,
            cors_read_allowed_origins($configFile),
            $host,
            cors_read_allow_any_origin($configFile)
        );
        if ($allowedOrigin !== null) {
            header('Access-Control-Allow-Origin: ' . $allowedOrigin);
            // Refleter une origine precise (et non "*") permet aux
            // clients qui envoient des credentials de lire la reponse.
            header('Access-Control-Allow-Credentials: true');
        }
    } else {
        // Aucune origine envoyee (curl, Postman, serveur a serveur) :
        // aucune restriction CORS ne s'applique, on reste permissif.
        header('Access-Control-Allow-Origin: *');
    }

    // Preflight : refleter la methode et les en-tetes demandes par le
    // client, afin de ne jamais bloquer un verbe ou un en-tete metier
    // supplementaire. Les valeurs sont nettoyees avant d'etre renvoyees.
    $requestMethod = (string) ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '');
    if ($requestMethod !== '') {
        $requestMethod = preg_replace('/[^A-Za-z]/', '', $requestMethod);
        if ($requestMethod !== '') {
            header('Access-Control-Allow-Methods: ' . $requestMethod);
        }
    } else {
        header('Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS');
    }

    $requestHeaders = (string) ($_SERVER['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? '');
    $requestHeaders = str_replace(["\r", "\n"], '', $requestHeaders);
    if ($requestHeaders !== '') {
        header('Access-Control-Allow-Headers: ' . $requestHeaders);
    } else {
        header('Access-Control-Allow-Headers: Content-Type, Accept, Authorization, X-Requested-With, X-Auth-Token, X-CSRF-Token');
    }

    // En-tetes de reponse lisibles cote JavaScript.
    header('Access-Control-Expose-Headers: Content-Type, Content-Length, Authorization');
    // Mise en cache du preflight pendant 24 h.
    header('Access-Control-Max-Age: 86400');
}
