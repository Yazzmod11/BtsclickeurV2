<?php
session_start();
if (!isset($_SESSION["id_joueur"]) || $_SERVER["REQUEST_METHOD"] !== "POST") {
    http_response_code(401);
    exit;
}
require "db.php";
require "prestige.php";
require "bonus.php";

try {
    $pdo->beginTransaction();

    $req = $pdo->prepare("SELECT id_partie, tokens FROM partie
                          WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1 FOR UPDATE");
    $req->execute([$_SESSION["id_joueur"]]);
    $partie = $req->fetch();
    if (!$partie) {
        throw new RuntimeException("pas de partie", 400);
    }

    $bonus = bonus_joueur($pdo, $_SESSION["id_joueur"]);
    $depart = (int) $bonus["depart"];

    // On retire les tokens de départ offerts par les compétences : ils ne comptent pas comme progression
    $valeur = valeur_partie($pdo, $partie["id_partie"], (int) $partie["tokens"]) - $depart;
    $points = points_depuis_valeur(max(0, $valeur), 1 + $bonus["prestige_mult"]);
    if ($points < 1) {
        throw new RuntimeException("pas assez de progression", 400);
    }
    $req = $pdo->prepare("UPDATE partie SET points_gagnes = ? WHERE id_partie = ?");
    $req->execute([$points, $partie["id_partie"]]);

    $req = $pdo->prepare("UPDATE joueur SET points_prestige = points_prestige + ? WHERE id_joueur = ?");
    $req->execute([$points, $_SESSION["id_joueur"]]);

    // Le reset crée une nouvelle partie (tokens de départ, aucune usine)
    $req = $pdo->prepare("INSERT INTO partie (id_joueur, tokens) VALUES (?, ?)");
    $req->execute([$_SESSION["id_joueur"], $depart]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code($e->getCode() === 400 ? 400 : 500);
    exit;
}

header("Content-Type: application/json");
echo json_encode(["points" => $points]);
