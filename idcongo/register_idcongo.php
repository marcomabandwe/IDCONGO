<?php
declare(strict_types=1);

ini_set('display_errors', '0');

header('Content-Type: application/json; charset=UTF-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Headers: Content-Type, bypass-tunnel-reminder');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Cache-Control: no-store');

function repondre(
    int $http,
    string $statut,
    string $message,
    array $extra = []
): void {
    http_response_code($http);
    echo json_encode(
        ['status' => $statut, 'message' => $message] + $extra,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function champ(array $data, string $cle): ?string
{
    $valeur = $data[$cle] ?? null;

    if (!is_string($valeur)) {
        return null;
    }

    $valeur = trim($valeur);
    return $valeur === '' ? null : $valeur;
}

function emailDejaUtilise(PDO $pdo, string $email): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1 FROM proprietaires WHERE LOWER(email) = :email LIMIT 1'
    );
    $stmt->execute(['email' => $email]);

    return $stmt->fetchColumn() !== false;
}

function lireVerification(PDO $pdo, string $email): ?array
{
    $stmt = $pdo->prepare(
        'SELECT verification_id, code_hash, expire_le, renvoi_apres,
                tentatives, envoi_confirme
         FROM codes_inscription
         WHERE email = :email
         FOR UPDATE'
    );
    $stmt->execute(['email' => $email]);

    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function calculerEmpreinte(string $email, string $verificationId, string $code): string
{
    $secret = (string) getenv('RESET_CODE_SECRET');

    if (strlen($secret) < 32) {
        error_log('IDCONGO inscription: RESET_CODE_SECRET absente ou trop courte.');
        throw new RuntimeException('Secret de vérification indisponible.');
    }

    return hash_hmac(
        'sha256',
        "inscription\n$email\n$verificationId\n$code",
        $secret
    );
}

function envoyerCodeBrevo(string $email, string $code): bool
{
    $cle = trim((string) getenv('BREVO_API_KEY'));

    if ($cle === '' && is_file(__DIR__ . '/secrets.php')) {
        $secrets = require __DIR__ . '/secrets.php';

        if (is_array($secrets)) {
            $cle = trim((string) ($secrets['brevo_api_key'] ?? ''));
        }
    }

    $expediteur = trim((string) getenv('BREVO_SENDER_EMAIL'));

    if ($cle === '' || !filter_var($expediteur, FILTER_VALIDATE_EMAIL)) {
        error_log('IDCONGO inscription: vérifiez BREVO_API_KEY et BREVO_SENDER_EMAIL.');
        throw new RuntimeException('Configuration Brevo indisponible.');
    }

    if (!function_exists('curl_init')) {
        throw new RuntimeException('Extension PHP cURL indisponible.');
    }

    $contenu = json_encode([
        'sender' => [
            'name' => 'IDCONGO Support',
            'email' => $expediteur,
        ],
        'to' => [
            ['email' => $email],
        ],
        'subject' => 'Confirmation de votre inscription IDCONGO',
        'textContent' => "Votre code de confirmation IDCONGO est $code. "
            . 'Il expire dans 10 minutes. '
            . 'Ignorez cet e-mail si vous n’avez pas demandé cette inscription.',
    ], JSON_THROW_ON_ERROR);

    $curl = curl_init('https://api.brevo.com/v3/smtp/email');

    if ($curl === false) {
        throw new RuntimeException('Initialisation de cURL impossible.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $contenu,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $cle,
        ],
    ]);

    $reponse = curl_exec($curl);
    $http = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $erreurCurl = curl_errno($curl);
    curl_close($curl);

    if ($reponse === false || $http < 200 || $http >= 300) {
        error_log("IDCONGO inscription Brevo: HTTP=$http curl=$erreurCurl");
        return false;
    }

    return true;
}

