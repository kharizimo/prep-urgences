<?php
// Toutes les dates de creation/modification sont exprimees en GMT :
// on force PHP sur UTC, puis la session MySQL sur +00:00 (voir plus bas).
date_default_timezone_set('UTC');

$config=parse_ini_file(__DIR__ . '/config.ini',true);

$launcher=$config['common']['launcher'];
$params=$config[$launcher];

// Le nom de la base est lu via "db" (convention DB), avec repli sur "name".
$dbname=$params['db'] ?? $params['name'] ?? 'prep_urgences';

// connexion 
try{
    $db=new PDO("mysql:host={$params['host']};dbname={$dbname};charset=utf8mb4",$params['user'] ?? '',$params['pwd'] ?? '');
    $db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
    // La base et les tables sont en utf8mb4 ; sans `set names utf8mb4`, PDO
    // reste sur le latin1 par défaut : accents mojibakés, valeurs JSON
    // reçues « double-encodées » (Ã© au lieu de é) et json_encode échoue
    // silencieusement (réponses 200 VIDEES).
    $db->exec("set names utf8mb4");
    // Les colonnes `create_at`/`update_at` doivent etre en GMT, pas dans
    // le fuseau du serveur MySQL (souvent heure locale). On fixe donc la
    // session sur UTC : CURRENT_TIMESTAMP, NOW() et les DEFAULT le sont.
    $db->exec("set time_zone = '+00:00'");
}catch(PDOException $e){
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    // En prod, éviter de fuiter les détails de connexion ; logger l'erreur complète
    @file_put_contents(__DIR__.'/api.log', '['.date('Y-m-d H:i:s').'] db: '.$e->getMessage().PHP_EOL, FILE_APPEND);
    echo json_encode(['ok'=>false,'error'=>'Erreur de connexion à la base de données.']);
    exit;
}