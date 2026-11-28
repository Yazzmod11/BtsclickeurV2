<?php
session_start();
require "db.php";
$message = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $req = $pdo->prepare("SELECT * FROM joueur WHERE pseudo = ?");
    $req->execute([trim($_POST["pseudo"] ?? "")]);
    $joueur = $req->fetch();

    if ($joueur && password_verify($_POST["mdp"] ?? "", $joueur["mot_de_passe"])) {
        session_regenerate_id(true);
        $_SESSION["id_joueur"] = $joueur["id_joueur"];
        $_SESSION["pseudo"] = $joueur["pseudo"];
        header("Location: index.php");
        exit;
    }
    $message = "Pseudo ou mot de passe incorrect.";
}
?>
<!DOCTYPE html>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="style.css">
<body class="auth">
<h1>Connexion</h1>
<p><?= $message ?></p>
<form method="post">
    <input name="pseudo" placeholder="Pseudo" required>
    <input name="mdp" type="password" placeholder="Mot de passe" required>
    <button>Se connecter</button>
</form>
<a href="inscription.php">Créer un compte</a>