<?php
declare(strict_types=1);

require_once __DIR__ . '/photo_profil.php';

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, bypass-tunnel-reminder');
header('Cache-Control: no-store');

$methode = $_SERVER['REQUEST_METHOD'] ?? '';

if ($methode === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if (!in_array($methode, ['GET', 'POST'], true)) {
    header('Allow: GET, POST, OPTIONS');
    repondreProfil(405, ['status' => 'error', 'message' => 'Méthode non autorisée.']);
}

$corps = $methode === 'POST' ? file_get_contents('php://input') : '';
$json = is_string($corps) ? json_decode($corps, true) : null;
$donnees = $_GET + (is_array($json) ? $json : []) + $_POST;

$identifiant = '';

foreach (['username', 'email', 'id'] as $champ) {
    $valeur = $donnees[$champ] ?? null;

    if (is_string($valeur) || is_int($valeur)) {
        $identifiant = trim((string) $valeur);

        if ($identifiant !== '') {
            break;
        }
    }
}

if ($identifiant === '') {
    repondreProfil(400, [
        'status' => 'error',
        'message' => 'Nom d’utilisateur, e-mail ou ID manquant.',
    ]);
}

try {
    require_once __DIR__ . '/config.php';

    $stmt = $pdo->prepare(
        'SELECT * FROM proprietaires WHERE username = :username LIMIT 1'
    );
    $stmt->execute(['username' => $identifiant]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        $stmt = $pdo->prepare(
            'SELECT * FROM proprietaires WHERE email = :email LIMIT 1'
        );
        $stmt->execute(['email' => $identifiant]);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    $idRecherche = filter_var($identifiant, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 1],
    ]);

    if (!$user && $idRecherche !== false) {
        $stmt = $pdo->prepare(
            'SELECT * FROM proprietaires WHERE id = :id LIMIT 1'
        );
        $stmt->bindValue(':id', $idRecherche, PDO::PARAM_INT);
        $stmt->execute();
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
    }

    if (!$user) {
        repondreProfil(404, [
            'status' => 'error',
            'message' => 'Utilisateur non trouvé.',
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
    $proches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($proches as $index => $proche) {
        if (isset($proche['photo_url']) || isset($proche['photo'])) {
            $proches[$index] = ajouterPhotoProfil($proche);
        }
    }

    repondreProfil(200, [
        'status' => 'success',
        'user' => $user,
        'proches' => $proches,
    ]);
} catch (Throwable $erreur) {
    error_log('IDCONGO get_user_profile: ' . get_class($erreur) . ' code=' . $erreur->getCode());

    repondreProfil(500, [
        'status' => 'error',
        'message' => 'Impossible de charger le profil.',
    ]);
}
