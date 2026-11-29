<?php
declare(strict_types=1);

header('Access-Control-Allow-Origin: *');
header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, bypass-tunnel-reminder');
header('Cache-Control: no-store');

ini_set('display_errors', '0');

function repondreModification(int $codeHttp, array $donnees): void
{
    http_response_code($codeHttp);
    echo json_encode(
        $donnees,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$methode = $_SERVER['REQUEST_METHOD'] ?? '';

if ($methode === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($methode !== 'POST') {
    header('Allow: POST, OPTIONS');
    repondreModification(405, [
        'status' => 'error',
        'message' => 'Méthode non autorisée.',
    ]);
}

$tailleMaxPhoto = 5 * 1024 * 1024;
$tailleMaxRequete = 8 * 1024 * 1024;
$corps = file_get_contents('php://input', false, null, 0, $tailleMaxRequete + 1);

if ($corps === false) {
    repondreModification(400, [
        'status' => 'error',
        'message' => 'Impossible de lire la demande.',
    ]);
}

if (strlen($corps) > $tailleMaxRequete) {
    repondreModification(413, [
        'status' => 'error',
        'message' => 'La demande est trop volumineuse. Choisissez une photo plus légère.',
    ]);
}

$data = json_decode($corps, true);

if (!is_array($data)) {
    repondreModification(400, [
        'status' => 'error',
        'message' => 'Données JSON invalides.',
    ]);
}

$username = is_string($data['username'] ?? null) ? trim($data['username']) : '';

if ($username === '') {
    repondreModification(400, [
        'status' => 'error',
        'message' => 'Identifiant manquant.',
    ]);
}

$champsModifiables = [
    'nom', 'postnom', 'prenom', 'sexe', 'date_naissance',
    'lieu_naissance', 'origine', 'ville_province', 'district',
    'commune', 'adresse', 'nom_pere', 'nom_mere', 'nn',
    'matricule', 'telephone', 'telephone_2',
];

$modifications = [];

foreach ($champsModifiables as $champ) {
    if (!array_key_exists($champ, $data)) {
        continue;
    }

    if (!is_string($data[$champ]) && $data[$champ] !== null) {
        repondreModification(400, [
            'status' => 'error',
            'message' => "Valeur invalide pour le champ $champ.",
        ]);
    }

    $modifications[$champ] = trim((string) $data[$champ]);
}

$photoBase64 = $data['photo_base64'] ?? null;

if ($photoBase64 !== null && $photoBase64 !== '') {
    if (!is_string($photoBase64) || !preg_match(
        '~\Adata:image/[^;,]+;base64,(.+)\z~is',
        $photoBase64,
        $correspondances
    )) {
        repondreModification(400, [
            'status' => 'error',
            'message' => 'Le format de la photo envoyée est invalide.',
        ]);
    }

    $image = base64_decode($correspondances[1], true);

    if ($image === false || $image === '') {
        repondreModification(400, [
            'status' => 'error',
            'message' => 'Impossible de lire la photo envoyée.',
        ]);
    }

    if (strlen($image) > $tailleMaxPhoto) {
        repondreModification(413, [
            'status' => 'error',
            'message' => 'La photo doit faire 5 Mo maximum.',
        ]);
    }

    $infosImage = @getimagesizefromstring($image);
    $typeImage = $infosImage['mime'] ?? '';

    if (!in_array($typeImage, ['image/jpeg', 'image/png', 'image/webp'], true)) {
        repondreModification(400, [
            'status' => 'error',
            'message' => 'Choisissez une photo JPEG, PNG ou WebP.',
        ]);
    }

    $modifications['photo_url'] = 'data:' . $typeImage . ';base64,' . base64_encode($image);
}

if (!$modifications) {
    repondreModification(400, [
        'status' => 'error',
        'message' => 'Aucune modification à enregistrer.',
    ]);
}

try {
    require_once __DIR__ . '/config.php';
    require_once __DIR__ . '/photo_profil.php';

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $colonnesProfil = implode(', ', array_merge(
        ['id', 'username', 'email', 'photo_url'],
        $champsModifiables
    ));

    $lireProfil = $pdo->prepare(
        "SELECT $colonnesProfil
         FROM proprietaires
         WHERE username = :username
         LIMIT 1
         FOR UPDATE"
    );

    $pdo->beginTransaction();
    $lireProfil->execute(['username' => $username]);
    $profil = $lireProfil->fetch(PDO::FETCH_ASSOC);
    $lireProfil->closeCursor();

    if (!$profil) {
        $pdo->rollBack();
        repondreModification(404, [
            'status' => 'error',
            'message' => 'Utilisateur non trouvé.',
        ]);
    }

    $affectations = [];

    foreach (array_keys($modifications) as $champ) {
        $affectations[] = "$champ = :$champ";
    }

    $requete = $pdo->prepare(
        'UPDATE proprietaires
         SET ' . implode(', ', $affectations) . '
         WHERE id = :id_proprietaire'
    );
    $requete->execute($modifications + ['id_proprietaire' => $profil['id']]);

    $lireProfil->execute(['username' => $username]);
    $profilEnregistre = $lireProfil->fetch(PDO::FETCH_ASSOC);
    $lireProfil->closeCursor();

    if (!$profilEnregistre) {
        throw new RuntimeException('Profil mis à jour introuvable.');
    }

    $profilEnregistre = ajouterPhotoProfil($profilEnregistre);
    $pdo->commit();

    repondreModification(200, [
        'status' => 'success',
        'message' => 'Profil mis à jour avec succès.',
        'updated_user' => $profilEnregistre,
    ]);
} catch (Throwable $erreur) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        'IDCONGO modifier_profil: ' . get_class($erreur)
        . ' code=' . $erreur->getCode()
    );

    repondreModification(500, [
        'status' => 'error',
        'message' => 'Impossible d’enregistrer les modifications du profil.',
    ]);
}
