<?php
declare(strict_types=1);

ini_set('display_errors', '0');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, bypass-tunnel-reminder');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function resetReply(string $status, string $message, int $httpStatus = 200): void
{
    http_response_code($httpStatus);
    echo json_encode(['status' => $status, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

function resetInput(): array
{
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    if ($method === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
    if ($method !== 'POST') {
        header('Allow: POST, OPTIONS');
        resetReply('error', 'Méthode non autorisée.', 405);
    }

    $input = json_decode(file_get_contents('php://input', false, null, 0, 4097), true);
    if (!is_array($input)) {
        resetReply('error', 'Données JSON invalides.', 400);
    }
    return $input;
}

function resetIdentifiant(array $input): string
{
    $identifiant = is_string($input['identifiant'] ?? null) ? trim($input['identifiant']) : '';
    if ($identifiant === '' || strlen($identifiant) > 254) {
        resetReply('error', 'Saisissez votre nom d’utilisateur ou votre adresse e-mail.', 400);
    }
    return $identifiant;
}

function resetFindAccount(PDO $pdo, string $identifiant): ?array
{
    $query = $pdo->prepare(
        'SELECT id, email, username FROM proprietaires
         WHERE username = :username OR email = :email LIMIT 2 FOR UPDATE'
    );
    $query->execute(['username' => $identifiant, 'email' => $identifiant]);
    $accounts = $query->fetchAll(PDO::FETCH_ASSOC);
    if (count($accounts) !== 1 || !filter_var($accounts[0]['email'], FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    return $accounts[0];
}

function resetReadCode(PDO $pdo, string $accountId): ?array
{
    $query = $pdo->prepare(
        'SELECT code_hash, expires_at, resend_at, attempts, delivery_confirmed
         FROM password_reset_codes WHERE account_id = :id'
    );
    $query->execute(['id' => $accountId]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

function resetDeleteCode(PDO $pdo, string $accountId): void
{
    $query = $pdo->prepare('DELETE FROM password_reset_codes WHERE account_id = :id');
    $query->execute(['id' => $accountId]);
}

function resetCodeHash(string $accountId, string $email, string $code): string
{
    $secret = (string) getenv('RESET_CODE_SECRET');
    if (strlen($secret) < 32) {
        throw new RuntimeException('RESET_CODE_SECRET absent ou trop court.');
    }
    return hash_hmac('sha256', $accountId . "\n" . $email . "\n" . $code, $secret);
}
