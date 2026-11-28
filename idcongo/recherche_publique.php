<?php
declare(strict_types=1);

ini_set('display_errors', '0');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, bypass-tunnel-reminder');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function repondreRecherche(int $statut, array $donnees): void
{
    http_response_code($statut);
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
$valeur = is_string($valeurBrute)
    ? (preg_replace('/\s+/u', ' ', trim($valeurBrute)) ?? '')
    : '';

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

    $selection = '
        SELECT id, username, nom, postnom, prenom, photo_url, adresse, telephone
        FROM proprietaires
    ';

    // Le scanner et la recherche manuelle acceptent le nom d’utilisateur.
    $requete = $pdo->prepare(
        $selection . ' WHERE LOWER(username) = LOWER(:username) LIMIT 2'
    );
    $requete->execute(['username' => $valeur]);
    $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);

    // Certaines cartes contiennent l’ID numérique du titulaire.
    if (!$resultats && $type === 'identifiant') {
        $id = filter_var($valeur, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($id !== false) {
            $requete = $pdo->prepare($selection . ' WHERE id = :id LIMIT 1');
            $requete->bindValue(':id', $id, PDO::PARAM_INT);
            $requete->execute();
            $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    if (!$resultats && $type === 'recherche') {
        $nom = "NULLIF(TRIM(nom), '')";
        $postnom = "NULLIF(TRIM(postnom), '')";
        $prenom = "NULLIF(TRIM(prenom), '')";

        $requete = $pdo->prepare(
            $selection . "
            WHERE LOWER(CONCAT_WS(' ', $nom, $postnom, $prenom)) = LOWER(:ordre_nom)
               OR LOWER(CONCAT_WS(' ', $prenom, $nom, $postnom)) = LOWER(:ordre_prenom)
            LIMIT 2"
        );
        $requete->execute([
            'ordre_nom' => $valeur,
            'ordre_prenom' => $valeur,
        ]);
        $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);
    }

    // Si plusieurs titulaires ont le même nom, utiliser leur identifiant.
    if (count($resultats) !== 1) {
        repondreRecherche(404, ['status' => 'not_found']);
    }

    $personne = $resultats[0];

    $requeteProche = $pdo->prepare(
        "SELECT nom_complet
         FROM proches_identite
         WHERE id_proprietaire = :id_proprietaire
           AND NULLIF(TRIM(nom_complet), '') IS NOT NULL
         ORDER BY id ASC
         LIMIT 1"
    );
    $requeteProche->execute(['id_proprietaire' => $personne['id']]);
    $nomProche = $requeteProche->fetchColumn();

    $parties = array_map(
        static function ($valeur): string {
            return trim((string) $valeur);
        },
        [$personne['prenom'], $personne['nom'], $personne['postnom']]
    );

    $nomComplet = implode(' ', array_filter(
        $parties,
        static function (string $partie): bool {
            return $partie !== '';
        }
    ));

    repondreRecherche(200, [
        'status' => 'success',
        'personne' => [
            'nom_complet' => $nomComplet !== '' ? $nomComplet : $personne['username'],
            'photo_url' => $personne['photo_url'],
            'adresse' => $personne['adresse'],
            'telephone' => $personne['telephone'],
            'membre_famille' => $nomProche === false
                ? null
                : ['nom_complet' => trim((string) $nomProche)],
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
