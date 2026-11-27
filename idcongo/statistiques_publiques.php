<?php
declare(strict_types=1);

ini_set('display_errors', '0');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, bypass-tunnel-reminder');
header('Content-Type: application/json; charset=utf-8');

$method = $_SERVER['REQUEST_METHOD'] ?? '';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($method !== 'GET') {
    header('Allow: GET, OPTIONS');
    http_response_code(405);
    echo json_encode([
        'status' => 'error',
        'message' => 'Méthode non autorisée.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    require __DIR__ . '/config.php';

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $query = $pdo->query("
        SELECT
            COUNT(CASE
                WHEN LOWER(TRIM(sexe)) IN ('m', 'homme', 'masculin') THEN 1
            END) AS hommes,
            COUNT(CASE
                WHEN LOWER(TRIM(sexe)) IN ('f', 'femme', 'féminin', 'feminin') THEN 1
            END) AS femmes,
            COUNT(*) AS total
        FROM proprietaires
    ");

    $counts = $query->fetch(PDO::FETCH_ASSOC);

    echo json_encode([
        'status' => 'success',
        'statistiques' => [
            'hommes' => (int) $counts['hommes'],
            'femmes' => (int) $counts['femmes'],
            'total' => (int) $counts['total'],
        ],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    error_log('IDCONGO statistiques : ' . $error->getMessage());

    http_response_code(503);
    echo json_encode([
        'status' => 'error',
        'message' => 'Statistiques temporairement indisponibles.',
    ], JSON_UNESCAPED_UNICODE);
}
