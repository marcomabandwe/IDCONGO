<?php
declare(strict_types=1);

ini_set('display_errors', '0');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, bypass-tunnel-reminder');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function repondreRecherche(int $codeHttp, array $contenu): void
{
    http_response_code($codeHttp);
    echo json_encode(
        $contenu,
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
    repondreRecherche(405, [
        'status' => 'error',
        'message' => 'Méthode non autorisée.',
    ]);
}

$corps = file_get_contents('php://input', false, null, 0, 4097);
$donnees = is_string($corps) && strlen($corps) <= 4096
    ? json_decode($corps, true)
    : null;

$type = $donnees['type'] ?? null;
$valeurBrute = $donnees['valeur'] ?? null;
$valeur = is_string($valeurBrute) ? trim($valeurBrute) : '';
$valeur = preg_replace('/\s+/u', ' ', $valeur) ?? '';

if (
    !in_array($type, ['identifiant', 'recherche'], true)
    || $valeur === ''
    || strlen($valeur) > 254
) {
    repondreRecherche(400, [
        'status' => 'error',
        'message' => 'Saisissez un nom complet ou un identifiant valide.',
    ]);
}

try {
    require __DIR__ . '/config.php';
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $selection = "
        SELECT
            p.nom,
            p.postnom,
            p.prenom,
            p.photo_url,
            p.adresse,
            p.telephone,
            membre.nom_complet AS nom_membre_famille
        FROM fiches_publiques fp
        INNER JOIN proprietaires p
            ON p.id = fp.id_proprietaire
        LEFT JOIN proches_identite membre
            ON membre.id = fp.id_membre_famille
            AND membre.id_proprietaire = p.id
    ";

    // Le QR contient généralement le username. On le teste en premier.
    $requete = $pdo->prepare(
        $selection . ' WHERE LOWER(p.username) = LOWER(:username) LIMIT 2'
    );
    $requete->execute(['username' => $valeur]);
    $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);

    // Certaines cartes contiennent l’ID numérique à la place du username.
    if (!$resultats && $type === 'identifiant' && ctype_digit($valeur)) {
        $id = filter_var($valeur, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($id !== false) {
            $requete = $pdo->prepare(
                $selection . ' WHERE p.id = :id LIMIT 1'
            );
            $requete->bindValue(':id', $id, PDO::PARAM_INT);
            $requete->execute();
            $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    // La recherche manuelle accepte les deux ordres usuels du nom complet.
    if (!$resultats && $type === 'recherche') {
        $nom = "NULLIF(TRIM(p.nom), '')";
        $postnom = "NULLIF(TRIM(p.postnom), '')";
        $prenom = "NULLIF(TRIM(p.prenom), '')";

        $requete = $pdo->prepare(
            $selection . "
            WHERE LOWER(CONCAT_WS(' ', $nom, $postnom, $prenom)) = LOWER(:nom_en_premier)
               OR LOWER(CONCAT_WS(' ', $prenom, $nom, $postnom)) = LOWER(:prenom_en_premier)
            LIMIT 2"
        );
        $requete->execute([
            'nom_en_premier' => $valeur,
            'prenom_en_premier' => $valeur,
        ]);
        $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);
    }

    // En cas d’homonymie, l’utilisateur peut chercher par username ou scanner la carte.
    if (count($resultats) !== 1) {
        repondreRecherche(404, ['status' => 'not_found']);
    }

    $personne = $resultats[0];
    $partiesNom = array_map(
        static function ($partie): string {
            return trim((string) $partie);
        },
        [$personne['prenom'], $personne['nom'], $personne['postnom']]
    );

    $nomComplet = implode(' ', array_filter(
        $partiesNom,
        static function (string $partie): bool {
            return $partie !== '';
        }
    ));

    $nomMembre = trim((string) ($personne['nom_membre_famille'] ?? ''));

    repondreRecherche(200, [
        'status' => 'success',
        'personne' => [
            'nom_complet' => $nomComplet,
            'photo_url' => $personne['photo_url'],
            'adresse' => $personne['adresse'],
            'telephone' => $personne['telephone'],
            'membre_famille' => $nomMembre === ''
                ? null
                : ['nom_complet' => $nomMembre],
        ],
    ]);
} catch (Throwable $erreur) {
    error_log(
        'IDCONGO recherche publique: type=' . get_class($erreur)
        . ' code=' . $erreur->getCode()
    );

    repondreRecherche(503, [
        'status' => 'error',
        'message' => 'La recherche est temporairement indisponible.',
    ]);
}
