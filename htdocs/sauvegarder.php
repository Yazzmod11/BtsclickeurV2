<?php
session_start();
if (!isset($_SESSION["id_joueur"])) {
    http_response_code(401);
    exit;
}
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(405);
    exit;
}

// On reçoit la DIFFÉRENCE depuis la dernière sauvegarde, pas le solde total :
// les gains des mini-jeux ouverts dans un autre onglet ne sont plus écrasés.
$delta = filter_input(INPUT_POST, "delta", FILTER_VALIDATE_FLOAT);
$idPartieClient = filter_input(INPUT_POST, "id_partie", FILTER_VALIDATE_INT);
if ($delta === false || $delta === null || !is_finite($delta) || !$idPartieClient) {
    http_response_code(400);
    exit;
}

require "db.php";
require "anticheat.php";

$req = $pdo->prepare("SELECT id_partie FROM partie WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1");
$req->execute([$_SESSION["id_joueur"]]);
$idPartie = (int) $req->fetchColumn();

// Onglet resté ouvert sur une ancienne partie (avant un reset)
if ($idPartie !== $idPartieClient) {
    http_response_code(409);
    exit;
}

// Anti-triche : le gain ne peut pas dépasser ce que le joueur peut produire
// dans le temps écoulé depuis la dernière sauvegarde (calculé côté serveur).
$maintenant = microtime(true);
$dernier = $_SESSION["derniere_sauvegarde"][$idPartie] ?? null;
$ecoule = $dernier === null ? 600.0 : max(1.0, $maintenant - $dernier); // 1re sauvegarde de la session : marge de 10 min
$_SESSION["derniere_sauvegarde"] = [$idPartie => $maintenant];

$plafond = gain_max_par_seconde($pdo, (int) $_SESSION["id_joueur"], $idPartie) * $ecoule * 1.5 + 1000;
if ($delta > $plafond) {
    $delta = $plafond;
}

$req = $pdo->prepare("UPDATE partie SET tokens = GREATEST(0, tokens + ?) WHERE id_partie = ?");
$req->execute([floor($delta), $idPartie]);

$req = $pdo->prepare("SELECT tokens FROM partie WHERE id_partie = ?");
$req->execute([$idPartie]);

header("Content-Type: application/json; charset=utf-8");
echo json_encode(["ok" => true, "tokens" => (float) $req->fetchColumn()]);
