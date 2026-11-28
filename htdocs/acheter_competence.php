<?php
session_start();
if (!isset($_SESSION["id_joueur"]) || $_SERVER["REQUEST_METHOD"] !== "POST") {
    header("Location: connexion.php");
    exit;
}
require "db.php";

$id_competence = filter_input(INPUT_POST, "id_competence", FILTER_VALIDATE_INT);

try {
    if (!$id_competence) {
        throw new RuntimeException("invalide");
    }
    $pdo->beginTransaction();

    // Verrouille le joueur pour éviter deux achats simultanés
    $req = $pdo->prepare("SELECT points_prestige FROM joueur WHERE id_joueur = ? FOR UPDATE");
    $req->execute([$_SESSION["id_joueur"]]);
    $points = (int) $req->fetchColumn();

    $req = $pdo->prepare("SELECT cout_points, id_competence_requise FROM competence WHERE id_competence = ?");
    $req->execute([$id_competence]);
    $c = $req->fetch();
    if (!$c) {
        throw new RuntimeException("introuvable");
    }

    $req = $pdo->prepare("SELECT 1 FROM debloquer WHERE id_joueur = ? AND id_competence = ?");
    $req->execute([$_SESSION["id_joueur"], $id_competence]);
    if ($req->fetch()) {
        throw new RuntimeException("déjà acquise");
    }

    if ($c["id_competence_requise"] !== null) {
        $req->execute([$_SESSION["id_joueur"], $c["id_competence_requise"]]);
        if (!$req->fetch()) {
            throw new RuntimeException("prérequis manquant");
        }
    }

    if ($points < $c["cout_points"]) {
        throw new RuntimeException("pas assez de points");
    }

    $req = $pdo->prepare("INSERT INTO debloquer (id_joueur, id_competence) VALUES (?, ?)");
    $req->execute([$_SESSION["id_joueur"], $id_competence]);
    $req = $pdo->prepare("UPDATE joueur SET points_prestige = points_prestige - ? WHERE id_joueur = ?");
    $req->execute([$c["cout_points"], $_SESSION["id_joueur"]]);

    $pdo->commit();
    header("Location: competences.php?ok=1");
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    header("Location: competences.php?erreur=1");
}
exit;
