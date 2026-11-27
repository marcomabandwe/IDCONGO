<?php
declare(strict_types=1);

require_once __DIR__ . '/reset_common.php';

$identifiant = resetIdentifiant(resetInput());
$messageAccepte = 'Si un compte correspond à cet identifiant, un code sera envoyé à son adresse e-mail.';
$etape = 'configuration';
$diagnostic = '';

try {
    $apiKey = trim((string) getenv('BREVO_API_KEY'));

    if ($apiKey === '' && is_file(__DIR__ . '/secrets.php')) {
        $secrets = require __DIR__ . '/secrets.php';
        if (is_array($secrets)) {
            $apiKey = trim((string) ($secrets['brevo_api_key'] ?? ''));
        }
    }

    $sender = trim((string) getenv('BREVO_SENDER_EMAIL'));
    $secret = (string) getenv('RESET_CODE_SECRET');
    $problemes = [];

    if ($apiKey === '') {
        $problemes[] = 'BREVO_API_KEY absente ou vide';
    }
    if (!filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        $problemes[] = 'BREVO_SENDER_EMAIL absente ou invalide';
    }
    if (strlen($secret) < 32) {
        $problemes[] = 'RESET_CODE_SECRET absente ou trop courte';
    }
    if (!function_exists('curl_init')) {
        $problemes[] = 'extension PHP cURL indisponible';
    }

    if ($problemes) {
        $diagnostic = implode(' | ', $problemes);
        throw new RuntimeException('Configuration incomplète.');
    }

    $etape = 'connexion_base';
    require __DIR__ . '/config.php';

    if (!isset($pdo) || !$pdo instanceof PDO) {
        $diagnostic = 'config.php ne fournit pas de connexion PDO';
        throw new RuntimeException('Connexion PDO indisponible.');
    }

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $etape = 'recherche_compte';
    $pdo->beginTransaction();
    $user = resetFindAccount($pdo, $identifiant);

    if ($user === null) {
        $pdo->commit();
        resetReply('success', $messageAccepte);
    }

    $accountId = (string) $user['id'];
    $now = time();

    $etape = 'lecture_password_reset_codes';
    $current = resetReadCode($pdo, $accountId);

    if ($current && (int) $current['resend_at'] > $now) {
        $pdo->commit();
        resetReply('success', $messageAccepte);
    }

    $etape = 'enregistrement_code';
    $code = (string) random_int(100000, 999999);
    $hash = resetCodeHash($accountId, $user['email'], $code);

    resetDeleteCode($pdo, $accountId);

    $query = $pdo->prepare(
        'INSERT INTO password_reset_codes
            (account_id, code_hash, expires_at, resend_at, attempts, delivery_confirmed)
         VALUES (:id, :hash, :expires, :resend, 0, 0)'
    );

    $query->execute([
        'id' => $accountId,
        'hash' => $hash,
        'expires' => $now + 600,
        'resend' => $now + 60,
    ]);

    $pdo->commit();

    $etape = 'envoi_brevo';
    $payload = json_encode([
        'sender' => [
            'name' => 'IDCONGO Support',
            'email' => $sender,
        ],
        'to' => [
            ['email' => $user['email']],
        ],
        'subject' => 'Code de réinitialisation - IDCONGO',
        'textContent' => "Votre code IDCONGO est $code. Il expire dans 10 minutes. "
            . 'Ignorez cet e-mail si vous n’avez pas demandé de réinitialisation.',
    ], JSON_THROW_ON_ERROR);

    $curl = curl_init('https://api.brevo.com/v3/smtp/email');

    if ($curl === false) {
        $diagnostic = 'initialisation de cURL impossible';
        throw new RuntimeException('Envoi indisponible.');
    }

    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => [
            'accept: application/json',
            'content-type: application/json',
            'api-key: ' . $apiKey,
        ],
    ]);

    $response = curl_exec($curl);
    $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($curl);
    curl_close($curl);

    if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
        $etape = 'confirmation_brevo';
        $query = $pdo->prepare(
            'UPDATE password_reset_codes
             SET delivery_confirmed = 1
             WHERE account_id = :id AND code_hash = :hash'
        );
        $query->execute(['id' => $accountId, 'hash' => $hash]);
    } else {
        $brevoError = is_string($response) ? json_decode($response, true) : null;
        $providerCode = is_array($brevoError) && is_string($brevoError['code'] ?? null)
            ? preg_replace('/[^a-zA-Z0-9_.-]/', '', substr($brevoError['code'], 0, 80))
            : 'unknown';

        error_log("IDCONGO Brevo reset: HTTP=$httpCode curl=$curlError provider=$providerCode");
    }

    resetReply('success', $messageAccepte);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    $type = get_class($error);
    $codeErreur = $error->getCode();
    $details = $diagnostic === '' ? '' : " detail=$diagnostic";

    error_log("IDCONGO reset request: etape=$etape type=$type code=$codeErreur$details");
    resetReply('error', 'La réinitialisation est temporairement indisponible.', 503);
}