function demanderCode(PDO $pdo, string $email): void
{
    $code = (string) random_int(100000, 999999);
    $verificationId = bin2hex(random_bytes(32));
    $empreinte = calculerEmpreinte($email, $verificationId, $code);

    $pdo->beginTransaction();
    $verification = lireVerification($pdo, $email);
    $maintenant = time();

    if (emailDejaUtilise($pdo, $email)) {
        $pdo->rollBack();
        repondre(409, 'error', 'Cette adresse e-mail est déjà utilisée.');
    }

    if ($verification && (int) $verification['renvoi_apres'] > $maintenant) {
        $pdo->rollBack();
        repondre(429, 'error', 'Attendez une minute avant de demander un nouveau code.');
    }

    if ($verification) {
        $stmt = $pdo->prepare(
            'UPDATE codes_inscription
             SET verification_id = :id,
                 code_hash = :hash,
                 expire_le = :expire,
                 renvoi_apres = :renvoi,
                 tentatives = 0,
                 envoi_confirme = 0
             WHERE email = :email'
        );
    } else {
        $stmt = $pdo->prepare(
            'INSERT INTO codes_inscription
                (email, verification_id, code_hash, expire_le, renvoi_apres)
             VALUES (:email, :id, :hash, :expire, :renvoi)'
        );
    }

    $stmt->execute([
        'email' => $email,
        'id' => $verificationId,
        'hash' => $empreinte,
        'expire' => $maintenant + 600,
        'renvoi' => $maintenant + 60,
    ]);
    $pdo->commit();

    if (!envoyerCodeBrevo($email, $code)) {
        repondre(503, 'error', 'Impossible d’envoyer le code. Réessayez dans une minute.');
    }

    $stmt = $pdo->prepare(
        'UPDATE codes_inscription
         SET envoi_confirme = 1
         WHERE email = :email AND verification_id = :id'
    );
    $stmt->execute([
        'email' => $email,
        'id' => $verificationId,
    ]);

    if ($stmt->rowCount() !== 1) {
        repondre(409, 'error', 'Une demande plus récente existe. Utilisez son code.');
    }

    repondre(200, 'verification_required', 'Code de confirmation envoyé.', [
        'verification_id' => $verificationId,
    ]);
}

function choisirUsername(
    PDO $pdo,
    ?string $usernameDemande,
    string $prenom,
    string $nom
): ?string {
    $stmt = $pdo->prepare(
        'SELECT 1 FROM proprietaires WHERE username = :username LIMIT 1'
    );

    if ($usernameDemande !== null) {
        $stmt->execute(['username' => $usernameDemande]);
        return $stmt->fetchColumn() === false ? $usernameDemande : null;
    }

    // Même format que le fichier original. Le point est retiré du résultat.
    $base = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $prenom . '.' . $nom));
    $base = $base !== '' ? $base : 'idcongo';
    $username = $base;

    for ($tentative = 0; $tentative < 10; $tentative++) {
        $stmt->execute(['username' => $username]);

        if ($stmt->fetchColumn() === false) {
            return $username;
        }

        $username = $base . random_int(100, 9999);
    }

    throw new RuntimeException('Impossible de générer un nom d’utilisateur disponible.');
}

