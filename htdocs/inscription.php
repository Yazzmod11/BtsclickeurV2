<?php
require "db.php";
$message = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $pseudo = trim($_POST["pseudo"] ?? "");
    $mdp = $_POST["mdp"] ?? "";

    if ($pseudo === "" || mb_strlen($pseudo) > 50 || strlen($mdp) < 6) {
        $message = "Pseudo obligatoire et mot de passe de 6 caractères minimum.";
    } else {
        $req = $pdo->prepare("SELECT id_joueur FROM joueur WHERE pseudo = ?");
        $req->execute([$pseudo]);

        if ($req->fetch()) {
            $message = "Ce pseudo est déjà pris.";
        } else {
            $req = $pdo->prepare("INSERT INTO joueur (pseudo, mot_de_passe) VALUES (?, ?)");
            $req->execute([$pseudo, password_hash($mdp, PASSWORD_DEFAULT)]);
            header("Location: connexion.php");
            exit;
        }
    }
}
?>
<!DOCTYPE html>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<link rel="stylesheet" href="style.css">
<body class="auth">
<h1>Inscription</h1>
<p><?= $message ?></p>
<form method="post">
    <input name="pseudo" placeholder="Pseudo" required>
    <input name="mdp" type="password" placeholder="Mot de passe" required>
    <button>S'inscrire</button>
</form>
<a href="connexion.php">J'ai déjà un compte</a>