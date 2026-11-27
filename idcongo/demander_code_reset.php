<?php
declare(strict_types=1);

require_once __DIR__ . '/reset_common.php';

$identifiant = resetIdentifiant(resetInput());
$accepted = 'Si un compte correspond à cet identifiant, un code sera envoyé à son adresse e-mail.';

try {
    require __DIR__ . '/config.php';
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $apiKey = (string) getenv('BREVO_API_KEY');
    if ($apiKey === '' && is_file(__DIR__ . '/secrets.php')) {
        $secrets = require __DIR__ . '/secrets.php';
        $apiKey = (string) ($secrets['brevo_api_key'] ?? '');
    }
    $sender = trim((string) getenv('BREVO_SENDER_EMAIL'));
    if ($apiKey === '' || !filter_var($sender, FILTER_VALIDATE_EMAIL)) {
        throw new RuntimeException('BREVO_API_KEY ou BREVO_SENDER_EMAIL manquant.');
    }

    $pdo->beginTransaction();
    $user = resetFindAccount($pdo, $identifiant);
    if ($user === null) {
        $pdo->commit();
        resetReply('success', $accepted);
    }

    $accountId = (string) $user['id'];
    $current = resetReadCode($pdo, $accountId);
    $now = time();
    if ($current && (int) $current['resend_at'] > $now) {
        $pdo->commit();
        resetReply('success', $accepted);
    }

    $code = (string) random_int(100000, 999999);
    $hash = resetCodeHash($accountId, $user['email'], $code);
    resetDeleteCode($pdo, $accountId);
    $query = $pdo->prepare(
        'INSERT INTO password_reset_codes
         (account_id, code_hash, expires_at, resend_at, attempts, delivery_confirmed)
         VALUES (:id, :hash, :expires, :resend, 0, 0)'
    );
    $query->execute(['id' => $accountId, 'hash' => $hash, 'expires' => $now + 600, 'resend' => $now + 60]);
    $pdo->commit();

    $payload = json_encode([
        'sender' => ['name' => 'IDCONGO Support', 'email' => $sender],
        'to' => [['email' => $user['email']]],
        'subject' => 'Code de réinitialisation - IDCONGO',
        'textContent' => "Votre code IDCONGO est $code. Il expire dans 10 minutes. "
            . "Ignorez cet e-mail si vous n’avez pas demandé de réinitialisation.",
    ], JSON_THROW_ON_ERROR);

    $curl = curl_init('https://api.brevo.com/v3/smtp/email');
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $payload,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 12,
        CURLOPT_HTTPHEADER => ['accept: application/json', 'content-type: application/json', 'api-key: ' . $apiKey],
    ]);
    $response = curl_exec($curl);
    $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlError = curl_errno($curl);
    curl_close($curl);

    if ($response !== false && $httpCode >= 200 && $httpCode < 300) {
        $query = $pdo->prepare(
            'UPDATE password_reset_codes SET delivery_confirmed = 1 WHERE account_id = :id AND code_hash = :hash'
        );
        $query->execute(['id' => $accountId, 'hash' => $hash]);
    } else {
        $brevoError = json_decode(is_string($response) ? $response : '', true);
        $providerCode = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) ($brevoError['code'] ?? 'unknown'));
        error_log("IDCONGO Brevo reset: HTTP=$httpCode curl=$curlError provider=$providerCode");
    }
    resetReply('success', $accepted);
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('IDCONGO reset request: ' . get_class($error) . ' code=' . $error->getCode());
    resetReply('error', 'La réinitialisation est temporairement indisponible.', 503);
}
