<?php
declare(strict_types=1);

ini_set('display_errors', '0');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, bypass-tunnel-reminder');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function repondre(int $statut, array $donnees): void
{
    http_response_code($statut);
    echo json_encode(
        $donnees,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function nomComplet(array $personne): string
{
    $parties = array_map(
        static function ($valeur): string {
            return trim((string) $valeur);
        },
        [$personne['prenom'], $personne['nom'], $personne['postnom']]
    );

    $nom = implode(' ', array_filter(
        $parties,
        static function (string $partie): bool {
            return $partie !== '';
        }
    ));

    return $nom !== '' ? $nom : (string) $personne['username'];
}

function motifsRecherche(string $valeur): array
{
    $mots = preg_split('/\s+/u', $valeur, -1, PREG_SPLIT_NO_EMPTY);

    return array_map(
        static function (string $mot): string {
            return '%' . strtr($mot, [
                '!' => '!!',
                '%' => '!%',
                '_' => '!_',
            ]) . '%';
        },
        $mots ?: []
    );
}

function conditionsNom(string $expression, array $motifs): string
{
    $condition = "LOWER($expression) LIKE LOWER(?) ESCAPE '!'";
    return implode(' AND ', array_fill(0, count($motifs), $condition));
}

function ficheTitulaire(PDO $pdo, array $personne, array $motifs = []): array
{
    $sql = "
        SELECT nom_complet, contact, contact_2, adresse
        FROM proches_identite
        WHERE id_proprietaire = ?
          AND NULLIF(TRIM(nom_complet), '') IS NOT NULL
    ";

    if ($motifs) {
        $sql .= ' ORDER BY CASE WHEN '
            . conditionsNom('nom_complet', $motifs)
            . ' THEN 0 ELSE 1 END, id ASC LIMIT 1';
    } else {
        $sql .= ' ORDER BY id ASC LIMIT 1';
    }

    $requete = $pdo->prepare($sql);
    $requete->execute(array_merge([$personne['id']], $motifs));
    $proche = $requete->fetch(PDO::FETCH_ASSOC);

    return [
        'nom_complet' => nomComplet($personne),
        'photo_url' => $personne['photo_url'],
        'adresse' => $personne['adresse'],
        'telephone' => $personne['telephone'],
        'membre_famille' => $proche === false ? null : [
            'nom_complet' => trim((string) $proche['nom_complet']),
            'contact' => trim((string) $proche['contact']),
            'contact_2' => trim((string) $proche['contact_2']),
            'adresse' => trim((string) $proche['adresse']),
        ],
    ];
}

$methode = $_SERVER['REQUEST_METHOD'] ?? '';

if ($methode === 'OPTIONS') {
    http_response_code(204);
    exit;
}

if ($methode !== 'POST') {
    header('Allow: POST, OPTIONS');
    repondre(405, [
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
    ? trim(preg_replace('/\s+/u', ' ', $valeurBrute) ?? '')
    : '';

if (
    !in_array($type, ['identifiant', 'recherche', 'fiche'], true)
    || $valeur === ''
    || strlen($valeur) > 254
) {
    repondre(400, ['status' => 'error', 'message' => 'Saisie invalide.']);
}

try {
    require __DIR__ . '/config.php';

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $selection = '
        SELECT p.id, p.username, p.nom, p.postnom, p.prenom,
               p.photo_url, p.adresse, p.telephone
        FROM proprietaires p
    ';

    $motifs = $type === 'recherche' ? motifsRecherche($valeur) : [];

    if ($type === 'fiche') {
        $terme = $donnees['terme'] ?? '';
        if (is_string($terme) && strlen($terme) <= 254) {
            $motifs = motifsRecherche(trim($terme));
        }
    }

    $resultats = [];

    if ($type !== 'fiche') {
        $requete = $pdo->prepare(
            $selection . ' WHERE LOWER(p.username) = LOWER(?) LIMIT 2'
        );
        $requete->execute([$valeur]);
        $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);
    }

    if (!$resultats && in_array($type, ['identifiant', 'fiche'], true)) {
        $id = filter_var($valeur, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1],
        ]);

        if ($id !== false) {
            $requete = $pdo->prepare($selection . ' WHERE p.id = ? LIMIT 1');
            $requete->bindValue(1, $id, PDO::PARAM_INT);
            $requete->execute();
            $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);
        }
    }

    if (!$resultats && $type === 'recherche' && $motifs) {
        $conditionTitulaire = conditionsNom(
            "CONCAT_WS(' ', p.nom, p.postnom, p.prenom)",
            $motifs
        );
        $conditionProche = conditionsNom('pr.nom_complet', $motifs);

        $requete = $pdo->prepare(
            $selection . "
            WHERE ($conditionTitulaire)
               OR EXISTS (
                   SELECT 1
                   FROM proches_identite pr
                   WHERE pr.id_proprietaire = p.id
                     AND ($conditionProche)
               )
            ORDER BY p.nom, p.postnom, p.prenom, p.id
            LIMIT 21"
        );

        $requete->execute(array_merge($motifs, $motifs));
        $resultats = $requete->fetchAll(PDO::FETCH_ASSOC);
    }

    if (!$resultats) {
        repondre(404, ['status' => 'not_found']);
    }

    if (count($resultats) === 1) {
        repondre(200, [
            'status' => 'success',
            'personne' => ficheTitulaire($pdo, $resultats[0], $motifs),
        ]);
    }

    $liste = [];
    foreach (array_slice($resultats, 0, 20) as $personne) {
        $liste[] = [
            'id' => (string) $personne['id'],
            'username' => $personne['username'],
            'nom_complet' => nomComplet($personne),
        ];
    }

    repondre(200, [
        'status' => 'success',
        'resultats' => $liste,
        'plus_de_resultats' => count($resultats) > 20,
    ]);
} catch (Throwable $erreur) {
    error_log(
        'IDCONGO recherche publique: type=' . get_class($erreur)
        . ' code=' . $erreur->getCode()
    );

    repondre(503, [
        'status' => 'error',
        'message' => 'La recherche est temporairement indisponible.',
    ]);
}
