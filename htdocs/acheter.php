<?php
ob_start();
session_start();
if (!isset($_SESSION["id_joueur"])) {
    http_response_code(401);
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit;
}

$idUsine = filter_input(INPUT_POST, "id_usine", FILTER_VALIDATE_INT);
$mode = $_POST["mode"] ?? "1";

if (
    !$idUsine || $idUsine < 1 ||
    !in_array($mode, ["1", "10", "max"], true)
) {
    http_response_code(400);
    exit;
}

require "db.php";
require "bonus.php";
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Le solde est lu dans la base (pas envoyé par le navigateur) et la ligne est verrouillée
$pdo->beginTransaction();
$req = $pdo->prepare("SELECT id_partie, tokens FROM partie WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1 FOR UPDATE");
$req->execute([$_SESSION["id_joueur"]]);
$partie = $req->fetch();
$idPartie = (int) ($partie["id_partie"] ?? 0);
$tokens = floor((float) ($partie["tokens"] ?? 0));

if (!$idPartie) {
    $pdo->rollBack();
    http_response_code(404);
    exit;
}

$req = $pdo->prepare("SELECT u.cout_base, COALESCE(p.quantite, 0) AS quantite
                      FROM usine u
                      LEFT JOIN posseder p ON p.id_usine = u.id_usine AND p.id_partie = ?
                      WHERE u.id_usine = ?");
$req->execute([$idPartie, $idUsine]);
$usine = $req->fetch();

if (!$usine) {
    $pdo->rollBack();
    http_response_code(404);
    exit;
}

$bonus = bonus_joueur($pdo, $_SESSION["id_joueur"]);
$base = (float) $usine["cout_base"];
$qteActuelle = (int) $usine["quantite"];
$reduc = (float) ($bonus["cout_reduc"] ?? 0.0);

$coutUnitaire = static function (int $qte) use ($base, $reduc): float {
    $cout = $base * pow(1.15, $qte) * (1.0 - $reduc);
    return is_finite($cout) ? max(1.0, ceil($cout)) : INF;
};

$coutTotal = 0.0;
$nbAchetes = 0;

if ($mode === "1") {
    $coutTotal = $coutUnitaire($qteActuelle);
    if (!is_finite($coutTotal) || $tokens < $coutTotal) {
        $pdo->rollBack();
        http_response_code(400);
        exit;
    }
    $nbAchetes = 1;
} elseif ($mode === "10") {
    for ($i = 0; $i < 10; $i++) {
        $coutTotal += $coutUnitaire($qteActuelle + $i);
    }
    if (!is_finite($coutTotal) || $tokens < $coutTotal) {
        $pdo->rollBack();
        http_response_code(400);
        exit;
    }
    $nbAchetes = 10;
} else {
    while ($nbAchetes < 10000) {
        $c = $coutUnitaire($qteActuelle + $nbAchetes);
        if (!is_finite($c) || $coutTotal + $c > $tokens) {
            break;
        }
        $coutTotal += $c;
        $nbAchetes++;
    }
    if ($nbAchetes === 0) {
        $pdo->rollBack();
        http_response_code(400);
        exit;
    }
}

$nouvelleQte = $qteActuelle + $nbAchetes;
$prochain = $coutUnitaire($nouvelleQte);
$nouveauSolde = max(0.0, floor($tokens - $coutTotal));

try {
    $req = $pdo->prepare("SELECT 1 FROM posseder WHERE id_partie = ? AND id_usine = ?");
    $req->execute([$idPartie, $idUsine]);
    if ($req->fetchColumn()) {
        $req = $pdo->prepare("UPDATE posseder SET quantite = ? WHERE id_partie = ? AND id_usine = ?");
        $req->execute([$nouvelleQte, $idPartie, $idUsine]);
    } else {
        $req = $pdo->prepare("INSERT INTO posseder (id_partie, id_usine, quantite) VALUES (?, ?, ?)");
        $req->execute([$idPartie, $idUsine, $nouvelleQte]);
    }

    $req = $pdo->prepare("UPDATE partie SET tokens = ? WHERE id_partie = ?");
    $req->execute([$nouveauSolde, $idPartie]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    if (ob_get_length()) {
        ob_clean();
    }
    http_response_code(500);
    header("Content-Type: application/json; charset=utf-8");
    echo json_encode(["ok" => false, "erreur" => $e->getMessage()]);
    exit;
}

if (ob_get_length()) {
    ob_clean();
}
header("Content-Type: application/json; charset=utf-8");
echo json_encode([
    "ok" => true,
    "cout" => $coutTotal,
    "quantite" => $nouvelleQte,
    "prochain" => is_finite($prochain) ? $prochain : null,
    "tokens" => $nouveauSolde
]);