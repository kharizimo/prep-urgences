<?php
// ---------------------------------------------------------------
// CORS — origines autorisees (plusieurs domaines)
// ---------------------------------------------------------------
//   Une origine est autorisee si elle correspond :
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
function cors_allowed_origin(string $origin, array $allowedOrigins, string $host): ?string
{
    if ($origin === '') return null;
    $origin = rtrim($origin, '/');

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
