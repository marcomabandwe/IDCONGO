<?php
declare(strict_types=1);

function normaliserPhotoProfil(?string $photo): ?string
{
    $photo = trim($photo ?? '');

    if ($photo === '') {
        return null;
    }

    // Conserver les URL absolues et les images déjà encodées en base64.
    if (preg_match('~^(https?://|data:image/)~i', $photo)) {
        return $photo;
    }

    // Accepter aussi une image enregistrée en base64 sans préfixe.
    if (strlen($photo) > 100 && preg_match('~^[A-Za-z0-9+/=\s]+$~D', $photo)) {
        $base64 = preg_replace('/\s+/', '', $photo);
        $image = base64_decode($base64, true);

        if ($image !== false) {
            $informations = @getimagesizefromstring($image);

            if ($informations && !empty($informations['mime'])) {
                return 'data:' . $informations['mime'] . ';base64,' . $base64;
            }
        }
    }

    // Cas d’un fichier stocké dans uploads à côté des scripts PHP.
    $chemin = ltrim(str_replace('\\', '/', $photo), '/');
    $chemin = preg_replace('~^(?:idcongo/)?uploads/~i', '', $chemin);
    $chemin = explode('?', $chemin, 2)[0];
    $segments = explode('/', $chemin);

    foreach ($segments as $segment) {
        if ($segment === '' || $segment === '.' || $segment === '..') {
            return null;
        }
    }

    $dossierScript = dirname(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '/'));
    $prefixe = trim($dossierScript, '/.');
    $url = ($prefixe !== '' ? $prefixe . '/' : '')
        . 'uploads/' . implode('/', array_map('rawurlencode', $segments));

    $fichier = __DIR__ . '/uploads/' . implode(DIRECTORY_SEPARATOR, $segments);

    if (is_file($fichier)) {
        $version = @filemtime($fichier);

        if ($version !== false) {
            $url .= '?v=' . $version;
        }
    }

    return $url;
}

function ajouterPhotoProfil(array $ligne): array
{
    $photo = null;

    foreach (['photo_url', 'photo', 'avatar'] as $champ) {
        if (isset($ligne[$champ]) && is_string($ligne[$champ]) && trim($ligne[$champ]) !== '') {
            $photo = normaliserPhotoProfil($ligne[$champ]);
            break;
        }
    }

    $ligne['photo_url'] = $photo;
    $ligne['photo'] = $photo;

    return $ligne;
}

function repondreProfil(int $code, array $donnees): void
{
    http_response_code($code);
    echo json_encode(
        $donnees,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}
