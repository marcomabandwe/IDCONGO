<?php
declare(strict_types=1);

require_once __DIR__ . '/reset_common.php';

$input = resetInput();
$identifiant = resetIdentifiant($input);
$code = is_string($input['code'] ?? null) ? trim($input['code']) : '';
$password = is_string($input['nouveau_mdp'] ?? null) ? $input['nouveau_mdp'] : '';
$invalidCode = 'Code incorrect, expiré ou déjà utilisé. Demandez un nouveau code si nécessaire.';

if (!preg_match('/^[0-9]{6}$/D', $code)) {
    resetReply('error', 'Saisissez le code à six chiffres.', 400);
}
if (strlen($password) < 8 || strlen($password) > 72 || trim($password) === '' || strpos($password, "\0") !== false) {
    resetReply('error', 'Le mot de passe doit contenir au moins 8 caractères et au maximum 72 octets.', 400);
}

try {
    require __DIR__ . '/config.php';
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();
    $user = resetFindAccount($pdo, $identifiant);
    $accountId = $user ? (string) $user['id'] : '';
    $stored = $user ? resetReadCode($pdo, $accountId) : null;

    if (!$stored || !(int) $stored['delivery_confirmed'] ||
        (int) $stored['expires_at'] <= time() || (int) $stored['attempts'] >= 5) {
        $pdo->commit();
        resetReply('error', $invalidCode, 400);
    }

    if (!hash_equals($stored['code_hash'], resetCodeHash($accountId, $user['email'], $code))) {
        $query = $pdo->prepare('UPDATE password_reset_codes SET attempts = attempts + 1 WHERE account_id = :id');
        $query->execute(['id' => $accountId]);
        $pdo->commit();
        resetReply('error', $invalidCode, 400);
    }

    $hash = password_hash($password, PASSWORD_BCRYPT);
    $query = $pdo->prepare('UPDATE proprietaires SET mot_de_passe = :hash WHERE id = :id');
    $query->execute(['hash' => $hash, 'id' => $accountId]);
    resetDeleteCode($pdo, $accountId);
    $pdo->commit();
    resetReply('success', 'Mot de passe réinitialisé avec succès.');
} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('IDCONGO reset verification: ' . get_class($error) . ' code=' . $error->getCode());
    resetReply('error', 'La réinitialisation est temporairement indisponible.', 503);
}
