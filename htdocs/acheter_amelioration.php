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

$idAmelio = filter_input(INPUT_POST, "id_amelioration", FILTER_VALIDATE_INT);

if (!$idAmelio || $idAmelio < 1) {
    http_response_code(400);
    exit;
}

require "db.php";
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

$req = $pdo->prepare("SELECT a.cout, a.id_usine, a.quantite_usine_min, a.id_amelioration_requise,
                             (ac.id_partie IS NOT NULL) AS achetee
                      FROM amelioration a
                      LEFT JOIN acheter ac ON ac.id_amelioration = a.id_amelioration AND ac.id_partie = ?
                      WHERE a.id_amelioration = ?");
$req->execute([$idPartie, $idAmelio]);
$amelio = $req->fetch();

if (!$amelio || $amelio["achetee"]) {
    $pdo->rollBack();
    http_response_code(400);
    exit;
}

if ($amelio["id_amelioration_requise"] !== null) {
    $req = $pdo->prepare("SELECT 1 FROM acheter WHERE id_partie = ? AND id_amelioration = ?");
    $req->execute([$idPartie, (int) $amelio["id_amelioration_requise"]]);
    if (!$req->fetchColumn()) {
        $pdo->rollBack();
        http_response_code(400);
        exit;
    }
}

if ($amelio["id_usine"] !== null && (int) $amelio["quantite_usine_min"] > 0) {
    $req = $pdo->prepare("SELECT COALESCE(quantite, 0) FROM posseder WHERE id_partie = ? AND id_usine = ?");
    $req->execute([$idPartie, (int) $amelio["id_usine"]]);
    if ((int) $req->fetchColumn() < (int) $amelio["quantite_usine_min"]) {
        $pdo->rollBack();
        http_response_code(400);
        exit;
    }
}

$cout = (float) $amelio["cout"];
if (!is_finite($cout) || $tokens < $cout) {
    $pdo->rollBack();
    http_response_code(400);
    exit;
}

$nouveauSolde = max(0.0, floor($tokens - $cout));

try {
    $req = $pdo->prepare("INSERT INTO acheter (id_partie, id_amelioration) VALUES (?, ?)");
    $req->execute([$idPartie, $idAmelio]);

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
    "cout" => $cout,
    "tokens" => $nouveauSolde
]);