function confirmerInscription(PDO $pdo, string $email, array $data): void
{
    $nom = champ($data, 'nom');
    $prenom = champ($data, 'prenom');
    $motDePasse = $data['mot_de_passe'] ?? null;
    $verificationId = champ($data, 'verification_id') ?? '';
    $code = champ($data, 'code') ?? '';

    if ($nom === null || $prenom === null) {
        repondre(400, 'error', 'Veuillez remplir au moins le nom et le prénom.');
    }

    if (
        !is_string($motDePasse)
        || trim($motDePasse) === ''
        || strlen($motDePasse) > 72
        || strpos($motDePasse, "\0") !== false
    ) {
        repondre(400, 'error', 'Veuillez saisir un mot de passe valide de 72 octets maximum.');
    }

    if (
        !preg_match('/\A[a-f0-9]{64}\z/', $verificationId)
        || !preg_match('/\A[0-9]{6}\z/', $code)
    ) {
        repondre(400, 'error', 'Saisissez le code à six chiffres reçu par e-mail.');
    }

    $pdo->beginTransaction();
    $verification = lireVerification($pdo, $email);

    if (
        !$verification
        || !hash_equals($verification['verification_id'], $verificationId)
        || (int) $verification['envoi_confirme'] !== 1
        || (int) $verification['expire_le'] <= time()
        || (int) $verification['tentatives'] >= 5
    ) {
        $pdo->rollBack();
        repondre(400, 'error', 'Code expiré ou indisponible. Demandez un nouveau code.');
    }

    $empreinte = calculerEmpreinte($email, $verificationId, $code);

    if (!hash_equals($verification['code_hash'], $empreinte)) {
        $stmt = $pdo->prepare(
            'UPDATE codes_inscription
             SET tentatives = tentatives + 1
             WHERE email = :email'
        );
        $stmt->execute(['email' => $email]);
        $pdo->commit();

        $message = (int) $verification['tentatives'] >= 4
            ? 'Nombre maximal de tentatives atteint. Demandez un nouveau code.'
            : 'Code de confirmation incorrect.';

        repondre(400, 'error', $message);
    }

    if (emailDejaUtilise($pdo, $email)) {
        $pdo->rollBack();
        repondre(409, 'error', 'Cette adresse e-mail est déjà utilisée.');
    }

    $username = choisirUsername($pdo, champ($data, 'username'), $prenom, $nom);

    if ($username === null) {
        $pdo->rollBack();
        repondre(409, 'error', 'Ce nom d’utilisateur est déjà utilisé.');
    }

    $stmt = $pdo->prepare(
        'INSERT INTO proprietaires (
            username, email, mot_de_passe, photo_url, nom, postnom, prenom,
            sexe, date_naissance, lieu_naissance, origine, ville_province,
            district, commune, adresse, nom_pere, nom_mere, nn, matricule,
            telephone, telephone_2
        ) VALUES (
            :username, :email, :mot_de_passe, :photo_url, :nom, :postnom, :prenom,
            :sexe, :date_naissance, :lieu_naissance, :origine, :ville_province,
            :district, :commune, :adresse, :nom_pere, :nom_mere, :nn, :matricule,
            :telephone, :telephone_2
        )'
    );
    $stmt->execute([
        'username' => $username,
        'email' => $email,
        'mot_de_passe' => password_hash($motDePasse, PASSWORD_BCRYPT),
        'photo_url' => champ($data, 'photo_url'),
        'nom' => $nom,
        'postnom' => champ($data, 'postnom'),
        'prenom' => $prenom,
        'sexe' => champ($data, 'sexe') ?? 'M',
        'date_naissance' => champ($data, 'date_naissance'),
        'lieu_naissance' => champ($data, 'lieu_naissance'),
        'origine' => champ($data, 'origine'),
        'ville_province' => champ($data, 'ville_province'),
        'district' => champ($data, 'district'),
        'commune' => champ($data, 'commune'),
        'adresse' => champ($data, 'adresse'),
        'nom_pere' => champ($data, 'nom_pere'),
        'nom_mere' => champ($data, 'nom_mere'),
        'nn' => champ($data, 'nn'),
        'matricule' => champ($data, 'matricule'),
        'telephone' => champ($data, 'telephone'),
        'telephone_2' => champ($data, 'telephone_2'),
    ]);

    $stmt = $pdo->prepare(
        'SELECT id FROM proprietaires WHERE username = :username AND email = :email'
    );
    $stmt->execute(['username' => $username, 'email' => $email]);
    $idProprietaire = $stmt->fetchColumn();

    if ($idProprietaire === false) {
        throw new RuntimeException('Impossible de retrouver le titulaire créé.');
    }

    $idProprietaire = (string) $idProprietaire;
    $procheNom = champ($data, 'proche_nom');
    $procheContact = champ($data, 'proche_contact');

    if ($procheNom !== null && $procheContact !== null) {
        $stmt = $pdo->prepare(
            'INSERT INTO proches_identite
                (id_proprietaire, nom_complet, contact, contact_2, adresse)
             VALUES
                (:id_proprietaire, :nom_complet, :contact, :contact_2, :adresse)'
        );
        $stmt->execute([
            'id_proprietaire' => $idProprietaire,
            'nom_complet' => $procheNom,
            'contact' => $procheContact,
            'contact_2' => champ($data, 'proche_contact_2'),
            'adresse' => champ($data, 'proche_adresse'),
        ]);
    }

    $stmt = $pdo->prepare(
        'DELETE FROM codes_inscription WHERE email = :email AND verification_id = :id'
    );
    $stmt->execute(['email' => $email, 'id' => $verificationId]);
    $pdo->commit();

    $compte = [
        'username' => $username,
        'identifiant' => $username,
        'id' => $idProprietaire,
    ];

    repondre(201, 'success', 'Compte créé avec succès !', $compte + ['data' => $compte]);
}

$methode = $_SERVER['REQUEST_METHOD'] ?? '';

if ($methode === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($methode !== 'POST') {
    header('Allow: POST, OPTIONS');
    repondre(405, 'error', 'Méthode non autorisée.');
}

$limite = 12 * 1024 * 1024;
$corps = file_get_contents('php://input', false, null, 0, $limite + 1);

if ($corps === false) {
    repondre(400, 'error', 'Impossible de lire la demande.');
}

if (strlen($corps) > $limite) {
    repondre(413, 'error', 'La demande est trop volumineuse. Choisissez une photo plus légère.');
}

$data = json_decode($corps, true);

if (!is_array($data)) {
    repondre(400, 'error', 'Données JSON invalides.');
}

$action = champ($data, 'action');

if (!in_array($action, ['demander_code', 'confirmer_inscription'], true)) {
    repondre(400, 'error', 'La confirmation de l’adresse e-mail est obligatoire.');
}

$email = strtolower(champ($data, 'email') ?? '');

if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    repondre(400, 'error', 'Veuillez saisir une adresse e-mail valide.');
}

try {
    require_once __DIR__ . '/config.php';
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    if ($action === 'demander_code') {
        demanderCode($pdo, $email);
    }

    confirmerInscription($pdo, $email, $data);
} catch (Throwable $erreur) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    error_log(
        "IDCONGO inscription: action=$action type=" . get_class($erreur)
        . ' code=' . $erreur->getCode()
    );

    repondre(503, 'error', 'L’inscription est temporairement indisponible.');
}
