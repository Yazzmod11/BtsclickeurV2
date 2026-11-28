<?php
ob_start();
session_start();
if (!isset($_SESSION["id_joueur"])) {
    header("Location: connexion.php");
    exit;
}
require "db.php";
require "minijeux.php";
require "vip_helper.php";

const ID_MINIJEU = 2;

const CRYPTO_COURS_BASE = 30000.0;
const CRYPTO_COURS_MIN = 1000.0;
const CRYPTO_FRAIS = 0.01;
const CRYPTO_HISTO = 180;

// Indice du marché Flappy (100 % en pièces Flappy, aucun token utilisé)
const FLAPPY_COURS_BASE = 1000.0;
const FLAPPY_COURS_MIN = 100.0;
const FLAPPY_PIECES_MAX = 1000000000000;
const FLAPPY_ECHELLE_UNITES = 1000000;

$monnaie = ($_POST["monnaie"] ?? "btc") === "flappy" ? "flappy" : "btc";

// Tables du marché Flappy (créées hors transaction)
$pdo->exec("CREATE TABLE IF NOT EXISTS flappy_profil (
    id_joueur INT NOT NULL PRIMARY KEY,
    pieces BIGINT NOT NULL DEFAULT 0,
    meilleur_score INT NOT NULL DEFAULT 0,
    upg_aimant TINYINT NOT NULL DEFAULT 0,
    upg_bouclier TINYINT NOT NULL DEFAULT 0,
    upg_taille TINYINT NOT NULL DEFAULT 0,
    upg_multi TINYINT NOT NULL DEFAULT 0,
    upg_aero TINYINT NOT NULL DEFAULT 0,
    inventaire_json TEXT NULL,
    shop_json TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE IF NOT EXISTS crypto_flappy (
    id_joueur INT NOT NULL PRIMARY KEY,
    cours DOUBLE NOT NULL,
    tendance DOUBLE NOT NULL DEFAULT 0,
    dernier_tick BIGINT NOT NULL,
    historique MEDIUMTEXT NOT NULL,
    investi DOUBLE NOT NULL DEFAULT 0,
    achetees BIGINT NOT NULL DEFAULT 0
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function tick_marche(float $cours, float $tendance, float $base = CRYPTO_COURS_BASE, float $min = CRYPTO_COURS_MIN): array {
    $bruit = random_int(-1000, 1000) / 1000;
    $tendance = $tendance * 0.9 + $bruit * 0.002;
    $rappel = (log($base) - log($cours)) * 0.0005;
    $choc = random_int(1, 100) <= 3 ? (random_int(-1000, 1000) / 1000) * 0.03 : 0.0;
    $cours = max($min, $cours * exp($tendance + $bruit * 0.006 + $rappel + $choc));
    return [$cours, $tendance];
}

function avancer_marche(PDO $pdo, int $id_partie): array {
    $req = $pdo->prepare("SELECT cours, tendance, dernier_tick, historique FROM crypto_marche WHERE id_partie = ? FOR UPDATE");
    $req->execute([$id_partie]);
    $m = $req->fetch();
    $maintenant = time();

    if ($m) {
        $cours = (float) $m["cours"];
        $tendance = (float) $m["tendance"];
        $histo = json_decode($m["historique"], true) ?: [round($cours, 2)];
        $nb = min(max(0, $maintenant - (int) $m["dernier_tick"]), CRYPTO_HISTO);
    } else {
        $cours = CRYPTO_COURS_BASE;
        $tendance = 0.0;
        $histo = [round($cours, 2)];
        $nb = 120;
    }

    for ($i = 0; $i < $nb; $i++) {
        [$cours, $tendance] = tick_marche($cours, $tendance);
        $histo[] = round($cours, 2);
    }
    $histo = array_slice($histo, -CRYPTO_HISTO);

    if ($nb > 0 || !$m) {
        $req = $pdo->prepare("INSERT INTO crypto_marche (id_partie, cours, tendance, dernier_tick, historique)
                              VALUES (?, ?, ?, ?, ?)
                              ON DUPLICATE KEY UPDATE cours = VALUES(cours), tendance = VALUES(tendance),
                                                      dernier_tick = VALUES(dernier_tick), historique = VALUES(historique)");
        $req->execute([$id_partie, $cours, $tendance, $maintenant, json_encode($histo)]);
    }
    return ["cours" => round($cours, 2), "historique" => $histo];
}

function avancer_marche_flappy(PDO $pdo, int $id_joueur): array {
    $maintenant = time();
    $req = $pdo->prepare("INSERT IGNORE INTO crypto_flappy (id_joueur, cours, tendance, dernier_tick, historique)
                          VALUES (?, ?, 0, ?, '[]')");
    $req->execute([$id_joueur, FLAPPY_COURS_BASE, $maintenant - 120]);

    $req = $pdo->prepare("SELECT * FROM crypto_flappy WHERE id_joueur = ? FOR UPDATE");
    $req->execute([$id_joueur]);
    $m = $req->fetch();

    $cours = (float) $m["cours"];
    $tendance = (float) $m["tendance"];
    $histo = json_decode($m["historique"], true) ?: [round($cours, 2)];
    $nb = min(max(0, $maintenant - (int) $m["dernier_tick"]), CRYPTO_HISTO);

    for ($i = 0; $i < $nb; $i++) {
        [$cours, $tendance] = tick_marche($cours, $tendance, FLAPPY_COURS_BASE, FLAPPY_COURS_MIN);
        $histo[] = round($cours, 2);
    }
    $histo = array_slice($histo, -CRYPTO_HISTO);

    if ($nb > 0) {
        $req = $pdo->prepare("UPDATE crypto_flappy SET cours = ?, tendance = ?, dernier_tick = ?, historique = ? WHERE id_joueur = ?");
        $req->execute([$cours, $tendance, $maintenant, json_encode($histo), $id_joueur]);
    }
    return ["cours" => round($cours, 2), "historique" => $histo];
}

// Portefeuille Flappy : pièces disponibles + position ouverte en pièces Flappy
function portefeuille_flappy(PDO $pdo, int $id_joueur): array {
    $req = $pdo->prepare("INSERT IGNORE INTO flappy_profil (id_joueur) VALUES (?)");
    $req->execute([$id_joueur]);
    $req = $pdo->prepare("SELECT pieces FROM flappy_profil WHERE id_joueur = ? FOR UPDATE");
    $req->execute([$id_joueur]);
    $pieces = (int) $req->fetchColumn();

    $req = $pdo->prepare("SELECT investi, achetees FROM crypto_flappy WHERE id_joueur = ?");
    $req->execute([$id_joueur]);
    $c = $req->fetch() ?: ["investi" => 0, "achetees" => 0];
    $unites = (int) $c["achetees"];
    $investi = (float) $c["investi"];

    return ["pieces" => $pieces, "unites" => $unites, "investi" => $investi];
}

function etat_crypto(PDO $pdo, int $id_partie, array $marche, string $monnaie, int $id_joueur): array {
    $req = $pdo->prepare("SELECT tokens FROM partie WHERE id_partie = ?");
    $req->execute([$id_partie]);
    $tokens = floor((float) $req->fetchColumn());
    $frais = CRYPTO_FRAIS * vip_bonus($pdo, $id_partie)["crypto_frais_mult"];

    $req = $pdo->prepare("SELECT meilleur_score FROM jouer WHERE id_partie = ? AND id_minijeu = ?");
    $req->execute([$id_partie, ID_MINIJEU]);
    $meilleur = floor((float) $req->fetchColumn());

    if ($monnaie === "flappy") {
        $f = portefeuille_flappy($pdo, $id_joueur);
        $parts = $f["unites"] / FLAPPY_ECHELLE_UNITES;
        $valeur = floor($parts * $marche["cours"] * (1 - $frais));
        return [
            "monnaie" => "flappy",
            "achetees" => round($parts, 6),
            "cours" => $marche["cours"],
            "historique" => $marche["historique"],
            "tokens" => $tokens,
            "pieces_dispo" => $f["pieces"],
            "coins" => round($f["investi"], 0),
            "valeur" => $valeur,
            "investi" => round($f["investi"], 2),
            "meilleur" => $meilleur,
            "frais" => $frais
        ];
    }

    $req = $pdo->prepare("SELECT coins, investi FROM crypto_portefeuille WHERE id_partie = ?");
    $req->execute([$id_partie]);
    $p = $req->fetch() ?: ["coins" => 0, "investi" => 0];
    $coins = (float) $p["coins"];

    return [
        "monnaie" => "btc",
        "achetees" => round($coins, 6),
        "cours" => $marche["cours"],
        "historique" => $marche["historique"],
        "tokens" => $tokens,
        "pieces_dispo" => 0,
        "coins" => round($coins, 6),
        "valeur" => floor($coins * $marche["cours"] * (1 - $frais)),
        "investi" => round((float) $p["investi"], 2),
        "meilleur" => $meilleur,
        "frais" => $frais
    ];
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST["action"] ?? "";

    try {
        $pdo->beginTransaction();

        $req = $pdo->prepare("SELECT id_partie, tokens FROM partie
                              WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1 FOR UPDATE");
        $req->execute([$_SESSION["id_joueur"]]);
        $partie = $req->fetch();
        if (!$partie) {
            throw new RuntimeException("Pas de partie.", 400);
        }
        $id_partie = (int) $partie["id_partie"];
        $tokens = floor((float) $partie["tokens"]);

        $mj = minijeu_infos($pdo, $id_partie, ID_MINIJEU);
        if (!$mj || !$mj["debloque"]) {
            throw new RuntimeException("Mini-jeu verrouillé.", 403);
        }

        $vip = vip_bonus($pdo, $id_partie);
        $frais = CRYPTO_FRAIS * $vip["crypto_frais_mult"];
        $info = "";
        $id_joueur = (int) $_SESSION["id_joueur"];

        if (!in_array($action, ["etat", "acheter", "vendre"], true)) {
            throw new RuntimeException("Action inconnue.", 400);
        }
        $pct = 0;
        if ($action !== "etat") {
            $pct = filter_input(INPUT_POST, "pourcentage", FILTER_VALIDATE_INT);
            if (!$pct || $pct < 1 || $pct > 100) {
                throw new RuntimeException("Pourcentage invalide.", 400);
            }
        }

        $noter_profit = static function (float $profit) use ($pdo, $id_partie): void {
            if ($profit <= 0) {
                return;
            }
            $req = $pdo->prepare("INSERT INTO jouer (id_partie, id_minijeu, meilleur_score, dernier_jeu)
                                  VALUES (?, ?, ?, NOW())
                                  ON DUPLICATE KEY UPDATE meilleur_score = GREATEST(meilleur_score, VALUES(meilleur_score)),
                                                          dernier_jeu = NOW()");
            $req->execute([$id_partie, ID_MINIJEU, min($profit, 2147483647)]);
        };

        if ($monnaie === "flappy") {
            // 100 % en pièces Flappy : aucun token n'est dépensé ni crédité
            $marche = avancer_marche_flappy($pdo, $id_joueur);
            $cours = $marche["cours"];
            $f = portefeuille_flappy($pdo, $id_joueur);
            $pieces = $f["pieces"];
            $unites = $f["unites"];
            $investi = $f["investi"];

            if ($action === "acheter") {
                $mise = $pct >= 100 ? $pieces : (int) floor($pieces * $pct / 100);
                if ($mise < 1) {
                    throw new RuntimeException("Tu n'as pas assez de pièces Flappy.", 400);
                }
                $nouvelles_unites = (int) round(($mise * (1 - $frais) / $cours) * FLAPPY_ECHELLE_UNITES);
                if ($nouvelles_unites < 1) {
                    throw new RuntimeException("Mise trop faible pour ce cours.", 400);
                }
                $pieces -= $mise;
                $unites += $nouvelles_unites;
                $investi += $mise;
                $info = "Mise : " . number_format($mise, 0, ",", " ") . " pièces Flappy engagées sur le marché.";
            } elseif ($action === "vendre") {
                if ($unites < 1) {
                    throw new RuntimeException("Aucune pièce Flappy engagée à vendre.", 400);
                }
                $unites_vendues = $pct >= 100 ? $unites : (int) floor($unites * $pct / 100);
                if ($unites_vendues < 1) {
                    $unites_vendues = $unites;
                }
                $part_investie = $pct >= 100 ? $investi : $investi * ($unites_vendues / $unites);
                $recu = (int) floor(($unites_vendues / FLAPPY_ECHELLE_UNITES) * $cours * (1 - $frais));
                $profit = $recu - (int) floor($part_investie);

                if ($profit > 0) {
                    $bonus_vip = (int) floor($profit * ($vip["crypto_profit_mult"] - 1));
                    $recu += $bonus_vip;
                    $profit += $bonus_vip;
                }

                $recu = min($recu, max(0, FLAPPY_PIECES_MAX - $pieces));
                $pieces += $recu;
                $unites -= $unites_vendues;
                $investi = $unites <= 0 ? 0.0 : max(0.0, $investi - $part_investie);
                $noter_profit($profit);

                $info = "Vente : +" . number_format($recu, 0, ",", " ") . " pièces Flappy (" .
                        ($profit >= 0 ? "profit +" : "perte ") . number_format($profit, 0, ",", " ") . ").";
            }

            if ($action !== "etat") {
                $req = $pdo->prepare("UPDATE flappy_profil SET pieces = ? WHERE id_joueur = ?");
                $req->execute([$pieces, $id_joueur]);
                $req = $pdo->prepare("UPDATE crypto_flappy SET investi = ?, achetees = ? WHERE id_joueur = ?");
                $req->execute([$investi, $unites, $id_joueur]);
            }
        } else {
            $marche = avancer_marche($pdo, $id_partie);
            $cours = $marche["cours"];

            $req = $pdo->prepare("INSERT IGNORE INTO crypto_portefeuille (id_partie, coins, investi) VALUES (?, 0, 0)");
            $req->execute([$id_partie]);
            $req = $pdo->prepare("SELECT coins, investi FROM crypto_portefeuille WHERE id_partie = ? FOR UPDATE");
            $req->execute([$id_partie]);
            $p = $req->fetch();
            $coins = (float) $p["coins"];
            $investi = (float) $p["investi"];

            if ($action === "acheter") {
                $depense = floor($tokens * $pct / 100);
                if (!is_finite($depense) || $depense < 1) {
                    throw new RuntimeException("Pas assez de tokens.", 400);
                }
                $req = $pdo->prepare("UPDATE partie SET tokens = tokens - ? WHERE id_partie = ? AND tokens >= ?");
                $req->execute([$depense, $id_partie, $depense]);
                if ($req->rowCount() === 0) {
                    throw new RuntimeException("Pas assez de tokens.", 400);
                }
                $achetes = $depense * (1 - $frais) / $cours;
                $coins += $achetes;
                $investi += $depense;
                $info = "Achat : " . number_format($depense, 0, ",", " ") . " tokens pour " . rtrim(rtrim(number_format($achetes, 6, ",", " "), "0"), ",") . " coins.";
            } elseif ($action === "vendre") {
                if ($coins <= 0.000001) {
                    throw new RuntimeException("Tu n'as aucun coin à vendre.", 400);
                }
                $vendus = $pct >= 100 ? $coins : $coins * $pct / 100;
                $recu = floor($vendus * $cours * (1 - $frais));
                $part_investie = $pct >= 100 ? $investi : $investi * ($vendus / $coins);
                if ($recu > $part_investie) {
                    $recu += floor(($recu - $part_investie) * ($vip["crypto_profit_mult"] - 1));
                }

                $req = $pdo->prepare("UPDATE partie SET tokens = tokens + ? WHERE id_partie = ?");
                $req->execute([$recu, $id_partie]);

                $coins = $pct >= 100 ? 0.0 : $coins - $vendus;
                $investi = $pct >= 100 ? 0.0 : $investi - $part_investie;
                $profit = floor($recu - $part_investie);

                $noter_profit($profit);
                $info = "Vente : +" . number_format($recu, 0, ",", " ") . " tokens (" .
                        ($profit >= 0 ? "profit +" : "perte ") . number_format($profit, 0, ",", " ") . ").";
            }

            if ($action !== "etat") {
                $req = $pdo->prepare("UPDATE crypto_portefeuille SET coins = ?, investi = ? WHERE id_partie = ?");
                $req->execute([$coins, $investi, $id_partie]);
            }
        }

        $etat = etat_crypto($pdo, $id_partie, $marche, $monnaie, $id_joueur);
        $pdo->commit();
        if (ob_get_length()) {
            ob_clean();
        }
        header("Content-Type: application/json; charset=utf-8");
        echo json_encode(["etat" => $etat, "info" => $info]);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (ob_get_length()) {
            ob_clean();
        }
        header("Content-Type: application/json; charset=utf-8");
        if ($e instanceof PDOException && $e->getCode() === "42S02") {
            http_response_code(500);
            echo json_encode(["erreur" => "Tables du trading manquantes : lance le script crypto.sql dans phpMyAdmin."]);
            exit;
        }
        $code = (int) $e->getCode();
        http_response_code(in_array($code, [400, 403, 429], true) ? $code : 500);
        echo json_encode(["erreur" => $e->getMessage()]);
        exit;
    }
}

$req = $pdo->prepare("SELECT id_partie FROM partie WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1");
$req->execute([$_SESSION["id_joueur"]]);
$id_partie = (int) $req->fetchColumn();
$mj = $id_partie ? minijeu_infos($pdo, $id_partie, ID_MINIJEU) : null;
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Trading crypto - BTSClickeur</title>
    <script src="sons.js"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Press+Start+2P&display=swap');
        * { box-sizing: border-box; }
        body { margin: 0; padding: 12px 14px 32px; background: #0a0b10; color: #e2e8f0;
               font-family: 'Press Start 2P', monospace; text-align: center; line-height: 1.5; }
        .page { max-width: 980px; margin: 0 auto; }
        .header-crt { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 14px; }
        .header-crt a, .btn-crt { color: #38bdf8; text-decoration: none; background: #141926; border: 2px solid #334155; padding: 8px 12px;
               border-radius: 8px; font-family: inherit; font-size: .65rem; cursor: pointer; }
        .header-crt a:hover, .btn-crt:hover { border-color: #38bdf8; }
        h1 { color: #4ade80; text-shadow: 2px 0 #ef4444, -2px 0 #38bdf8; font-size: 1rem; margin: 0; }
        .message-bloc { background: #121724; border: 3px solid #2e3a52; border-radius: 16px; padding: 22px; font-size: .7rem; }

        .barre-monnaie { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 12px; }
        .menu-monnaie { position: relative; text-align: left; }
        .menu-monnaie > button { display: flex; align-items: center; gap: 9px; color: #facc15; border-color: #ca8a04; }
        .liste-monnaie { display: none; position: absolute; top: calc(100% + 6px); left: 0; z-index: 30; min-width: 250px;
               background: #121724; border: 3px solid #ca8a04; border-radius: 10px; padding: 6px; }
        .liste-monnaie.ouverte { display: block; }
        .liste-monnaie button { display: flex; align-items: center; gap: 10px; width: 100%; background: none; border: 0; color: #e2e8f0;
               font-family: inherit; font-size: .62rem; padding: 11px 8px; cursor: pointer; text-align: left; border-radius: 6px; }
        .liste-monnaie button:hover, .liste-monnaie button.actif { background: #1e293b; color: #facc15; }
        .px { width: 18px; height: 18px; image-rendering: pixelated; shape-rendering: crispEdges; flex-shrink: 0; }
        #meilleur { font-size: .55rem; color: #38bdf8; }

        .tv-boitier { background: linear-gradient(145deg, #2b2d38, #181a22); padding: 14px; border-radius: 26px; border: 4px solid #3f4454;
               box-shadow: 0 20px 45px rgba(0,0,0,.85), inset 0 2px 6px rgba(255,255,255,.12); }
        .tv-ecran { position: relative; border-radius: 20px; overflow: hidden; border: 6px solid #090a0f; background: #0b1120; }
        .entete-cours { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: flex-end; gap: 8px; padding: 14px 16px 6px; text-align: left; }
        #nom-monnaie { font-size: .55rem; color: #94a3b8; }
        #prix { font-size: 1.5rem; text-shadow: 3px 3px 0 #000; }
        #variation { font-size: .62rem; }
        .haut { color: #22c55e; }
        .bas { color: #ef4444; }
        #courbe { display: block; width: 100%; height: 340px; image-rendering: pixelated; }
        .crt-overlay { position: absolute; inset: 0; pointer-events: none;
               background: linear-gradient(rgba(18,16,16,0) 50%, rgba(0,0,0,.34) 50%), radial-gradient(circle at center, transparent 68%, rgba(0,0,0,.45) 100%);
               background-size: 100% 4px, 100% 100%; box-shadow: inset 0 0 24px rgba(56,189,248,.14); animation: flicker .14s infinite alternate; }
        .crt-overlay.off { display: none; }
        @keyframes flicker { from { opacity: .94; } to { opacity: 1; } }
        @media (prefers-reduced-motion: reduce) { .crt-overlay { animation: none; } }
        .tv-bas { display: flex; justify-content: space-between; padding: 10px 8px 0; font-size: .52rem; color: #94a3b8; }
        .led { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #22c55e; box-shadow: 0 0 10px #22c55e; margin-right: 6px; }

        #stats { display: grid; grid-template-columns: repeat(4, 1fr); gap: 10px; margin: 14px 0; }
        #stats > div { background: #121724; border: 3px solid #2e3a52; border-radius: 12px; padding: 10px 6px; }
        .lib { font-size: .48rem; color: #94a3b8; margin-bottom: 6px; }
        .val { font-size: .62rem; color: #facc15; overflow-wrap: anywhere; }
        .val.haut { color: #22c55e; }
        .val.bas { color: #ef4444; }
        .ordres { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .groupe { background: #121724; border: 3px solid #2e3a52; border-radius: 16px; padding: 12px; }
        .groupe h3 { margin: 0 0 10px; font-size: .62rem; }
        .ordres button { font-family: inherit; font-size: .65rem; color: #fff; padding: 12px 14px; margin: 3px; border-radius: 8px; border: 2px solid; cursor: pointer; }
        .ordres button:active:not(:disabled) { transform: translateY(3px); }
        .achat { background: #166534; border-color: #4ade80 !important; box-shadow: 0 4px 0 #052e16; }
        .vente { background: #991b1b; border-color: #fca5a5 !important; box-shadow: 0 4px 0 #450a0a; }
        .ordres button:disabled { opacity: .4; cursor: default; }
        #message { min-height: 2em; margin-top: 14px; color: #facc15; font-size: .6rem; }
        .aide { font-size: .5rem; color: #64748b; }
        @media (max-width: 640px) {
            #stats { grid-template-columns: 1fr 1fr; }
            .ordres { grid-template-columns: 1fr; }
            #courbe { height: 260px; }
        }
    </style>
</head>
<body>
<div class="page">
    <div class="header-crt">
        <a href="index.php">← RETOUR AU JEU</a>
        <h1>TRADING BTS</h1>
        <button type="button" class="btn-crt" id="toggle-crt">CRT : ON</button>
    </div>

<?php if (!$mj): ?>
    <p class="message-bloc">Ce mini-jeu n'est pas installé dans la table <b>minijeu</b>.</p>
<?php elseif (!$mj["debloque"]): ?>
    <p class="message-bloc">VERROUILLÉ : possède <?= (int) $mj["quantite_min"] ?> × <?= htmlspecialchars($mj["usine_nom"]) ?>
       (tu en as <?= (int) $mj["possede"] ?>) dans la partie en cours.</p>
<?php else: ?>
    <div class="barre-monnaie">
        <div class="menu-monnaie">
            <button type="button" class="btn-crt" id="btn-monnaie" aria-haspopup="true" aria-expanded="false"></button>
            <div class="liste-monnaie" id="liste-monnaie"></div>
        </div>
        <div id="meilleur"></div>
    </div>

    <div class="tv-boitier">
        <div class="tv-ecran">
            <div class="entete-cours">
                <div>
                    <div id="nom-monnaie"></div>
                    <div id="prix">...</div>
                </div>
                <div id="variation"></div>
            </div>
            <canvas id="courbe"></canvas>
            <div class="crt-overlay" id="crt-overlay"></div>
        </div>
        <div class="tv-bas"><span><span class="led"></span>EN DIRECT</span><span>FRAIS : <span id="frais">-</span> %</span></div>
    </div>

    <div id="stats">
        <div><div class="lib" id="l-tokens">TOKENS</div><div class="val" id="s-tokens">-</div></div>
        <div><div class="lib" id="l-coins">COINS</div><div class="val" id="s-coins">-</div></div>
        <div><div class="lib">VALEUR</div><div class="val" id="s-valeur">-</div></div>
        <div><div class="lib">PROFIT / PERTE</div><div class="val" id="s-pl">-</div></div>
    </div>

    <div class="ordres">
        <div class="groupe">
            <h3 class="haut" id="t-acheter">ACHETER</h3>
            <button class="achat" data-action="acheter" data-pct="25">25%</button>
            <button class="achat" data-action="acheter" data-pct="50">50%</button>
            <button class="achat" data-action="acheter" data-pct="100">TOUT</button>
        </div>
        <div class="groupe">
            <h3 class="bas" id="t-vendre">VENDRE</h3>
            <button class="vente" data-action="vendre" data-pct="25">25%</button>
            <button class="vente" data-action="vendre" data-pct="50">50%</button>
            <button class="vente" data-action="vendre" data-pct="100">TOUT</button>
        </div>
    </div>
    <div id="message"></div>
    <p class="aide" id="aide"></p>
<?php endif; ?>
</div>

<script>
    const CLE_CRT = "bts_trading_crt";
    const overlay = document.getElementById("crt-overlay");
    const btnCrt = document.getElementById("toggle-crt");
    let crtActif = localStorage.getItem(CLE_CRT) !== "0";
    function majCrt() {
        btnCrt.textContent = "CRT : " + (crtActif ? "ON" : "OFF");
        if (overlay) overlay.classList.toggle("off", !crtActif);
    }
    btnCrt.addEventListener("click", () => { crtActif = !crtActif; localStorage.setItem(CLE_CRT, crtActif ? "1" : "0"); majCrt(); });
    majCrt();
</script>

<?php if ($mj && $mj["debloque"]): ?>
<script>
    const icone = (fond, motif) => '<svg class="px" viewBox="0 0 9 9"><path fill="' + fond + '" d="M2 0h5v1h1v1h1v5H8v1H7v1H2V8H1V7H0V2h1V1h1z"/><path fill="#111827" d="' + motif + '"/></svg>';
    const MONNAIES = {
        btc: {
            nom: "BITCOIN", paire: "FAUX BITCOIN · TOKENS PAR COIN",
            libSolde: "TOKENS", unite: "MES BTC", decimales: 4,
            titreAchat: "ACHETER", titreVente: "VENDRE",
            icone: icone("#f7931a", "M3 2h3v1h1v1H6v1h1v1H6v1H3zM4 3v1h2V3zM4 5v1h2V5z"),
            aide: "Tu échanges de vrais tokens contre des bitcoins fictifs. Tu peux perdre des tokens."
        },
        flappy: {
            nom: "PIÈCE FLAPPY", paire: "MARCHÉ FLAPPY · INDICE EN PIÈCES FLAPPY",
            libSolde: "PIÈCES DISPO", unite: "PIÈCES MISÉES", decimales: 0,
            titreAchat: "MISER (PIÈCES)", titreVente: "ENCAISSER",
            icone: icone("#facc15", "M3 2h3v1H4v1h2v1H4v2H3z"),
            aide: "100 % en pièces Flappy : mise tes pièces gagnées dans Flappy BTS et encaisse tes gains en pièces Flappy (aucun token utilisé)."
        }
    };

    const CLE_MONNAIE = "bts_trading_monnaie";
    let monnaie = localStorage.getItem(CLE_MONNAIE) === "flappy" ? "flappy" : "btc";
    let etat = null, seq = 0, appliquee = 0, enAttente = 0;

    const canvas = document.getElementById("courbe");
    const ctx = canvas.getContext("2d");
    const msgEl = document.getElementById("message");
    const btnMonnaie = document.getElementById("btn-monnaie");
    const liste = document.getElementById("liste-monnaie");
    const $ = id => document.getElementById(id);

    const CLE_FORMAT_COURT = "bts_format_court_" + <?= json_encode($_SESSION["pseudo"] ?? "") ?>;
    const formatCourtActif = localStorage.getItem(CLE_FORMAT_COURT) !== "0";
    const ECHELLES = [[1e30, "quintillion"], [1e27, "quadrilliard"], [1e24, "quadrillion"], [1e21, "trilliard"],
                      [1e18, "trillion"], [1e15, "billiard"], [1e12, "billion"], [1e9, "milliard"], [1e6, "million"]];

    function fr(n, d = 0) {
        const num = Number(n);
        if (!Number.isFinite(num)) return "0";
        if (formatCourtActif && Math.abs(num) >= 1e6) {
            for (const [seuil, mot] of ECHELLES) {
                if (Math.abs(num) >= seuil) {
                    const val = num / seuil;
                    return val.toLocaleString("fr-FR", { maximumFractionDigits: 2 }) + " " + mot + (Math.abs(val) < 2 ? "" : "s");
                }
            }
        }
        return (d === 0 ? Math.trunc(num) : num).toLocaleString("fr-FR", { minimumFractionDigits: d, maximumFractionDigits: d });
    }

    function majMenu() {
        const cfg = MONNAIES[monnaie];
        btnMonnaie.innerHTML = cfg.icone + "<span>" + cfg.nom + " ▼</span>";
        liste.innerHTML = Object.entries(MONNAIES).map(([cle, m]) =>
            '<button type="button" data-monnaie="' + cle + '" class="' + (cle === monnaie ? "actif" : "") + '">' + m.icone + "<span>" + m.nom + "</span></button>").join("");
        $("nom-monnaie").textContent = cfg.paire;
        $("l-tokens").textContent = cfg.libSolde;
        $("l-coins").textContent = cfg.unite;
        $("t-acheter").textContent = cfg.titreAchat;
        $("t-vendre").textContent = cfg.titreVente;
        $("aide").textContent = cfg.aide;
    }
    function ouvrirMenu(ouvert) {
        liste.classList.toggle("ouverte", ouvert);
        btnMonnaie.setAttribute("aria-expanded", ouvert);
    }
    btnMonnaie.addEventListener("click", e => { e.stopPropagation(); ouvrirMenu(!liste.classList.contains("ouverte")); });
    document.addEventListener("click", () => ouvrirMenu(false));
    document.addEventListener("keydown", e => { if (e.key === "Escape") ouvrirMenu(false); });
    liste.addEventListener("click", e => {
        const b = e.target.closest("button[data-monnaie]");
        if (!b || b.dataset.monnaie === monnaie) return;
        monnaie = b.dataset.monnaie;
        localStorage.setItem(CLE_MONNAIE, monnaie);
        etat = null;
        msgEl.textContent = "";
        $("prix").textContent = "...";
        $("variation").textContent = "";
        ["s-tokens", "s-coins", "s-valeur", "s-pl"].forEach(id => $(id).textContent = "-");
        document.querySelectorAll("button[data-action]").forEach(x => x.disabled = true);
        ctx.clearRect(0, 0, canvas.width, canvas.height);
        majMenu();
        appel("etat");
    });

    async function appel(action, params) {
        const id = ++seq, demandee = monnaie;
        enAttente++;
        let ok = false, data = {};
        try {
            const r = await fetch("crypto.php", { method: "POST", body: new URLSearchParams({ action, monnaie: demandee, ...(params || {}) }) });
            data = await r.json().catch(() => ({}));
            ok = r.ok && Boolean(data.etat);
        } catch (e) {
            data = { erreur: "Connexion impossible." };
        }
        enAttente--;
        if (demandee !== monnaie) return;
        if (!ok) {
            if (action !== "etat") Son.jouer("erreur");
            msgEl.textContent = data.erreur || "Erreur.";
            return;
        }
        if (action === "acheter") Son.jouer("achat");
        else if (action === "vendre") Son.jouer("vente");
        if (data.info) msgEl.textContent = data.info;
        if (id < appliquee) return;
        appliquee = id;
        etat = data.etat;
        majAffichage();
    }

    function majAffichage() {
        if (!etat) return;
        const h = etat.historique;
        const ref = h.length > 1 ? h[Math.max(0, h.length - 31)] : etat.cours;
        const pct = ref ? (etat.cours / ref - 1) * 100 : 0;
        const monte = h.length < 2 || h[h.length - 1] >= h[h.length - 2];
        $("prix").textContent = fr(etat.cours, 2);
        $("prix").className = monte ? "haut" : "bas";
        $("variation").textContent = (pct >= 0 ? "▲ +" : "▼ ") + fr(pct, 2) + " % (30 s)";
        $("variation").className = pct >= 0 ? "haut" : "bas";
        $("frais").textContent = fr(etat.frais * 100);

        const estFlappy = etat.monnaie === "flappy";
        const soldeDispo = estFlappy ? etat.pieces_dispo : etat.tokens;
        const valeur = estFlappy ? etat.valeur : (etat.coins * etat.cours * (1 - etat.frais));
        const aPos = etat.achetees > 0.000001;
        const pl = aPos ? (valeur - etat.investi) : 0;

        $("s-tokens").textContent = fr(soldeDispo);
        $("s-coins").textContent = fr(etat.coins, MONNAIES[monnaie].decimales);
        $("s-valeur").textContent = fr(valeur);
        $("s-pl").textContent = aPos ? (pl >= 0 ? "+" : "") + fr(pl) : "-";
        $("s-pl").className = "val" + (aPos ? (pl >= 0 ? " haut" : " bas") : "");
        $("meilleur").textContent = "MEILLEUR PROFIT : +" + fr(etat.meilleur);

        document.querySelectorAll("button[data-action]").forEach(b => {
            b.disabled = b.dataset.action === "acheter" ? soldeDispo < 1 : !aPos;
        });
        dessiner();
    }

    const P = 3;
    const VERT = "#22c55e", ROUGE = "#ef4444";

    function dessiner() {
        if (!etat) return;
        const W = canvas.clientWidth, H = canvas.clientHeight;
        if (canvas.width !== W || canvas.height !== H) { canvas.width = W; canvas.height = H; }
        ctx.clearRect(0, 0, W, H);
        ctx.imageSmoothingEnabled = false;

        const h = etat.historique;
        if (h.length < 2) return;
        const mg = { g: 9, d: 90, h: 12, b: 24 };
        const largeur = W - mg.g - mg.d, hauteur = H - mg.h - mg.b;
        let mini = Math.min(...h), maxi = Math.max(...h);
        const marge = (maxi - mini) * 0.12 || maxi * 0.01;
        mini -= marge; maxi += marge;

        const cale = v => Math.round(v / P) * P;
        const X = i => cale(mg.g + (i / (h.length - 1)) * largeur);
        const Y = v => cale(mg.h + (1 - (v - mini) / (maxi - mini)) * hauteur);
        const pointilles = (y, couleur, pas) => {
            ctx.fillStyle = couleur;
            for (let x = mg.g; x < W - mg.d; x += pas) ctx.fillRect(x, y, P, P);
        };

        ctx.font = "8px 'Press Start 2P', monospace";
        ctx.textBaseline = "middle";
        ctx.textAlign = "left";
        for (let k = 0; k <= 4; k++) {
            const v = mini + (maxi - mini) * k / 4, y = Y(v);
            pointilles(y, "#1e293b", P * 3);
            ctx.fillStyle = "#94a3b8";
            ctx.fillText(fr(v), W - mg.d + 8, y);
        }

        for (let i = 1; i < h.length; i++) {
            const couleur = h[i] >= h[i - 1] ? VERT : ROUGE;
            const x0 = X(i - 1), x1 = X(i), y0 = Y(h[i - 1]), y1 = Y(h[i]);
            const pas = Math.max(1, Math.max(Math.abs(x1 - x0), Math.abs(y1 - y0)) / P);

            ctx.fillStyle = couleur;
            for (let k = 0; k <= pas; k++) {
                ctx.fillRect(cale(x0 + (x1 - x0) * k / pas), cale(y0 + (y1 - y0) * k / pas), P, P * 2);
            }
        }

        // Prix moyen d'entrée
        if (etat.achetees > 0.000001) {
            const moyen = etat.investi / etat.achetees;
            if (moyen > mini && moyen < maxi) {
                pointilles(Y(moyen), "#facc15", P * 4);
                ctx.fillStyle = "#facc15";
                ctx.fillText("ACHAT", W - mg.d + 8, Y(moyen) - 10);
            }
        }

        const yc = Y(etat.cours);
        const coulFin = h[h.length - 1] >= h[h.length - 2] ? VERT : ROUGE;
        ctx.fillStyle = coulFin;
        ctx.fillRect(X(h.length - 1) - P, yc - P, P * 4, P * 4);
        ctx.fillRect(W - mg.d + 3, yc - 9, mg.d - 5, 18);
        ctx.fillStyle = "#0a0b10";
        ctx.fillText(fr(etat.cours), W - mg.d + 8, yc + 1);

        ctx.fillStyle = "#94a3b8";
        ctx.textBaseline = "alphabetic";
        ctx.fillText("IL Y A " + Math.round(h.length / 60) + " MIN", mg.g, H - 7);
        ctx.textAlign = "right";
        ctx.fillText("MAINTENANT", W - mg.d, H - 7);
    }

    document.querySelectorAll("button[data-action]").forEach(b => {
        b.disabled = true;
        b.addEventListener("click", () => appel(b.dataset.action, { pourcentage: b.dataset.pct }));
    });
    window.addEventListener("resize", dessiner);
    setInterval(() => { if (enAttente < 2) appel("etat"); }, 1000);
    majMenu();
    appel("etat");
</script>
<?php endif; ?>
</body>
</html>