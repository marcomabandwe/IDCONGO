<?php
declare(strict_types=1);

require_once __DIR__ . '/photo_profil.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, bypass-tunnel-reminder');
header('Cache-Control: no-store');

$methode = $_SERVER['REQUEST_METHOD'] ?? '';

if ($methode === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($methode !== 'GET') {
    header('Allow: GET, OPTIONS');
    repondreProfil(405, ['status' => 'error', 'message' => 'Méthode non autorisée.']);
}

$valeur = $_GET['username'] ?? '';
$username = is_string($valeur) ? trim($valeur) : '';

if ($username === '') {
    repondreProfil(400, [
        'status' => 'error',
        'message' => 'Identifiant manquant.',
    ]);
}

try {
    require_once __DIR__ . '/config.php';

    $stmt = $pdo->prepare(
        'SELECT * FROM proprietaires WHERE username = :username LIMIT 1'
    );
    $stmt->execute(['username' => $username]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        repondreProfil(404, [
            'status' => 'error',
            'message' => 'Cette carte n’existe pas.',
        ]);
    }

    unset($user['mot_de_passe'], $user['password']);
    $user = ajouterPhotoProfil($user);

    $stmt = $pdo->prepare(
        'SELECT * FROM proches_identite
         WHERE id_proprietaire = :id
         ORDER BY id DESC'
    );
    $stmt->execute(['id' => $user['id']]);

    repondreProfil(200, [
        'status' => 'success',
        'user' => $user,
        'proches' => $stmt->fetchAll(PDO::FETCH_ASSOC),
    ]);
} catch (Throwable $erreur) {
    error_log('IDCONGO get_card_info: ' . get_class($erreur) . ' code=' . $erreur->getCode());

    repondreProfil(500, [
        'status' => 'error',
        'message' => 'Impossible de charger cette carte.',
    ]);
}
