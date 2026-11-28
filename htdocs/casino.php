<?php
ob_start();
session_start();

if (!isset($_SESSION["id_joueur"])) {
    if ($_SERVER["REQUEST_METHOD"] === "POST") {
        ob_end_clean();
        http_response_code(401);
        header("Content-Type: application/json; charset=utf-8");
        echo json_encode(["ok" => false, "erreur" => "Session expirée, reconnecte-toi."]);
        exit;
    }
    header("Location: connexion.php");
    exit;
}

require_once "db.php";
if (file_exists(__DIR__ . "/vip_helper.php")) {
    require_once __DIR__ . "/vip_helper.php";
}
if (file_exists(__DIR__ . "/bonus.php")) {
    require_once __DIR__ . "/bonus.php";
}

$idJoueur = (int) $_SESSION["id_joueur"];

function envoyer_json(array $payload, int $codeHttp = 200): void {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($codeHttp);
    header("Content-Type: application/json; charset=utf-8");
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    echo $json === false ? '{"ok":false,"erreur":"Erreur encodage JSON serveur."}' : $json;
    exit;
}

function charger_etat_casino(PDO $pdo, int $idJoueur, bool $verrouiller = false): array {
    $sql = "SELECT * FROM partie WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1";
    if ($verrouiller) {
        $sql .= " FOR UPDATE";
    }
    $req = $pdo->prepare($sql);
    $req->execute([$idJoueur]);
    $partie = $req->fetch(PDO::FETCH_ASSOC);

    if (!$partie) {
        throw new RuntimeException("Aucune partie active.");
    }

    $idPartie = (int) $partie["id_partie"];
    $tokens = (float) ($partie["tokens"] ?? 0);

    $mult = 1.0;
    if (function_exists("vip_bonus")) {
        $vip = vip_bonus($pdo, $idPartie);
        $mult = max(
            1.0,
            (float) ($vip["casino_mult"] ?? 1.0),
            (float) ($vip["click_mult"] ?? 1.0)
        );
    }

    return [
        "id_partie" => $idPartie,
        "tokens" => $tokens,
        "mult" => $mult,
    ];
}

function tirer_symbole_pondere(): string {
    $table = [
        ["id" => "cerise",  "poids" => 30],
        ["id" => "cafe",    "poids" => 24],
        ["id" => "cpu",     "poids" => 19],
        ["id" => "token",   "poids" => 13],
        ["id" => "diamant", "poids" => 9],
        ["id" => "sept",    "poids" => 5],
    ];
    $r = random_int(1, 100);
    $cumul = 0;
    foreach ($table as $item) {
        $cumul += $item["poids"];
        if ($r <= $cumul) {
            return $item["id"];
        }
    }
    return "cerise";
}

function evaluer_tirage_slots(array $rouleaux, float $mise, float $multVip): array {
    [$a, $b, $c] = $rouleaux;
    $multiplicateurs = [
        "sept"    => 25.0,
        "diamant" => 12.0,
        "token"   => 6.0,
        "cpu"     => 4.0,
        "cafe"    => 2.5,
        "cerise"  => 2.0,
    ];
    $noms = [
        "sept"    => "JACKPOT 777",
        "diamant" => "TRIPLE DIAMANT",
        "token"   => "TRIPLE TOKEN BTS",
        "cpu"     => "TRIPLE CPU 486",
        "cafe"    => "TRIPLE CAFÉ",
        "cerise"  => "TRIPLE CERISE",
    ];

    if ($a === $b && $b === $c) {
        $cote = $multiplicateurs[$a] ?? 2.0;
        $gain = floor($mise * $cote * $multVip);
        return [
            "gain" => $gain,
            "type" => $a === "sept" ? "jackpot" : "triple",
            "label" => $noms[$a] . " (×" . $cote . ")",
            "gagnants" => [0, 1, 2],
        ];
    }

    $idxCerises = [];
    foreach ($rouleaux as $idx => $sym) {
        if ($sym === "cerise") {
            $idxCerises[] = $idx;
        }
    }
    if (count($idxCerises) === 2) {
        $gain = floor($mise * 1.25 * $multVip);
        return [
            "gain" => $gain,
            "type" => "paire",
            "label" => "DUO CERISES (×1.25)",
            "gagnants" => $idxCerises,
        ];
    }

    if ($a === $b || $b === $c || $a === $c) {
        $gagnants = ($a === $b) ? [0, 1] : (($b === $c) ? [1, 2] : [0, 2]);
        $gain = floor($mise * 0.5 * $multVip);
        return [
            "gain" => $gain,
            "type" => "consolation",
            "label" => "PAIRE CONSOLATION (×0.5)",
            "gagnants" => $gagnants,
        ];
    }

    return [
        "gain" => 0.0,
        "type" => "perte",
        "label" => "AUCUNE COMBINAISON",
        "gagnants" => [],
    ];
}

// Traitement AJAX des 3 jeux du Casino 3D
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST["action"] ?? "";
    $miseBrute = filter_input(INPUT_POST, "mise", FILTER_VALIDATE_FLOAT);

    if ($miseBrute === false || $miseBrute === null || !is_finite($miseBrute) || $miseBrute < 1) {
        envoyer_json(["ok" => false, "erreur" => "Mise invalide (minimum 1 token)."], 400);
    }
    $mise = floor($miseBrute);

    // 1. Machine à sous 3D
    if ($action === "spin") {
        try {
            $pdo->beginTransaction();
            $etat = charger_etat_casino($pdo, $idJoueur, true);

            if ($mise > $etat["tokens"]) {
                $pdo->rollBack();
                envoyer_json(["ok" => false, "erreur" => "Solde insuffisant pour cette mise."], 400);
            }

            $rouleaux = [
                tirer_symbole_pondere(),
                tirer_symbole_pondere(),
                tirer_symbole_pondere(),
            ];

            $res = evaluer_tirage_slots($rouleaux, $mise, $etat["mult"]);
            $gain = (float) $res["gain"];
            $nouveauSolde = max(0.0, $etat["tokens"] - $mise + $gain);

            $upd = $pdo->prepare("UPDATE partie SET tokens = ? WHERE id_partie = ?");
            $upd->execute([$nouveauSolde, $etat["id_partie"]]);
            $pdo->commit();

            envoyer_json([
                "ok" => true,
                "tokens" => $nouveauSolde,
                "mise" => $mise,
                "gain" => $gain,
                "rouleaux" => $rouleaux,
                "gagnants" => $res["gagnants"],
                "type" => $res["type"],
                "label" => $res["label"],
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            envoyer_json(["ok" => false, "erreur" => "Erreur SQL : " . $e->getMessage()], 500);
        }
    }

    // 2. Dés 3D
    if ($action === "dice") {
        $pari = $_POST["pari"] ?? "";
        $parisValides = ["pair", "impair", "bas", "haut", "1", "2", "3", "4", "5", "6"];
        if (!in_array($pari, $parisValides, true)) {
            envoyer_json(["ok" => false, "erreur" => "Pari de dé invalide."], 400);
        }

        try {
            $pdo->beginTransaction();
            $etat = charger_etat_casino($pdo, $idJoueur, true);

            if ($mise > $etat["tokens"]) {
                $pdo->rollBack();
                envoyer_json(["ok" => false, "erreur" => "Solde insuffisant pour cette mise."], 400);
            }

            $face = random_int(1, 6);
            $gagne = false;
            $cote = 0.0;
            $nomPari = "";

            if ($pari === "pair") {
                $gagne = ($face % 2 === 0);
                $cote = 1.9;
                $nomPari = "PAIR";
            } elseif ($pari === "impair") {
                $gagne = ($face % 2 === 1);
                $cote = 1.9;
                $nomPari = "IMPAIR";
            } elseif ($pari === "bas") {
                $gagne = ($face <= 3);
                $cote = 1.9;
                $nomPari = "BAS (1-3)";
            } elseif ($pari === "haut") {
                $gagne = ($face >= 4);
                $cote = 1.9;
                $nomPari = "HAUT (4-6)";
            } else {
                $cible = (int) $pari;
                $gagne = ($face === $cible);
                $cote = 5.5;
                $nomPari = "FACE [" . $cible . "]";
            }

            $gain = $gagne ? floor($mise * $cote * $etat["mult"]) : 0.0;
            $nouveauSolde = max(0.0, $etat["tokens"] - $mise + $gain);

            $upd = $pdo->prepare("UPDATE partie SET tokens = ? WHERE id_partie = ?");
            $upd->execute([$nouveauSolde, $etat["id_partie"]]);
            $pdo->commit();

            envoyer_json([
                "ok" => true,
                "tokens" => $nouveauSolde,
                "mise" => $mise,
                "gain" => $gain,
                "gagne" => $gagne,
                "face" => $face,
                "label" => $nomPari . " -> DÉ [" . $face . "]",
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            envoyer_json(["ok" => false, "erreur" => "Erreur SQL : " . $e->getMessage()], 500);
        }
    }

    // 3. Pile ou Face 3D
    if ($action === "coin") {
        $choix = $_POST["choix"] ?? "";
        if ($choix !== "pile" && $choix !== "face") {
            envoyer_json(["ok" => false, "erreur" => "Choix Pile ou Face invalide."], 400);
        }

        try {
            $pdo->beginTransaction();
            $etat = charger_etat_casino($pdo, $idJoueur, true);

            if ($mise > $etat["tokens"]) {
                $pdo->rollBack();
                envoyer_json(["ok" => false, "erreur" => "Solde insuffisant pour cette mise."], 400);
            }

            $tirage = random_int(0, 1) === 0 ? "pile" : "face";
            $gagne = ($choix === $tirage);
            $gain = $gagne ? floor($mise * 1.95 * $etat["mult"]) : 0.0;
            $nouveauSolde = max(0.0, $etat["tokens"] - $mise + $gain);

            $upd = $pdo->prepare("UPDATE partie SET tokens = ? WHERE id_partie = ?");
            $upd->execute([$nouveauSolde, $etat["id_partie"]]);
            $pdo->commit();

            envoyer_json([
                "ok" => true,
                "tokens" => $nouveauSolde,
                "mise" => $mise,
                "gain" => $gain,
                "gagne" => $gagne,
                "tirage" => $tirage,
                "label" => "CHOIX " . strtoupper($choix) . " -> " . strtoupper($tirage),
            ]);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            envoyer_json(["ok" => false, "erreur" => "Erreur SQL : " . $e->getMessage()], 500);
        }
    }

    envoyer_json(["ok" => false, "erreur" => "Action inconnue."], 400);
}

$etatInitial = charger_etat_casino($pdo, $idJoueur, false);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Casino 3D - BTSClickeur</title>
    <script src="sons.js"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Press+Start+2P&display=swap');

        * { box-sizing: border-box; }

        body {
            margin: 0;
            padding: 12px 14px 32px;
            background: #0a0b10;
            color: #e2e8f0;
            font-family: 'Press Start 2P', monospace;
            text-align: center;
            line-height: 1.5;
        }

        .page {
            max-width: 980px;
            margin: 0 auto;
        }

        .header-crt {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 14px;
        }

        .header-crt a, .btn-crt {
            color: #38bdf8;
            text-decoration: none;
            background: #141926;
            border: 2px solid #334155;
            padding: 8px 12px;
            border-radius: 8px;
            font-family: inherit;
            font-size: 0.65rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            transition: border-color 0.15s ease, transform 0.1s ease;
        }

        .header-crt a:hover, .btn-crt:hover {
            border-color: #38bdf8;
            transform: translateY(-1px);
        }

        .header-actions {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }

        h1 {
            color: #4ade80;
            text-shadow: 2px 0 #ef4444, -2px 0 #38bdf8;
            font-size: 1rem;
            margin: 0;
        }

        /* Boîtier télé cathodique CRT */
        .tv-boitier {
            background: linear-gradient(145deg, #2b2d38, #181a22);
            padding: 14px;
            border-radius: 26px;
            border: 4px solid #3f4454;
            box-shadow: 0 20px 45px rgba(0, 0, 0, 0.85), inset 0 2px 6px rgba(255, 255, 255, 0.12);
        }

        .tv-ecran {
            position: relative;
            border-radius: 20px;
            overflow: hidden;
            border: 6px solid #090a0f;
            background: #0b1120;
            box-shadow: inset 0 0 35px rgba(0, 0, 0, 0.95);
        }

        .entete-ecran {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            padding: 10px 14px;
            background: #090e1a;
            border-bottom: 2px solid #1e293b;
        }

        /* Onglets des 3 mini-jeux 3D */
        .onglets-casino {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        .btn-onglet {
            font-family: inherit;
            font-size: 0.56rem;
            color: #94a3b8;
            background: #131c31;
            border: 2px solid #2e3a52;
            padding: 6px 10px;
            border-radius: 7px;
            cursor: pointer;
            transition: all 0.12s ease;
        }

        .btn-onglet:hover:not(:disabled) {
            border-color: #38bdf8;
            color: #e2e8f0;
        }

        .btn-onglet.actif {
            background: #1e293b;
            border-color: #facc15;
            color: #facc15;
            box-shadow: 0 0 10px rgba(250, 204, 21, 0.25);
        }

        .btn-onglet:disabled {
            opacity: 0.5;
            cursor: default;
        }

        .mise-hud {
            font-size: 0.6rem;
            color: #94a3b8;
        }

        #mise-hud-val {
            color: #4ade80;
            font-size: 0.66rem;
        }

        #canvas-casino {
            display: block;
            width: 100%;
            height: auto;
            aspect-ratio: 420 / 215;
            background: #0b1120;
            image-rendering: pixelated;
            image-rendering: crisp-edges;
            touch-action: none;
            user-select: none;
            cursor: none;
        }

        .crt-overlay {
            position: absolute;
            inset: 0;
            pointer-events: none;
            background:
                linear-gradient(rgba(18, 16, 16, 0) 50%, rgba(0, 0, 0, 0.34) 50%),
                radial-gradient(circle at center, transparent 62%, rgba(0, 0, 0, 0.55) 100%);
            background-size: 100% 4px, 100% 100%;
            box-shadow: inset 0 0 24px rgba(56, 189, 248, 0.14);
            animation: flicker 0.14s infinite alternate;
        }

        .crt-overlay.off {
            display: none;
        }

        @keyframes flicker {
            from { opacity: 0.94; }
            to { opacity: 1; }
        }

        @media (prefers-reduced-motion: reduce) {
            .crt-overlay { animation: none; }
        }

        .tv-bas {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 10px 8px 0;
            font-size: 0.52rem;
            color: #94a3b8;
        }

        .led {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 10px #22c55e;
            margin-right: 6px;
        }

        /* Grille de 4 stats */
        #stats {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
            margin: 14px 0;
        }

        #stats > div {
            background: #121724;
            border: 3px solid #2e3a52;
            border-radius: 12px;
            padding: 10px 6px;
        }

        .lib {
            font-size: 0.48rem;
            color: #94a3b8;
            margin-bottom: 6px;
        }

        .val {
            font-size: 0.64rem;
            color: #facc15;
            overflow-wrap: anywhere;
        }

        .val.haut { color: #22c55e; }
        .val.cyan { color: #38bdf8; }

        /* Panneau de contrôle */
        .panneau-action {
            background: #121724;
            border: 3px solid #2e3a52;
            border-radius: 16px;
            padding: 14px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 12px;
        }

        .barre-mises {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            align-items: center;
            gap: 8px;
        }

        .btn-mise {
            font-family: inherit;
            font-size: 0.56rem;
            color: #e2e8f0;
            background: #192133;
            border: 2px solid #334155;
            box-shadow: 0 3px 0 #090d16;
            padding: 8px 10px;
            border-radius: 7px;
            cursor: pointer;
            transition: transform 0.08s ease, border-color 0.15s ease;
        }

        .btn-mise:hover { border-color: #38bdf8; }
        .btn-mise:active { transform: translateY(2px); box-shadow: 0 1px 0 #090d16; }

        .input-mise {
            width: 145px;
            padding: 8px 10px;
            border-radius: 7px;
            background: #0b1120;
            border: 2px solid #38bdf8;
            color: #facc15;
            font-family: inherit;
            font-size: 0.62rem;
            text-align: center;
        }

        .input-mise:focus { outline: none; border-color: #facc15; }

        /* Sélecteurs d'options pour Dés 3D et Pile ou Face 3D */
        .zone-options-jeu {
            display: none;
            flex-wrap: wrap;
            justify-content: center;
            gap: 8px;
        }

        .zone-options-jeu.visible {
            display: flex;
        }

        .btn-choix {
            font-family: inherit;
            font-size: 0.56rem;
            color: #cbd5e1;
            background: #192133;
            border: 2px solid #334155;
            box-shadow: 0 3px 0 #090d16;
            padding: 8px 11px;
            border-radius: 7px;
            cursor: pointer;
            transition: all 0.1s ease;
        }

        .btn-choix:hover { border-color: #38bdf8; }
        .btn-choix.actif {
            background: #0284c7;
            border-color: #bae6fd;
            color: #ffffff;
        }

        .btn-lancer {
            font-family: inherit;
            font-size: 0.72rem;
            color: #fff;
            padding: 13px 22px;
            border-radius: 8px;
            background: #166534;
            border: 2px solid #4ade80;
            box-shadow: 0 4px 0 #052e16;
            cursor: pointer;
            transition: transform 0.08s ease, filter 0.15s ease;
        }

        .btn-lancer:hover:not(:disabled) { filter: brightness(1.12); }
        .btn-lancer:active:not(:disabled) { transform: translateY(3px); box-shadow: 0 1px 0 #052e16; }
        .btn-lancer:disabled { opacity: 0.45; cursor: default; }

        #message {
            min-height: 1.5em;
            font-size: 0.6rem;
            color: #38bdf8;
        }

        #message.win { color: #facc15; }
        #message.lose { color: #ef4444; }

        /* Panneaux bas */
        .grille-bas {
            display: grid;
            grid-template-columns: 1.15fr 0.85fr;
            gap: 14px;
            margin-top: 14px;
            text-align: left;
        }

        .panneau-arcade {
            background: #121724;
            border: 3px solid #2e3a52;
            border-radius: 16px;
            padding: 16px;
        }

        .panneau-entete {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            padding-bottom: 10px;
            margin-bottom: 12px;
            border-bottom: 2px dashed #2e3a52;
        }

        .panneau-entete h2 {
            margin: 0;
            font-size: 0.66rem;
            color: #facc15;
        }

        .badge-info {
            font-size: 0.5rem;
            padding: 4px 7px;
            border-radius: 6px;
            background: #192133;
            border: 1px solid #38bdf8;
            color: #38bdf8;
        }

        .gains-grille {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
        }

        .gain-carte {
            background: #192133;
            border: 2px solid #334155;
            border-radius: 10px;
            padding: 7px 9px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }

        .gain-carte.jackpot { border-color: #facc15; }
        .gain-carte.rare { border-color: #38bdf8; }

        .gain-gauche {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 0;
        }

        .gain-sprite-box {
            width: 30px;
            height: 30px;
            border-radius: 7px;
            background: #0f1521;
            border: 2px solid #2d3748;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 0.65rem;
            color: #facc15;
        }

        .gain-sprite-box img {
            width: 22px;
            height: 22px;
            image-rendering: pixelated;
            display: block;
        }

        .gain-nom {
            font-size: 0.52rem;
            color: #f8fafc;
            line-height: 1.35;
        }

        .gain-mult {
            font-size: 0.54rem;
            padding: 4px 6px;
            border-radius: 6px;
            background: #0b1120;
            border: 1px solid #4ade80;
            color: #4ade80;
            white-space: nowrap;
        }

        .gain-carte.jackpot .gain-mult {
            border-color: #facc15;
            color: #facc15;
        }

        #log-terminal {
            background: #0b1120;
            border: 2px solid #1e293b;
            border-radius: 10px;
            padding: 10px;
            height: 196px;
            overflow-y: auto;
            display: flex;
            flex-direction: column;
            gap: 7px;
            font-size: 0.54rem;
            line-height: 1.5;
        }

        .log-line.gain { color: #22c55e; }
        .log-line.perte { color: #ef4444; }
        .log-line.info { color: #38bdf8; }

        @media (max-width: 720px) {
            #stats { grid-template-columns: 1fr 1fr; }
            .grille-bas { grid-template-columns: 1fr; }
            .gains-grille { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
<div class="page">
    <div class="header-crt">
        <a href="index.php">← RETOUR AU JEU</a>
        <h1>CASINO 3D BTS</h1>
        <div class="header-actions">
            <button type="button" class="btn-crt" id="toggle-son">SON : ON</button>
            <button type="button" class="btn-crt" id="toggle-crt">CRT : ON</button>
        </div>
    </div>

    <div class="tv-boitier">
        <div class="tv-ecran">
            <div class="entete-ecran">
                <div class="onglets-casino" id="onglets-casino">
                    <button type="button" class="btn-onglet actif" data-tab="slots">🎰 SLOTS 3D</button>
                    <button type="button" class="btn-onglet" data-tab="dice">🎲 DÉS 3D</button>
                    <button type="button" class="btn-onglet" data-tab="coin">🪙 PILE OU FACE 3D</button>
                </div>
                <div class="mise-hud">
                    <span>MISE : <strong id="mise-hud-val">100</strong></span>
                </div>
            </div>
            <canvas id="canvas-casino" width="420" height="215"></canvas>
            <div class="crt-overlay" id="crt-overlay"></div>
        </div>
        <div class="tv-bas">
            <span><span class="led"></span>TRINITRON BTS-98</span>
            <span id="tv-hint">GLISSE LE LEVIER 3D VERS LE BAS · BONUS VIP ×<?= number_format($etatInitial["mult"], 1, ",", " ") ?></span>
        </div>
    </div>

    <div id="stats">
        <div><div class="lib">TOKENS</div><div class="val" id="s-tokens">-</div></div>
        <div><div class="lib">DERNIER GAIN</div><div class="val haut" id="s-gain">0</div></div>
        <div><div class="lib">RECORD GAIN</div><div class="val cyan" id="s-record">0</div></div>
        <div><div class="lib">PARTIES JOUÉES</div><div class="val" id="s-parties">0</div></div>
    </div>

    <div class="panneau-action">
        <div class="barre-mises">
            <button type="button" class="btn-mise" data-mise="10">10</button>
            <button type="button" class="btn-mise" data-mise="100">100</button>
            <button type="button" class="btn-mise" data-mise="1000">1K</button>
            <button type="button" class="btn-mise" data-pct="0.10">10%</button>
            <button type="button" class="btn-mise" data-pct="0.50">50%</button>
            <button type="button" class="btn-mise" data-pct="1.00">MAX</button>
            <input type="number" id="input-mise" class="input-mise" min="1" step="1" value="100" aria-label="Montant de la mise">
        </div>

        <!-- Options spécifiques Dés 3D -->
        <div class="zone-options-jeu" id="options-dice">
            <button type="button" class="btn-choix actif" data-pari="pair">PAIR (×1.9)</button>
            <button type="button" class="btn-choix" data-pari="impair">IMPAIR (×1.9)</button>
            <button type="button" class="btn-choix" data-pari="bas">BAS 1-3 (×1.9)</button>
            <button type="button" class="btn-choix" data-pari="haut">HAUT 4-6 (×1.9)</button>
            <button type="button" class="btn-choix" data-pari="1">[1] ×5.5</button>
            <button type="button" class="btn-choix" data-pari="2">[2] ×5.5</button>
            <button type="button" class="btn-choix" data-pari="3">[3] ×5.5</button>
            <button type="button" class="btn-choix" data-pari="4">[4] ×5.5</button>
            <button type="button" class="btn-choix" data-pari="5">[5] ×5.5</button>
            <button type="button" class="btn-choix" data-pari="6">[6] ×5.5</button>
        </div>

        <!-- Options spécifiques Pile ou Face 3D -->
        <div class="zone-options-jeu" id="options-coin">
            <button type="button" class="btn-choix actif" data-choix="pile">🪙 PILE [0] (×1.95)</button>
            <button type="button" class="btn-choix" data-choix="face">🪙 FACE [1] (×1.95)</button>
        </div>

        <button type="button" class="btn-lancer" id="btn-action">▶ TIRER LE LEVIER / SPIN</button>
        <div id="message">Attrape la boule rouge du levier 3D et glisse-la vers le bas !</div>
    </div>

    <div class="grille-bas">
        <section class="panneau-arcade">
            <div class="panneau-entete">
                <h2 id="titre-gains">TABLE DES GAINS</h2>
                <span class="badge-info" id="badge-gains">3 ROULEAUX 3D</span>
            </div>
            <div class="gains-grille" id="gains-body"></div>
        </section>

        <section class="panneau-arcade">
            <div class="panneau-entete">
                <h2>JOURNAL TERMINAL</h2>
                <span class="badge-info">VEGAS-84</span>
            </div>
            <div id="log-terminal">
                <div class="log-line info">&gt; MOTEUR 3D INITIALISÉ. PRÊT.</div>
            </div>
        </section>
    </div>
</div>

<script>
(() => {
    let solde = <?= json_encode($etatInitial["tokens"]) ?>;

    // --- Toggle CRT ---
    const CLE_CRT = "bts_casino_crt";
    const overlay = document.getElementById("crt-overlay");
    const btnCrt = document.getElementById("toggle-crt");
    let crtActif = localStorage.getItem(CLE_CRT) !== "0";

    function majCrt() {
        btnCrt.textContent = "CRT : " + (crtActif ? "ON" : "OFF");
        if (overlay) overlay.classList.toggle("off", !crtActif);
    }
    btnCrt.addEventListener("click", () => {
        crtActif = !crtActif;
        localStorage.setItem(CLE_CRT, crtActif ? "1" : "0");
        majCrt();
    });
    majCrt();

    // --- Formatage grands nombres ---
    const CLE_FORMAT_COURT = "bts_format_court_" + <?= json_encode($_SESSION["pseudo"] ?? "") ?>;
    const formatCourtActif = localStorage.getItem(CLE_FORMAT_COURT) !== "0";
    const ECHELLES = [
        [1e30, "quintillion"], [1e27, "quadrilliard"], [1e24, "quadrillion"],
        [1e21, "trilliard"], [1e18, "trillion"], [1e15, "billiard"],
        [1e12, "billion"], [1e9, "milliard"], [1e6, "million"]
    ];

    function fr(n) {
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
        return Math.trunc(num).toLocaleString("fr-FR");
    }

    // --- Synthétiseur Chiptune 8-bit ---
    let audioCtx = null;
    function estMuet() {
        try { return localStorage.getItem("bts_son_muet") === "1"; } catch (_) { return false; }
    }
    function getVol() {
        try {
            const v = localStorage.getItem("bts_son_volume");
            return v !== null ? Math.max(0, Math.min(1, Number(v))) : 0.45;
        } catch (_) { return 0.45; }
    }

    function bip8Bit(notes) {
        if (estMuet()) return;
        const vol = getVol();
        if (vol <= 0) return;
        const AC = window.AudioContext || window.webkitAudioContext;
        if (!AC) return;
        if (!audioCtx) audioCtx = new AC();
        if (audioCtx.state === "suspended") audioCtx.resume().catch(() => {});

        let t = audioCtx.currentTime;
        for (const [freq, duree, wave = "square"] of notes) {
            const osc = audioCtx.createOscillator();
            const gain = audioCtx.createGain();
            osc.type = wave;
            osc.frequency.setValueAtTime(freq, t);
            gain.gain.setValueAtTime(0.14 * vol, t);
            gain.gain.exponentialRampToValueAtTime(0.0001, t + duree);
            osc.connect(gain);
            gain.connect(audioCtx.destination);
            osc.start(t);
            osc.stop(t + duree + 0.01);
            t += duree * 0.85;
        }
    }

    const SFX = {
        cranLevier: (p) => bip8Bit([[240 + p * 260, 0.025, "triangle"]]),
        leverGo: () => bip8Bit([[320, 0.05, "triangle"], [520, 0.08, "square"]]),
        tickRouleau: () => bip8Bit([[660, 0.018, "square"]]),
        stopRouleau: (idx) => bip8Bit([[260 + idx * 80, 0.05, "triangle"], [520 + idx * 110, 0.06, "square"]]),
        diceRoll: () => bip8Bit([[300, 0.03, "square"], [420, 0.03, "triangle"], [260, 0.04, "square"]]),
        coinFlip: () => bip8Bit([[880, 0.03, "square"], [1174, 0.04, "square"]]),
        win: () => bip8Bit([[523, 0.07], [659, 0.07], [784, 0.07], [1046, 0.2]]),
        jackpot: () => bip8Bit([[523, 0.06], [659, 0.06], [784, 0.06], [1046, 0.08], [784, 0.06], [1046, 0.28]]),
        lose: () => bip8Bit([[220, 0.08, "sawtooth"], [165, 0.14, "sawtooth"]])
    };

    const btnSon = document.getElementById("toggle-son");
    function majBtnSon() {
        btnSon.textContent = "SON : " + (estMuet() ? "OFF" : "ON");
    }
    majBtnSon();
    btnSon.addEventListener("click", () => {
        const muet = !estMuet();
        try { localStorage.setItem("bts_son_muet", muet ? "1" : "0"); } catch (_) {}
        if (window.Son && typeof window.Son.setMuet === "function") {
            window.Son.setMuet(muet);
        }
        majBtnSon();
    });

    // --- Sprites Pixel Art 16x16 des 6 symboles ---
    const PALETTE = {
        ".": null,
        "R": "#ef4444", "r": "#991b1b", "M": "#fca5a5",
        "Y": "#facc15", "O": "#ca8a04", "y": "#fef08a",
        "C": "#38bdf8", "b": "#0284c7", "B": "#bae6fd",
        "G": "#22c55e", "g": "#15803d", "L": "#86efac",
        "W": "#f8fafc", "S": "#94a3b8", "K": "#090d16",
        "N": "#92400e"
    };

    const MATRICES = {
        sept: [
            "................",
            "..YYYYYYYYYYYY..",
            ".YRRRRRRRRRRRRY.",
            ".YRyyyyyyyyyyRY.",
            ".YRRRRRRRRyyRRY.",
            "..YYYYYYYyyRRY..",
            "........yyRRY...",
            ".......yyRRY....",
            "......yyRRY.....",
            ".....yyRRY......",
            "....yyRRY.......",
            "....yRRY........",
            "....YYYY........",
            "................",
            "................",
            "................"
        ],
        diamant: [
            "................",
            "....CCCCCCCC....",
            "...CBBBBBBBBC...",
            "..CBWWWWWWWWBC..",
            ".CBWWBBBBBBWWBC.",
            ".CCCCCCCCCCCCCC.",
            "..CbbbbCCbbbbC..",
            "...CbbbCCbbbC...",
            "....CbbCCbbC....",
            ".....CbCCbC.....",
            "......CCCC......",
            ".......CC.......",
            "................",
            "................",
            "................",
            "................"
        ],
        token: [
            "................",
            ".....YYYYYY.....",
            "...YYyyyyyyYY...",
            "..YyyOOOOOOyyY..",
            ".YyOOYYYYYYOOyY.",
            ".YyOYWWWWWWYOyY.",
            ".YyOYWOOOOOYOyY.",
            ".YyOYWWWWWWYOyY.",
            ".YyOYWOOOOOYOyY.",
            ".YyOYWWWWWWYOyY.",
            ".YyOOYYYYYYOOyY.",
            "..YyyOOOOOOyyY..",
            "...YYyyyyyyYY...",
            ".....YYYYYY.....",
            "................",
            "................"
        ],
        cpu: [
            "................",
            "....S..S..S.....",
            "..CCCCCCCCCCCC..",
            ".CSGGGGGGGGGGSC.",
            "..CGKKKKKKKKGC..",
            ".CSGKYYYYYYKGSC.",
            "..CGKYCCCCYKGC..",
            ".CSGKYCCCCYKGSC.",
            "..CGKYYYYYYKGC..",
            ".CSGKKKKKKKKGSC.",
            "..CGGGGGGGGGGC..",
            "..CCCCCCCCCCCC..",
            "....S..S..S.....",
            "................",
            "................",
            "................"
        ],
        cafe: [
            "................",
            ".....W....W.....",
            "......W..W......",
            ".....W....W.....",
            "...WWWWWWWWWW...",
            "..WNNNNNNNNNNWW.",
            "..WNNNNNNNNNNWCW",
            "..WCCCCCCCCCCWCW",
            "..WCCCCCCCCCCWW.",
            "..WCCCCCCCCCCW..",
            "...WCCCCCCCCW...",
            "....WWWWWWWW....",
            "..SSSSSSSSSSSS..",
            "................",
            "................",
            "................"
        ],
        cerise: [
            "................",
            "........GG......",
            "......GGLLG.....",
            ".....G..G.......",
            "....G....G......",
            "...G......G.....",
            "..RRRR...RRRR...",
            ".RMRRRR.RMRRRR..",
            ".RRRRRR.RRRRRR..",
            ".RRRRrR.RRRRrR..",
            "..RRRR...RRRR...",
            "................",
            "................",
            "................",
            "................",
            "................"
        ]
    };

    const SPRITES = {};
    const SPRITE_URLS = {};
    for (const [cle, grille] of Object.entries(MATRICES)) {
        const off = document.createElement("canvas");
        off.width = 16;
        off.height = 16;
        const octx = off.getContext("2d");
        for (let y = 0; y < 16; y++) {
            for (let x = 0; x < 16; x++) {
                const c = PALETTE[grille[y][x]];
                if (c) {
                    octx.fillStyle = c;
                    octx.fillRect(x, y, 1, 1);
                }
            }
        }
        SPRITES[cle] = off;
        SPRITE_URLS[cle] = off.toDataURL();
    }

    // =========================================================================
    // TEXTURES GRAVÉES HAUTE DÉFINITION DE LA PIÈCE 3D (PILE [0] & FACE [1])
    // =========================================================================
    function creerTexturePiece(estPile) {
        const S = 128;
        const c = document.createElement("canvas");
        c.width = S;
        c.height = S;
        const g = c.getContext("2d");
        g.imageSmoothingEnabled = false;
        const mid = S / 2;

        // Palette métallique riche (Cyan Platine pour PILE, Or Royal pour FACE)
        const pal = estPile ? {
            bordExt: "#0c4a6e",
            rebordClair: "#bae6fd",
            rebordBase: "#38bdf8",
            rebordOmbre: "#0284c7",
            fondHaut: "#0f2942",
            fondBas: "#071626",
            gravureOmbre: "#040d17",
            gravureReflet: "#e0f2fe",
            gravureCorps: "#7dd3fc",
            accent: "#facc15"
        } : {
            bordExt: "#713f12",
            rebordClair: "#fef08a",
            rebordBase: "#facc15",
            rebordOmbre: "#ca8a04",
            fondHaut: "#92400e",
            fondBas: "#451a03",
            gravureOmbre: "#270e02",
            gravureReflet: "#fef9c3",
            gravureCorps: "#fde047",
            accent: "#38bdf8"
        };

        // 1. Disque extérieur + biseau métallique 3D
        const gradRim = g.createLinearGradient(0, 0, S, S);
        gradRim.addColorStop(0, pal.rebordClair);
        gradRim.addColorStop(0.5, pal.rebordBase);
        gradRim.addColorStop(1, pal.rebordOmbre);
        g.fillStyle = gradRim;
        g.beginPath();
        g.arc(mid, mid, 62, 0, Math.PI * 2);
        g.fill();

        // 2. Cuve centrale creusée (donne un vrai effet de profondeur à la pièce)
        const gradFond = g.createLinearGradient(0, 14, 0, S - 14);
        gradFond.addColorStop(0, pal.fondBas);
        gradFond.addColorStop(0.55, pal.fondHaut);
        gradFond.addColorStop(1, pal.rebordOmbre);
        g.fillStyle = gradFond;
        g.beginPath();
        g.arc(mid, mid, 50, 0, Math.PI * 2);
        g.fill();

        // Ombre portée du rebord interne en haut
        g.strokeStyle = pal.gravureOmbre;
        g.lineWidth = 3;
        g.beginPath();
        g.arc(mid, mid + 1.5, 49, Math.PI * 1.05, Math.PI * 1.95);
        g.stroke();

        // Reflet inférieur du rebord interne
        g.strokeStyle = pal.rebordClair;
        g.lineWidth = 2;
        g.beginPath();
        g.arc(mid, mid - 1, 49, Math.PI * 0.08, Math.PI * 0.92);
        g.stroke();

        // 3. Crans radiaux pixel art autour du bord (24 perles métalliques)
        for (let i = 0; i < 24; i++) {
            const a = (i / 24) * Math.PI * 2;
            const rx = Math.round(mid + Math.cos(a) * 55);
            const ry = Math.round(mid + Math.sin(a) * 55);
            g.fillStyle = pal.gravureOmbre;
            g.fillRect(rx - 1, ry - 1, 3, 3);
            g.fillStyle = pal.rebordClair;
            g.fillRect(rx - 2, ry - 2, 2, 2);
        }

        // 4. Motif gravé en relief au-dessus du chiffre (Couronne pixel art ou Puce Cyber)
        function dessinerMotifHaut(ox, oy, col) {
            g.fillStyle = col;
            if (estPile) {
                // Puce électronique BTS + pistes
                g.fillRect(mid - 10 + ox, 24 + oy, 20, 12);
                g.fillRect(mid - 14 + ox, 27 + oy, 3, 2);
                g.fillRect(mid - 14 + ox, 31 + oy, 3, 2);
                g.fillRect(mid + 11 + ox, 27 + oy, 3, 2);
                g.fillRect(mid + 11 + ox, 31 + oy, 3, 2);
            } else {
                // Couronne royale pixel art
                g.fillRect(mid - 12 + ox, 31 + oy, 24, 5);
                g.fillRect(mid - 12 + ox, 25 + oy, 4, 6);
                g.fillRect(mid - 2 + ox, 23 + oy, 4, 8);
                g.fillRect(mid + 8 + ox, 25 + oy, 4, 6);
            }
        }
        dessinerMotifHaut(2, 2, pal.gravureOmbre);
        dessinerMotifHaut(-1, -1, pal.gravureReflet);
        dessinerMotifHaut(0, 0, pal.gravureCorps);

        // 5. Étoiles latérales gravées
        for (const sx of [25, 103]) {
            g.fillStyle = pal.gravureOmbre;
            g.fillRect(sx - 1, mid - 3, 4, 8);
            g.fillRect(sx - 3, mid - 1, 8, 4);
            g.fillStyle = pal.accent;
            g.fillRect(sx - 2, mid - 4, 4, 8);
            g.fillRect(sx - 4, mid - 2, 8, 4);
        }

        // 6. Grand chiffre central embossé en 3D ("0" ou "1")
        g.textAlign = "center";
        g.textBaseline = "middle";
        g.font = "bold 36px 'Press Start 2P', monospace";
        const chiffre = estPile ? "0" : "1";

        g.fillStyle = pal.gravureOmbre;
        g.fillText(chiffre, mid + 3, mid + 5);
        g.fillStyle = pal.gravureReflet;
        g.fillText(chiffre, mid - 1.5, mid + 0.5);
        g.fillStyle = pal.gravureCorps;
        g.fillText(chiffre, mid, mid + 2);

        // 7. Inscription basse ("PILE" ou "FACE") gravée
        g.font = "bold 10px 'Press Start 2P', monospace";
        const label = estPile ? "PILE" : "FACE";
        g.fillStyle = pal.gravureOmbre;
        g.fillText(label, mid + 1.5, 96.5);
        g.fillStyle = pal.rebordClair;
        g.fillText(label, mid, 95);

        return c;
    }

    const TEXTURE_PILE = creerTexturePiece(true);
    const TEXTURE_FACE = creerTexturePiece(false);

    // --- Références DOM ---
    const canvas = document.getElementById("canvas-casino");
    const ctx = canvas.getContext("2d");
    ctx.imageSmoothingEnabled = false;

    const CW = 420;
    const CH = 215;

    const inputMise = document.getElementById("input-mise");
    const miseHudVal = document.getElementById("mise-hud-val");
    const btnAction = document.getElementById("btn-action");
    const msgEl = document.getElementById("message");
    const logTerminal = document.getElementById("log-terminal");
    const tvHint = document.getElementById("tv-hint");

    function setMessage(texte, type = "") {
        msgEl.textContent = texte;
        msgEl.className = type;
    }

    function logLigne(texte, classe = "info") {
        const div = document.createElement("div");
        div.className = "log-line " + classe;
        const h = new Date().toTimeString().slice(0, 5);
        div.textContent = `> [${h}] ${texte}`;
        logTerminal.prepend(div);
        while (logTerminal.children.length > 18) {
            logTerminal.removeChild(logTerminal.lastChild);
        }
    }

    // --- État global du Casino 3D ---
    const BANDE_CYLINDRE = [
        "sept", "cerise", "cafe", "diamant", "cerise", "cpu",
        "token", "cafe", "cerise", "cpu", "token", "diamant"
    ];
    const NB_CRANS = BANDE_CYLINDRE.length;
    const PAS_ANGLE = (Math.PI * 2) / NB_CRANS;

    function creerRouleau(symboleInitial) {
        const idx = Math.max(0, BANDE_CYLINDRE.indexOf(symboleInitial));
        return {
            angle: idx * PAS_ANGLE,
            vitesse: 0,
            etat: "idle",
            angleCible: idx * PAS_ANGLE,
            tempsArret: 0,
            bouncePhase: 0,
            dernierCran: idx
        };
    }

    let casino = {
        onglet: "slots", // "slots" | "dice" | "coin"
        enCours: false,
        dernierGain: 0,
        recordGain: 0,
        partiesJouees: 0,

        // État Machine à sous 3D + Levier manuel + Encadrement gagnant
        slots: {
            rouleaux: [
                creerRouleau("sept"),
                creerRouleau("sept"),
                creerRouleau("sept")
            ],
            resultatServeur: null,
            gagnants: [],
            typeGain: "",
            levierPull: 0,
            levierGrab: false,
            levierRetour: false,
            dernierCranSon: 0,
            knobPos: { x: 358, y: 78, r: 12 }
        },

        // État Dés 3D (Cube 3D rotatif)
        dice: {
            pari: "pair",
            rx: -0.42,
            ry: 0.55,
            rz: 0.12,
            vx: 0,
            vy: 0,
            vz: 0,
            targetRx: -0.42,
            targetRy: 0.55,
            targetRz: 0,
            etat: "idle",
            tempsArret: 0,
            faceActuelle: 1,
            gagneDernier: null,
            resultatServeur: null
        },

        // État Pile ou Face 3D (Cylindre 3D texturé & éclairé)
        coin: {
            choix: "pile",
            angle: 0.25,
            tiltX: -0.16,
            tiltZ: 0,
            vitesse: 0,
            angleCible: 0,
            hauteurSaut: 0,
            etat: "idle", // "idle" | "flip" | "settle"
            tempsArret: 0,
            gagneDernier: null,
            resultatServeur: null
        },

        particules: [],
        textesFlottants: [],
        shake: 0,
        flashOr: 0,
        curseur: { x: CW / 2, y: CH / 2, actif: false, clicFlash: 0 }
    };

    function getMiseActuelle() {
        return Math.max(1, Math.floor(Number(inputMise.value) || 0));
    }

    function majTableGains() {
        const titre = document.getElementById("titre-gains");
        const badge = document.getElementById("badge-gains");
        const body = document.getElementById("gains-body");

        if (casino.onglet === "slots") {
            titre.textContent = "TABLE DES GAINS";
            badge.textContent = "3 ROULEAUX 3D";
            const table = [
                { icon: "sept",    nom: "3× JACKPOT 777", mult: "×25",  classe: "jackpot" },
                { icon: "diamant", nom: "3× DIAMANT",     mult: "×12",  classe: "rare" },
                { icon: "token",   nom: "3× TOKEN BTS",   mult: "×6",   classe: "" },
                { icon: "cpu",     nom: "3× CPU 486",     mult: "×4",   classe: "" },
                { icon: "cafe",    nom: "3× CAFÉ",        mult: "×2.5", classe: "" },
                { icon: "cerise",  nom: "3× / 2× CERISE", mult: "×2 / ×1.25", classe: "" }
            ];
            body.innerHTML = table.map(t => `
                <div class="gain-carte ${t.classe}">
                    <div class="gain-gauche">
                        <div class="gain-sprite-box"><img src="${SPRITE_URLS[t.icon]}" alt=""></div>
                        <div class="gain-nom">${t.nom}</div>
                    </div>
                    <span class="gain-mult">${t.mult}</span>
                </div>
            `).join("");
        } else if (casino.onglet === "dice") {
            titre.textContent = "COTES DES DÉS 3D";
            badge.textContent = "CUBE 3D";
            const cotes = [
                { badge: "1-6", nom: "NUMÉRO EXACT",   mult: "×5.5", classe: "jackpot" },
                { badge: "2/4", nom: "PAIR / IMPAIR",  mult: "×1.9", classe: "rare" },
                { badge: "1-3", nom: "BAS (1 À 3)",    mult: "×1.9", classe: "" },
                { badge: "4-6", nom: "HAUT (4 À 6)",   mult: "×1.9", classe: "" }
            ];
            body.innerHTML = cotes.map(c => `
                <div class="gain-carte ${c.classe}">
                    <div class="gain-gauche">
                        <div class="gain-sprite-box">${c.badge}</div>
                        <div class="gain-nom">${c.nom}</div>
                    </div>
                    <span class="gain-mult">${c.mult}</span>
                </div>
            `).join("");
        } else {
            titre.textContent = "COTES PILE OU FACE";
            badge.textContent = "PIÈCE 3D";
            const cotes = [
                { badge: "[0]", nom: "PILE (CYAN)", mult: "×1.95", classe: "rare" },
                { badge: "[1]", nom: "FACE (OR)",   mult: "×1.95", classe: "jackpot" }
            ];
            body.innerHTML = cotes.map(c => `
                <div class="gain-carte ${c.classe}">
                    <div class="gain-gauche">
                        <div class="gain-sprite-box">${c.badge}</div>
                        <div class="gain-nom">${c.nom}</div>
                    </div>
                    <span class="gain-mult">${c.mult}</span>
                </div>
            `).join("");
        }
    }

    function changerOnglet(tab) {
        if (casino.enCours) return;
        casino.onglet = tab;

        document.querySelectorAll(".btn-onglet").forEach(b => {
            b.classList.toggle("actif", b.dataset.tab === tab);
        });

        document.getElementById("options-dice").classList.toggle("visible", tab === "dice");
        document.getElementById("options-coin").classList.toggle("visible", tab === "coin");

        if (tab === "slots") {
            btnAction.textContent = "▶ TIRER LE LEVIER / SPIN";
            tvHint.textContent = "GLISSE LE LEVIER 3D VERS LE BAS · BONUS VIP ×<?= number_format($etatInitial["mult"], 1, ",", " ") ?>";
            setMessage("Attrape la boule rouge du levier 3D et glisse-la vers le bas !", "");
        } else if (tab === "dice") {
            btnAction.textContent = "🎲 LANCER LE DÉ 3D";
            tvHint.textContent = "CLIQUE SUR LE DÉ 3D OU LE BOUTON · BONUS VIP ×<?= number_format($etatInitial["mult"], 1, ",", " ") ?>";
            setMessage("Choisis ton pari et lance le dé 3D !", "");
        } else {
            btnAction.textContent = "🪙 LANCER LA PIÈCE 3D";
            tvHint.textContent = "CLIQUE SUR LA PIÈCE 3D OU LE BOUTON · BONUS VIP ×<?= number_format($etatInitial["mult"], 1, ",", " ") ?>";
            setMessage("Choisis PILE [0] ou FACE [1] et lance la pièce 3D !", "");
        }

        majTableGains();
        majHud();
    }

    document.querySelectorAll(".btn-onglet").forEach(btn => {
        btn.addEventListener("click", () => changerOnglet(btn.dataset.tab));
    });

    // Sélection pari Dés 3D
    document.querySelectorAll("#options-dice .btn-choix").forEach(btn => {
        btn.addEventListener("click", () => {
            if (casino.enCours) return;
            casino.dice.pari = btn.dataset.pari;
            document.querySelectorAll("#options-dice .btn-choix").forEach(b => b.classList.remove("actif"));
            btn.classList.add("actif");
        });
    });

    // Sélection choix Pile ou Face 3D
    document.querySelectorAll("#options-coin .btn-choix").forEach(btn => {
        btn.addEventListener("click", () => {
            if (casino.enCours) return;
            casino.coin.choix = btn.dataset.choix;
            document.querySelectorAll("#options-coin .btn-choix").forEach(b => b.classList.remove("actif"));
            btn.classList.add("actif");
        });
    });

    function majHud() {
        document.getElementById("s-tokens").textContent = fr(solde);
        document.getElementById("s-gain").textContent = fr(casino.dernierGain);
        document.getElementById("s-record").textContent = fr(casino.recordGain);
        document.getElementById("s-parties").textContent = `${casino.partiesJouees}`;
        miseHudVal.textContent = fr(getMiseActuelle());

        btnAction.disabled = casino.enCours || solde < 1;
        document.querySelectorAll(".btn-onglet").forEach(b => {
            b.disabled = casino.enCours;
        });
    }

    inputMise.addEventListener("input", majHud);

    document.querySelectorAll(".btn-mise").forEach(btn => {
        btn.addEventListener("click", () => {
            if (casino.enCours) return;
            let nouvelleMise = 100;
            if (btn.dataset.mise) {
                nouvelleMise = Number(btn.dataset.mise);
            } else if (btn.dataset.pct) {
                nouvelleMise = Math.max(1, Math.floor(solde * Number(btn.dataset.pct)));
            }
            if (solde >= 1) {
                nouvelleMise = Math.min(Math.floor(solde), Math.max(1, nouvelleMise));
            }
            inputMise.value = String(nouvelleMise);
            majHud();
        });
    });

    function spawnParticules(x, y, couleur, nb = 20) {
        for (let i = 0; i < nb; i++) {
            const angle = Math.random() * Math.PI * 2;
            const vit = 1.1 + Math.random() * 3.6;
            casino.particules.push({
                x, y,
                vx: Math.cos(angle) * vit,
                vy: Math.sin(angle) * vit - 0.8,
                vie: 24 + Math.floor(Math.random() * 18),
                couleur: i % 3 === 0 ? "#ffffff" : couleur
            });
        }
    }

    function spawnTexte(x, y, texte, couleur = "#facc15") {
        casino.textesFlottants.push({ x, y, texte, couleur, vie: 48 });
    }

    // =========================================================================
    // 1. LOGIQUE MACHINE À SOUS 3D (AVEC LEVIER MANUEL & ENCADREMENT GAGNANT)
    // =========================================================================
    function trouverAngleCible(angleActuel, symbole) {
        const indices = [];
        for (let i = 0; i < NB_CRANS; i++) {
            if (BANDE_CYLINDRE[i] === symbole) indices.push(i);
        }
        const idxChoisi = indices[Math.floor(Math.random() * indices.length)];
        const base = idxChoisi * PAS_ANGLE;
        const toursMin = angleActuel + Math.PI * 4;
        const k = Math.ceil((toursMin - base) / (Math.PI * 2));
        return base + k * Math.PI * 2;
    }

    async function lancerSpin() {
        if (casino.enCours) return;
        const mise = getMiseActuelle();
        if (mise < 1 || mise > solde) {
            setMessage("Solde insuffisant pour cette mise !", "lose");
            return;
        }

        casino.enCours = true;
        casino.slots.resultatServeur = null;
        casino.slots.gagnants = [];
        casino.slots.typeGain = "";
        casino.slots.levierPull = 1.0;
        casino.slots.levierGrab = false;
        casino.slots.levierRetour = true;

        btnAction.textContent = "⏳ ROTATION 3D...";
        setMessage("Les cylindres 3D tournent...", "");
        SFX.leverGo();
        majHud();

        const now = performance.now();
        for (let i = 0; i < 3; i++) {
            const r = casino.slots.rouleaux[i];
            r.etat = "spin";
            r.vitesse = 19 + i * 2.5;
            r.tempsArret = now + 720 + i * 460;
        }

        try {
            const body = new URLSearchParams({ action: "spin", mise: String(mise) });
            const rep = await fetch(window.location.pathname, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/x-www-form-urlencoded",
                    "X-Requested-With": "XMLHttpRequest"
                },
                body
            });

            const data = await rep.json();
            if (!rep.ok || !data.ok) throw new Error(data.erreur || "Erreur serveur.");

            casino.slots.resultatServeur = data;
            if (data.rouleaux[0] === data.rouleaux[1]) {
                casino.slots.rouleaux[2].tempsArret += 500;
            }
        } catch (err) {
            for (const r of casino.slots.rouleaux) {
                r.etat = "idle";
                r.vitesse = 0;
            }
            casino.enCours = false;
            btnAction.textContent = "▶ TIRER LE LEVIER / SPIN";
            setMessage(err.message || "Erreur réseau.", "lose");
            logLigne("ERR: " + (err.message || "INCONNUE"), "perte");
            majHud();
        }
    }

    function finaliserSpinVisuel() {
        const data = casino.slots.resultatServeur;
        casino.enCours = false;
        btnAction.textContent = "▶ TIRER LE LEVIER / SPIN";
        if (!data) { majHud(); return; }

        solde = Number(data.tokens);
        casino.partiesJouees++;
        const gain = Number(data.gain);
        casino.dernierGain = gain;
        if (gain > casino.recordGain) casino.recordGain = gain;

        casino.slots.gagnants = Array.isArray(data.gagnants) ? data.gagnants : [];
        casino.slots.typeGain = data.type || "";
        majHud();

        if (gain > 0) {
            const estJackpot = data.type === "jackpot";
            setMessage(`${data.label} -> +${fr(gain)} tokens !`, "win");
            logLigne(`[SLOTS] ${data.label} -> +${fr(gain)}`, "gain");

            const centresX = [118, 200, 282];
            for (const idx of casino.slots.gagnants) {
                spawnParticules(centresX[idx], 113, estJackpot ? "#facc15" : "#4ade80", 16);
            }
            spawnTexte(200, 82, `+${fr(gain)}`, "#facc15");

            if (estJackpot) {
                casino.shake = 12;
                casino.flashOr = 14;
                SFX.jackpot();
            } else {
                SFX.win();
            }
        } else {
            setMessage(`Perdu (-${fr(data.mise)} tokens). Tire à nouveau le levier !`, "lose");
            logLigne(`[SLOTS] PERTE : -${fr(data.mise)}`, "perte");
            SFX.lose();
        }
    }

    // =========================================================================
    // 2. LOGIQUE DÉS 3D (CUBE 3D PROJETÉ)
    // =========================================================================
    const TARGET_ROT_DICE = {
        1: { rx: 0,            ry: 0,            rz: 0 },
        6: { rx: 0,            ry: Math.PI,      rz: 0 },
        2: { rx: 0,            ry: Math.PI / 2,  rz: 0 },
        5: { rx: 0,            ry: -Math.PI / 2, rz: 0 },
        3: { rx: -Math.PI / 2, ry: 0,            rz: 0 },
        4: { rx: Math.PI / 2,  ry: 0,            rz: 0 }
    };

    async function lancerDe3D() {
        if (casino.enCours) return;
        const mise = getMiseActuelle();
        if (mise < 1 || mise > solde) {
            setMessage("Solde insuffisant pour cette mise !", "lose");
            return;
        }

        casino.enCours = true;
        casino.dice.etat = "roll";
        casino.dice.gagneDernier = null;
        casino.dice.resultatServeur = null;
        casino.dice.vx = 14 + Math.random() * 6;
        casino.dice.vy = 16 + Math.random() * 6;
        casino.dice.vz = 9 + Math.random() * 5;
        casino.dice.tempsArret = performance.now() + 950;

        btnAction.textContent = "⏳ LANCER EN COURS...";
        setMessage("Le dé 3D roule...", "");
        SFX.diceRoll();
        majHud();

        try {
            const body = new URLSearchParams({
                action: "dice",
                mise: String(mise),
                pari: casino.dice.pari
            });
            const rep = await fetch(window.location.pathname, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/x-www-form-urlencoded",
                    "X-Requested-With": "XMLHttpRequest"
                },
                body
            });
            const data = await rep.json();
            if (!rep.ok || !data.ok) throw new Error(data.erreur || "Erreur serveur.");

            casino.dice.resultatServeur = data;
            const cible = TARGET_ROT_DICE[data.face] || TARGET_ROT_DICE[1];
            const kX = Math.ceil((casino.dice.rx + Math.PI * 4 - cible.rx) / (Math.PI * 2));
            const kY = Math.ceil((casino.dice.ry + Math.PI * 4 - cible.ry) / (Math.PI * 2));
            const kZ = Math.ceil((casino.dice.rz + Math.PI * 2 - cible.rz) / (Math.PI * 2));
            casino.dice.targetRx = cible.rx + kX * Math.PI * 2;
            casino.dice.targetRy = cible.ry + kY * Math.PI * 2;
            casino.dice.targetRz = cible.rz + kZ * Math.PI * 2;
        } catch (err) {
            casino.dice.etat = "idle";
            casino.enCours = false;
            btnAction.textContent = "🎲 LANCER LE DÉ 3D";
            setMessage(err.message || "Erreur réseau.", "lose");
            majHud();
        }
    }

    function finaliserDe3D() {
        const data = casino.dice.resultatServeur;
        casino.enCours = false;
        btnAction.textContent = "🎲 LANCER LE DÉ 3D";
        if (!data) { majHud(); return; }

        solde = Number(data.tokens);
        casino.partiesJouees++;
        const gain = Number(data.gain);
        casino.dernierGain = gain;
        if (gain > casino.recordGain) casino.recordGain = gain;
        casino.dice.faceActuelle = Number(data.face);
        casino.dice.gagneDernier = Boolean(data.gagne);
        majHud();

        if (data.gagne) {
            setMessage(`${data.label} -> +${fr(gain)} tokens !`, "win");
            logLigne(`[DÉ 3D] ${data.label} -> +${fr(gain)}`, "gain");
            spawnParticules(210, 106, "#facc15", 30);
            spawnTexte(210, 62, `+${fr(gain)}`, "#facc15");
            SFX.win();
        } else {
            setMessage(`${data.label} -> Perdu (-${fr(data.mise)}).`, "lose");
            logLigne(`[DÉ 3D] ${data.label} -> -${fr(data.mise)}`, "perte");
            casino.shake = 6;
            SFX.lose();
        }
    }

    // =========================================================================
    // 3. LOGIQUE PILE OU FACE 3D (PIÈCE CYLINDRIQUE 3D TEXTURÉE)
    // =========================================================================
    async function lancerPiece3D() {
        if (casino.enCours) return;
        const mise = getMiseActuelle();
        if (mise < 1 || mise > solde) {
            setMessage("Solde insuffisant pour cette mise !", "lose");
            return;
        }

        casino.enCours = true;
        casino.coin.etat = "flip";
        casino.coin.gagneDernier = null;
        casino.coin.resultatServeur = null;
        casino.coin.vitesse = 24;
        casino.coin.tempsArret = performance.now() + 950;

        btnAction.textContent = "⏳ LANCER EN COURS...";
        setMessage("La pièce 3D tournoie en l'air...", "");
        SFX.coinFlip();
        majHud();

        try {
            const body = new URLSearchParams({
                action: "coin",
                mise: String(mise),
                choix: casino.coin.choix
            });
            const rep = await fetch(window.location.pathname, {
                method: "POST",
                credentials: "same-origin",
                headers: {
                    "Content-Type": "application/x-www-form-urlencoded",
                    "X-Requested-With": "XMLHttpRequest"
                },
                body
            });
            const data = await rep.json();
            if (!rep.ok || !data.ok) throw new Error(data.erreur || "Erreur serveur.");

            casino.coin.resultatServeur = data;
            const baseCible = data.tirage === "pile" ? 0 : Math.PI;
            const k = Math.ceil((casino.coin.angle + Math.PI * 6 - baseCible) / (Math.PI * 2));
            casino.coin.angleCible = baseCible + k * Math.PI * 2;
        } catch (err) {
            casino.coin.etat = "idle";
            casino.enCours = false;
            btnAction.textContent = "🪙 LANCER LA PIÈCE 3D";
            setMessage(err.message || "Erreur réseau.", "lose");
            majHud();
        }
    }

    function finaliserPiece3D() {
        const data = casino.coin.resultatServeur;
        casino.enCours = false;
        btnAction.textContent = "🪙 LANCER LA PIÈCE 3D";
        if (!data) { majHud(); return; }

        solde = Number(data.tokens);
        casino.partiesJouees++;
        const gain = Number(data.gain);
        casino.dernierGain = gain;
        if (gain > casino.recordGain) casino.recordGain = gain;
        casino.coin.gagneDernier = Boolean(data.gagne);
        majHud();

        if (data.gagne) {
            setMessage(`${data.label} -> +${fr(gain)} tokens !`, "win");
            logLigne(`[PIÈCE 3D] ${data.label} -> +${fr(gain)}`, "gain");
            spawnParticules(210, 106, "#facc15", 32);
            spawnTexte(210, 62, `+${fr(gain)}`, "#facc15");
            SFX.win();
        } else {
            setMessage(`${data.label} -> Perdu (-${fr(data.mise)}).`, "lose");
            logLigne(`[PIÈCE 3D] ${data.label} -> -${fr(data.mise)}`, "perte");
            casino.shake = 6;
            SFX.lose();
        }
    }

    // =========================================================================
    // RENDUS 3D DES 3 ONGLETS SUR LE CANVAS CRT
    // =========================================================================
    function dessinerFondSalle(now) {
        ctx.fillStyle = "#0b1120";
        ctx.fillRect(0, 0, CW, CH);

        ctx.fillStyle = "#131c31";
        for (let gx = 0; gx < CW; gx += 20) ctx.fillRect(gx, 0, 1, CH);
        for (let gy = 0; gy < CH; gy += 20) ctx.fillRect(0, gy, CW, 1);

        const pulse = Math.sin(now / 350) * 0.5 + 0.5;
        ctx.fillStyle = `rgba(56, 189, 248, ${(0.04 + pulse * 0.04).toFixed(3)})`;
        ctx.fillRect(46, 10, 308, 195);
    }

    // --- Rendu 1 : Machine à sous 3D + Levier manuel + Encadrement gagnant ---
    function dessinerBorne3D(now) {
        ctx.fillStyle = "#05070d";
        ctx.fillRect(62, 18, 282, 188);

        // Toit biseauté 3D
        ctx.fillStyle = "#334155";
        ctx.beginPath();
        ctx.moveTo(68, 10);
        ctx.lineTo(332, 10);
        ctx.lineTo(340, 22);
        ctx.lineTo(60, 22);
        ctx.closePath();
        ctx.fill();

        // Façade 3D
        ctx.fillStyle = "#1e293b";
        ctx.fillRect(60, 22, 280, 180);
        ctx.strokeStyle = "#475569";
        ctx.lineWidth = 2;
        ctx.strokeRect(60, 22, 280, 180);

        ctx.fillStyle = "#64748b";
        ctx.fillRect(61, 23, 4, 178);
        ctx.fillStyle = "#0f172a";
        ctx.fillRect(335, 23, 4, 178);

        // Fronton lumineux
        ctx.fillStyle = "#090d16";
        ctx.fillRect(74, 27, 252, 22);
        ctx.strokeStyle = "#facc15";
        ctx.lineWidth = 2;
        ctx.strokeRect(74, 27, 252, 22);

        const phase = Math.floor(now / 140) % 2;
        for (let lx = 79; lx <= 319; lx += 12) {
            const on = ((lx / 12) + phase) % 2 === 0;
            ctx.fillStyle = on ? "#facc15" : "#713f12";
            ctx.fillRect(lx, 29, 3, 2);
            ctx.fillRect(lx, 45, 3, 2);
        }

        ctx.font = "8px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        ctx.fillStyle = "#4ade80";
        ctx.fillText("★ BTS VEGAS 3D ★", 200, 42);

        // Cavité 3D des cylindres
        ctx.fillStyle = "#060911";
        ctx.fillRect(74, 54, 252, 118);
        ctx.strokeStyle = "#38bdf8";
        ctx.lineWidth = 2;
        ctx.strokeRect(74, 54, 252, 118);

        const centresX = [118, 200, 282];
        const centreY = 113;
        const rayon = 53;
        const largeurDrum = 72;

        for (let i = 0; i < 3; i++) {
            const cx = centresX[i];
            const rouleau = casino.slots.rouleaux[i];

            ctx.fillStyle = "#e2e8f0";
            ctx.fillRect(cx - largeurDrum / 2, centreY - rayon, largeurDrum, rayon * 2);

            ctx.fillStyle = "#94a3b8";
            ctx.fillRect(cx - largeurDrum / 2, centreY - rayon, 4, rayon * 2);
            ctx.fillRect(cx + largeurDrum / 2 - 4, centreY - rayon, 4, rayon * 2);

            const faces = [];
            for (let c = 0; c < NB_CRANS; c++) {
                let theta = (c * PAS_ANGLE - rouleau.angle) % (Math.PI * 2);
                if (theta > Math.PI) theta -= Math.PI * 2;
                if (theta < -Math.PI) theta += Math.PI * 2;
                const z = Math.cos(theta);
                if (z > 0.12) faces.push({ cran: c, theta, z });
            }
            faces.sort((a, b) => a.z - b.z);

            for (const f of faces) {
                const yProj = centreY + Math.sin(f.theta) * rayon;
                const scaleY = f.z;
                const scaleX = 0.86 + 0.14 * f.z;
                const sym = BANDE_CYLINDRE[f.cran];

                const wDessin = Math.round(34 * scaleX);
                const hDessin = Math.max(4, Math.round(34 * scaleY));
                const dx = Math.round(cx - wDessin / 2);
                const dy = Math.round(yProj - hDessin / 2);

                const ySep = Math.round(centreY + Math.sin(f.theta - PAS_ANGLE * 0.5) * rayon);
                if (ySep > centreY - rayon + 2 && ySep < centreY + rayon - 2) {
                    ctx.fillStyle = "#cbd5e1";
                    ctx.fillRect(cx - largeurDrum / 2 + 4, ySep, largeurDrum - 8, 1);
                }

                ctx.drawImage(SPRITES[sym], dx, dy, wDessin, hDessin);

                const ombre = (1 - f.z) * 0.68;
                if (ombre > 0.04) {
                    ctx.fillStyle = `rgba(9, 13, 22, ${ombre.toFixed(2)})`;
                    ctx.fillRect(cx - largeurDrum / 2, dy - 2, largeurDrum, hDessin + 4);
                }
            }

            ctx.fillStyle = "rgba(9, 13, 22, 0.58)";
            ctx.fillRect(cx - largeurDrum / 2, centreY - rayon, largeurDrum, 12);
            ctx.fillRect(cx - largeurDrum / 2, centreY + rayon - 12, largeurDrum, 12);

            ctx.fillStyle = "rgba(255, 255, 255, 0.22)";
            ctx.fillRect(cx - largeurDrum / 2 + 6, centreY - 14, largeurDrum - 12, 4);
        }

        // Montants entre cylindres
        ctx.fillStyle = "#1e293b";
        ctx.fillRect(156, 56, 6, 114);
        ctx.fillRect(238, 56, 6, 114);

        // Ligne de paiement centrale
        ctx.fillStyle = "rgba(239, 68, 68, 0.55)";
        ctx.fillRect(76, centreY - 1, 248, 2);

        // ENCADREMENT PIXEL ART DES SYMBOLES GAGNANTS
        if (!casino.enCours && casino.slots.gagnants.length > 0) {
            const clignote = Math.floor(now / 150) % 2 === 0;
            const estJackpot = casino.slots.typeGain === "jackpot";
            const couleurCadre = estJackpot
                ? (clignote ? "#facc15" : "#ef4444")
                : (clignote ? "#4ade80" : "#facc15");

            for (const idx of casino.slots.gagnants) {
                const cx = centresX[idx];
                const bx = cx - 33;
                const by = centreY - 23;
                const bw = 66;
                const bh = 46;

                ctx.fillStyle = estJackpot ? "rgba(250, 204, 21, 0.16)" : "rgba(74, 222, 128, 0.14)";
                ctx.fillRect(bx, by, bw, bh);

                ctx.strokeStyle = couleurCadre;
                ctx.lineWidth = 3;
                ctx.strokeRect(bx, by, bw, bh);

                ctx.fillStyle = "#ffffff";
                ctx.fillRect(bx - 2, by - 2, 7, 3);
                ctx.fillRect(bx - 2, by - 2, 3, 7);
                ctx.fillRect(bx + bw - 5, by - 2, 7, 3);
                ctx.fillRect(bx + bw - 1, by - 2, 3, 7);
                ctx.fillRect(bx - 2, by + bh - 1, 7, 3);
                ctx.fillRect(bx - 2, by + bh - 5, 3, 7);
                ctx.fillRect(bx + bw - 5, by + bh - 1, 7, 3);
                ctx.fillRect(bx + bw - 1, by + bh - 5, 3, 7);
            }
        }

        // Console inférieure LED
        ctx.fillStyle = "#0f172a";
        ctx.fillRect(74, 177, 252, 19);
        ctx.strokeStyle = "#334155";
        ctx.strokeRect(74, 177, 252, 19);

        ctx.font = "6px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        if (casino.enCours) {
            ctx.fillStyle = "#38bdf8";
            ctx.fillText("ROTATION DES CYLINDRES...", 200, 189);
        } else if (casino.slots.gagnants.length > 0) {
            ctx.fillStyle = "#4ade80";
            ctx.fillText(`GAIN : +${fr(casino.dernierGain)}`, 200, 189);
        } else if (casino.slots.levierGrab) {
            const pct = Math.min(100, Math.round((casino.slots.levierPull / 0.88) * 100));
            ctx.fillStyle = "#facc15";
            ctx.fillText(`TENSION LEVIER : ${pct}%`, 200, 189);
        } else {
            ctx.fillStyle = "#94a3b8";
            ctx.fillText("GLISSE LE LEVIER 3D ↓", 200, 189);
        }

        dessinerLevier3D(now);
    }

    function dessinerLevier3D(now) {
        const baseX = 340;
        const baseY = 128;

        ctx.fillStyle = "#334155";
        ctx.fillRect(baseX, baseY - 14, 14, 28);
        ctx.strokeStyle = "#64748b";
        ctx.strokeRect(baseX, baseY - 14, 14, 28);
        ctx.fillStyle = "#0f172a";
        ctx.fillRect(baseX + 3, baseY - 8, 8, 16);

        const jaugeX = 386;
        const jaugeY = 66;
        const jaugeH = 110;
        ctx.fillStyle = "#0f172a";
        ctx.fillRect(jaugeX, jaugeY, 8, jaugeH);
        ctx.strokeStyle = "#334155";
        ctx.lineWidth = 1;
        ctx.strokeRect(jaugeX, jaugeY, 8, jaugeH);

        const ratio = Math.min(1, casino.slots.levierPull / 0.88);
        const fillH = Math.round(jaugeH * ratio);
        ctx.fillStyle = ratio >= 0.85 ? "#22c55e" : (ratio > 0.4 ? "#facc15" : "#38bdf8");
        ctx.fillRect(jaugeX + 1, jaugeY + 1, 6, Math.max(0, fillH - 2));

        const seuilY = Math.round(jaugeY + jaugeH * 0.88);
        ctx.fillStyle = "#ef4444";
        ctx.fillRect(jaugeX - 2, seuilY, 12, 2);

        const angleLevier = -0.85 + casino.slots.levierPull * 1.7;
        const longueurBras = 68 * Math.cos(angleLevier * 0.35);
        const knobX = Math.round(baseX + 18 + Math.cos(angleLevier) * 14);
        const knobY = Math.round(baseY + Math.sin(angleLevier) * longueurBras);
        const rBoule = Math.round(11 + Math.cos(angleLevier) * 2);

        casino.slots.knobPos = { x: knobX, y: knobY, r: rBoule + 6 };

        ctx.strokeStyle = "#475569";
        ctx.lineWidth = 6;
        ctx.beginPath();
        ctx.moveTo(baseX + 8, baseY);
        ctx.lineTo(knobX, knobY);
        ctx.stroke();

        ctx.strokeStyle = "#cbd5e1";
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.moveTo(baseX + 7, baseY - 1);
        ctx.lineTo(knobX - 1, knobY - 1);
        ctx.stroke();

        const survole = !casino.enCours && Math.hypot(casino.curseur.x - knobX, casino.curseur.y - knobY) <= rBoule + 8;
        if (survole || casino.slots.levierGrab) {
            ctx.strokeStyle = "#facc15";
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.arc(knobX, knobY, rBoule + 3, 0, Math.PI * 2);
            ctx.stroke();
        }

        ctx.fillStyle = "#7f1d1d";
        ctx.beginPath();
        ctx.arc(knobX, knobY, rBoule, 0, Math.PI * 2);
        ctx.fill();

        ctx.fillStyle = casino.slots.levierGrab ? "#f87171" : "#ef4444";
        ctx.beginPath();
        ctx.arc(knobX - 1, knobY - 1, rBoule - 2, 0, Math.PI * 2);
        ctx.fill();

        ctx.fillStyle = "#fecaca";
        ctx.fillRect(knobX - 5, knobY - 5, 3, 3);

        if (!casino.enCours && !casino.slots.levierGrab && casino.slots.levierPull < 0.05) {
            const bob = Math.round(Math.sin(now / 180) * 3);
            ctx.fillStyle = "#facc15";
            ctx.font = "6px 'Press Start 2P', monospace";
            ctx.textAlign = "center";
            ctx.fillText("↓", knobX, knobY + rBoule + 11 + bob);
        }
    }

    // --- Rendu 2 : Dés 3D (Cube 3D projeté avec faces et points en perspective) ---
    const CUBE_VERTICES = [
        [-1, -1, -1], [ 1, -1, -1], [ 1,  1, -1], [-1,  1, -1],
        [-1, -1,  1], [ 1, -1,  1], [ 1,  1,  1], [-1,  1,  1]
    ];
    const CUBE_FACES = [
        { num: 1, idx: [0, 1, 2, 3], pips: [[0, 0]] },
        { num: 6, idx: [5, 4, 7, 6], pips: [[-0.48, -0.52], [0.48, -0.52], [-0.48, 0], [0.48, 0], [-0.48, 0.52], [0.48, 0.52]] },
        { num: 2, idx: [1, 5, 6, 2], pips: [[-0.45, -0.45], [0.45, 0.45]] },
        { num: 5, idx: [4, 0, 3, 7], pips: [[-0.48, -0.48], [0.48, -0.48], [0, 0], [-0.48, 0.48], [0.48, 0.48]] },
        { num: 3, idx: [3, 2, 6, 7], pips: [[-0.48, -0.48], [0, 0], [0.48, 0.48]] },
        { num: 4, idx: [4, 5, 1, 0], pips: [[-0.45, -0.45], [0.45, -0.45], [-0.45, 0.45], [0.45, 0.45]] }
    ];

    function rot3D(v, rx, ry, rz) {
        let [x, y, z] = v;
        const cx = Math.cos(rx), sx = Math.sin(rx);
        let y1 = y * cx - z * sx;
        let z1 = y * sx + z * cx;

        const cy = Math.cos(ry), sy = Math.sin(ry);
        let x2 = x * cy + z1 * sy;
        let z2 = -x * sy + z1 * cy;

        const cz = Math.cos(rz), sz = Math.sin(rz);
        let x3 = x2 * cz - y1 * sz;
        let y3 = x2 * sz + y1 * cz;

        return { x: x3, y: y3, z: z2 };
    }

    function proj3D(p, cx, cy, taille) {
        const dist = 4.2;
        const f = dist / (dist + p.z);
        return {
            x: cx + p.x * taille * f,
            y: cy + p.y * taille * f,
            f
        };
    }

    function dessinerSceneDe3D(now) {
        ctx.fillStyle = "#090e1a";
        ctx.fillRect(48, 16, 324, 182);
        ctx.strokeStyle = "#38bdf8";
        ctx.lineWidth = 2;
        ctx.strokeRect(48, 16, 324, 182);

        ctx.font = "8px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        ctx.fillStyle = "#facc15";
        ctx.fillText("★ ARÈNE DÉS 3D ★", 210, 34);

        const d = casino.dice;
        const sautY = d.etat === "roll" ? Math.abs(Math.sin(now / 70)) * 12 : 0;
        const cx = 210;
        const cy = 104 - sautY;

        ctx.fillStyle = "rgba(0, 0, 0, 0.55)";
        ctx.beginPath();
        ctx.ellipse(210, 158, 42 - sautY * 0.6, 11, 0, 0, Math.PI * 2);
        ctx.fill();

        const rotVerts = CUBE_VERTICES.map(v => rot3D(v, d.rx, d.ry, d.rz));
        const facesVisibles = [];

        for (const face of CUBE_FACES) {
            const p0 = rotVerts[face.idx[0]];
            const p1 = rotVerts[face.idx[1]];
            const p2 = rotVerts[face.idx[2]];
            const p3 = rotVerts[face.idx[3]];

            const ux = p1.x - p0.x, uy = p1.y - p0.y;
            const vx = p2.x - p0.x, vy = p2.y - p0.y;
            const nz = ux * vy - uy * vx;

            if (nz > 0.05) {
                const zMoy = (p0.z + p1.z + p2.z + p3.z) / 4;
                facesVisibles.push({ face, pts3: [p0, p1, p2, p3], nz, zMoy });
            }
        }

        facesVisibles.sort((a, b) => b.zMoy - a.zMoy);

        for (const item of facesVisibles) {
            const pts2 = item.pts3.map(p => proj3D(p, cx, cy, 40));
            const lum = Math.min(1, Math.max(0.45, 0.45 + item.nz * 0.14));
            const r = Math.round(235 * lum);
            const g = Math.round(242 * lum);
            const b = Math.round(252 * lum);

            ctx.fillStyle = `rgb(${r},${g},${b})`;
            ctx.beginPath();
            ctx.moveTo(pts2[0].x, pts2[0].y);
            ctx.lineTo(pts2[1].x, pts2[1].y);
            ctx.lineTo(pts2[2].x, pts2[2].y);
            ctx.lineTo(pts2[3].x, pts2[3].y);
            ctx.closePath();
            ctx.fill();

            ctx.strokeStyle = "#0f172a";
            ctx.lineWidth = 2;
            ctx.stroke();

            const [q0, q1, q2, q3] = item.pts3;
            for (const [u, v] of item.face.pips) {
                const su = (u + 1) / 2;
                const sv = (v + 1) / 2;
                const px = (1 - su) * (1 - sv) * q0.x + su * (1 - sv) * q1.x + su * sv * q2.x + (1 - su) * sv * q3.x;
                const py = (1 - su) * (1 - sv) * q0.y + su * (1 - sv) * q1.y + su * sv * q2.y + (1 - su) * sv * q3.y;
                const pz = (1 - su) * (1 - sv) * q0.z + su * (1 - sv) * q1.z + su * sv * q2.z + (1 - su) * sv * q3.z;
                const pr = proj3D({ x: px, y: py, z: pz }, cx, cy, 40);

                const rayonPip = Math.max(2.2, 4.2 * pr.f);
                ctx.fillStyle = (item.face.num === 1 || item.face.num === 6) ? "#ef4444" : "#0f172a";
                ctx.beginPath();
                ctx.arc(pr.x, pr.y, rayonPip, 0, Math.PI * 2);
                ctx.fill();
            }
        }

        if (!casino.enCours && d.gagneDernier === true) {
            const clignote = Math.floor(now / 150) % 2 === 0;
            ctx.strokeStyle = clignote ? "#4ade80" : "#facc15";
            ctx.lineWidth = 3;
            ctx.strokeRect(148, 48, 124, 112);
        }

        ctx.fillStyle = "#131c31";
        ctx.fillRect(66, 170, 288, 20);
        ctx.strokeStyle = "#334155";
        ctx.strokeRect(66, 170, 288, 20);

        ctx.font = "6px 'Press Start 2P', monospace";
        ctx.fillStyle = "#38bdf8";
        ctx.fillText(`PARI ACTIF : ${d.pari.toUpperCase()}`, 210, 183);
    }

    // --- Rendu 3 : Pièce 3D Cylindrique Projetée (36 segments + textures gravées + reflet) ---
    function dessinerScenePiece3D(now) {
        // Cadre de l'arène Pile ou Face 3D
        ctx.fillStyle = "#080c17";
        ctx.fillRect(48, 16, 324, 182);

        // Faisceau de projecteur vertical doux
        const spotGrad = ctx.createRadialGradient(210, 102, 8, 210, 102, 115);
        spotGrad.addColorStop(0, "rgba(250, 204, 21, 0.14)");
        spotGrad.addColorStop(0.6, "rgba(56, 189, 248, 0.05)");
        spotGrad.addColorStop(1, "rgba(8, 12, 23, 0)");
        ctx.fillStyle = spotGrad;
        ctx.fillRect(50, 18, 320, 178);

        // Sol en perspective 3D sous la pièce
        ctx.strokeStyle = "rgba(56, 189, 248, 0.18)";
        ctx.lineWidth = 1;
        for (let gx = -3; gx <= 3; gx++) {
            ctx.beginPath();
            ctx.moveTo(210 + gx * 22, 142);
            ctx.lineTo(210 + gx * 46, 168);
            ctx.stroke();
        }
        ctx.beginPath();
        ctx.moveTo(106, 152);
        ctx.lineTo(314, 152);
        ctx.moveTo(82, 164);
        ctx.lineTo(338, 164);
        ctx.stroke();

        ctx.strokeStyle = "#facc15";
        ctx.lineWidth = 2;
        ctx.strokeRect(48, 16, 324, 182);

        ctx.font = "8px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        ctx.fillStyle = "#4ade80";
        ctx.fillText("★ PILE OU FACE 3D ★", 210, 34);

        const c = casino.coin;
        const cx = 210;
        const cy = 101 - c.hauteurSaut;

        // Ombre portée dynamique au sol
        const rayonOmbre = Math.max(14, 38 - c.hauteurSaut * 0.45);
        ctx.fillStyle = "rgba(0, 0, 0, 0.62)";
        ctx.beginPath();
        ctx.ellipse(210, 156, rayonOmbre, 9, 0, 0, Math.PI * 2);
        ctx.fill();

        // Paramètres géométriques 3D de la pièce (cylindre à 36 facettes)
        const SEGMENTS = 36;
        const R = 1.02;      // Rayon normalisé dans l'espace 3D
        const HZ = 0.24;     // Demi-épaisseur de la tranche métallique
        const ECHELLE = 38;  // Échelle de projection écran

        const front3D = [];
        const back3D = [];
        const front2D = [];
        const back2D = [];

        for (let i = 0; i < SEGMENTS; i++) {
            const theta = (i / SEGMENTS) * Math.PI * 2;
            const lx = Math.cos(theta) * R;
            const ly = Math.sin(theta) * R;

            const pf = rot3D([lx, ly, -HZ], c.tiltX, c.angle, c.tiltZ);
            const pb = rot3D([lx, ly, +HZ], c.tiltX, c.angle, c.tiltZ);

            front3D.push(pf);
            back3D.push(pb);
            front2D.push(proj3D(pf, cx, cy, ECHELLE));
            back2D.push(proj3D(pb, cx, cy, ECHELLE));
        }

        // Normale de la face PILE (-Z en local) pour savoir quelle face est tournée vers la caméra
        const nPile = rot3D([0, 0, -1], c.tiltX, c.angle, c.tiltZ);
        const montrePile = nPile.z <= 0; // -Z pointe vers la caméra dans proj3D

        // 1. Construction et tri en profondeur des facettes de la tranche cannelée 3D
        const quadsTranche = [];
        for (let i = 0; i < SEGMENTS; i++) {
            const j = (i + 1) % SEGMENTS;
            const zMoy = (front3D[i].z + front3D[j].z + back3D[i].z + back3D[j].z) * 0.25;

            const midAngle = ((i + 0.5) / SEGMENTS) * Math.PI * 2;
            const nSide = rot3D([Math.cos(midAngle), Math.sin(midAngle), 0], c.tiltX, c.angle, c.tiltZ);

            // Éclairage directionnel haut-gauche-avant (-0.45, -0.65, -0.62)
            const lum = Math.max(0.18, Math.min(1, 0.42 + (-nSide.x * 0.45 - nSide.y * 0.65 - nSide.z * 0.62) * 0.65));
            quadsTranche.push({ i, j, zMoy, lum, cannelure: i % 2 === 0 });
        }
        quadsTranche.sort((a, b) => b.zMoy - a.zMoy);

        for (const q of quadsTranche) {
            const p0 = front2D[q.i];
            const p1 = front2D[q.j];
            const p2 = back2D[q.j];
            const p3 = back2D[q.i];

            const baseR = q.cannelure ? 250 : 185;
            const baseG = q.cannelure ? 204 : 130;
            const baseB = q.cannelure ? 24  : 12;

            ctx.fillStyle = `rgb(${Math.round(baseR * q.lum)}, ${Math.round(baseG * q.lum)}, ${Math.round(baseB * q.lum)})`;
            ctx.beginPath();
            ctx.moveTo(p0.x, p0.y);
            ctx.lineTo(p1.x, p1.y);
            ctx.lineTo(p2.x, p2.y);
            ctx.lineTo(p3.x, p3.y);
            ctx.closePath();
            ctx.fill();

            // Arête de cannelure fine
            ctx.strokeStyle = q.cannelure ? "rgba(254, 240, 138, 0.35)" : "rgba(69, 26, 3, 0.55)";
            ctx.lineWidth = 0.7;
            ctx.stroke();
        }

        // 2. Rendu de la face visible (PILE [0] ou FACE [1]) plaquée en 3D
        const polyVisible = montrePile ? front2D : back2D;
        const zCap = montrePile ? -HZ : +HZ;
        const xAxisSign = montrePile ? 1 : -1; // Évite l'effet miroir quand FACE est retournée

        const c3 = rot3D([0, 0, zCap], c.tiltX, c.angle, c.tiltZ);
        const u3 = rot3D([xAxisSign * R, 0, zCap], c.tiltX, c.angle, c.tiltZ);
        const v3 = rot3D([0, R, zCap], c.tiltX, c.angle, c.tiltZ);

        const c2 = proj3D(c3, cx, cy, ECHELLE);
        const u2 = proj3D(u3, cx, cy, ECHELLE);
        const v2 = proj3D(v3, cx, cy, ECHELLE);

        ctx.save();
        ctx.beginPath();
        for (let i = 0; i < SEGMENTS; i++) {
            if (i === 0) ctx.moveTo(polyVisible[i].x, polyVisible[i].y);
            else ctx.lineTo(polyVisible[i].x, polyVisible[i].y);
        }
        ctx.closePath();
        ctx.clip();

        // Projection affine 3D de la texture 128x128 sur le disque incliné
        const tex = montrePile ? TEXTURE_PILE : TEXTURE_FACE;
        const ux = (u2.x - c2.x) / 64;
        const uy = (u2.y - c2.y) / 64;
        const vx = (v2.x - c2.x) / 64;
        const vy = (v2.y - c2.y) / 64;

        ctx.save();
        ctx.setTransform(ux, uy, vx, vy, c2.x, c2.y);
        ctx.drawImage(tex, -64, -64, 128, 128);
        ctx.restore();

        // Ombrage directionnel + reflet métallique glissant selon l'angle 3D
        const nVis = montrePile ? nPile : { x: -nPile.x, y: -nPile.y, z: -nPile.z };
        const eclairementFace = Math.max(0.25, Math.min(1, -nVis.z));
        if (eclairementFace < 0.96) {
            ctx.fillStyle = `rgba(6, 10, 20, ${((1 - eclairementFace) * 0.55).toFixed(2)})`;
            ctx.fillRect(cx - 60, cy - 60, 120, 120);
        }

        // Bande de reflet spéculaire animée
        const glintOffset = nVis.x * 48 + Math.sin(now / 520) * 10;
        const glintGrad = ctx.createLinearGradient(cx - 45 + glintOffset, cy - 45, cx + 15 + glintOffset, cy + 45);
        glintGrad.addColorStop(0, "rgba(255, 255, 255, 0)");
        glintGrad.addColorStop(0.45, "rgba(255, 255, 255, 0.28)");
        glintGrad.addColorStop(0.55, "rgba(255, 255, 255, 0.05)");
        glintGrad.addColorStop(1, "rgba(255, 255, 255, 0)");
        ctx.fillStyle = glintGrad;
        ctx.fillRect(cx - 60, cy - 60, 120, 120);

        ctx.restore();

        // Contour biseauté net de la face avant
        ctx.strokeStyle = montrePile ? "#bae6fd" : "#fef08a";
        ctx.lineWidth = 1.4;
        ctx.beginPath();
        for (let i = 0; i < SEGMENTS; i++) {
            if (i === 0) ctx.moveTo(polyVisible[i].x, polyVisible[i].y);
            else ctx.lineTo(polyVisible[i].x, polyVisible[i].y);
        }
        ctx.closePath();
        ctx.stroke();

        // Étincelle pixel art sur le rebord métallique
        const sparklePhase = (now / 420) % 1;
        if (sparklePhase < 0.45) {
            const idxSpk = Math.floor((now / 900) % SEGMENTS);
            const sp = polyVisible[idxSpk];
            const sz = sparklePhase < 0.22 ? 3 : 2;
            ctx.fillStyle = "#ffffff";
            ctx.fillRect(Math.round(sp.x) - sz, Math.round(sp.y), sz * 2 + 1, 1);
            ctx.fillRect(Math.round(sp.x), Math.round(sp.y) - sz, 1, sz * 2 + 1);
        }

        // Encadrement de victoire autour de la pièce 3D
        if (!casino.enCours && c.gagneDernier === true) {
            const clignote = Math.floor(now / 150) % 2 === 0;
            ctx.strokeStyle = clignote ? "#4ade80" : "#facc15";
            ctx.lineWidth = 3;
            ctx.strokeRect(148, 46, 124, 112);
        }

        ctx.fillStyle = "#131c31";
        ctx.fillRect(66, 170, 288, 20);
        ctx.strokeStyle = "#334155";
        ctx.strokeRect(66, 170, 288, 20);

        ctx.font = "6px 'Press Start 2P', monospace";
        ctx.fillStyle = c.choix === "pile" ? "#38bdf8" : "#facc15";
        ctx.fillText(`CHOIX ACTIF : ${c.choix.toUpperCase()} (${c.choix === "pile" ? "0" : "1"})`, 210, 183);
    }

    // =========================================================================
    // BOUCLE D'ANIMATION PRINCIPALE
    // =========================================================================
    let dernierFrame = performance.now();
    function boucle(now) {
        const dt = Math.min(0.05, (now - dernierFrame) / 1000);
        dernierFrame = now;

        // 1. Physique Machine à sous 3D
        if (casino.slots.levierRetour && !casino.slots.levierGrab) {
            casino.slots.levierPull = Math.max(0, casino.slots.levierPull - dt * 2.8);
            if (casino.slots.levierPull === 0) casino.slots.levierRetour = false;
        }

        let tousArretes = true;
        for (let i = 0; i < 3; i++) {
            const r = casino.slots.rouleaux[i];
            if (r.etat === "spin") {
                tousArretes = false;
                r.angle += r.vitesse * dt;
                const cranActuel = Math.floor(r.angle / PAS_ANGLE);
                if (cranActuel !== r.dernierCran) {
                    r.dernierCran = cranActuel;
                    if (i === 0) SFX.tickRouleau();
                }
                if (casino.slots.resultatServeur && now >= r.tempsArret) {
                    r.etat = "stop_prep";
                    r.angleCible = trouverAngleCible(r.angle, casino.slots.resultatServeur.rouleaux[i]);
                }
            } else if (r.etat === "stop_prep") {
                tousArretes = false;
                const reste = r.angleCible - r.angle;
                if (reste <= 0.18) {
                    r.angle = r.angleCible;
                    r.etat = "bounce";
                    r.bouncePhase = 0;
                    SFX.stopRouleau(i);
                } else {
                    const vit = Math.max(5.5, Math.min(r.vitesse, reste * 7.5));
                    r.angle += vit * dt;
                }
            } else if (r.etat === "bounce") {
                tousArretes = false;
                r.bouncePhase += dt * 16;
                if (r.bouncePhase >= Math.PI) {
                    r.angle = r.angleCible;
                    r.etat = "idle";
                } else {
                    r.angle = r.angleCible + Math.sin(r.bouncePhase) * 0.14;
                }
            }
        }
        if (casino.onglet === "slots" && casino.enCours && casino.slots.resultatServeur && tousArretes) {
            finaliserSpinVisuel();
        }

        // 2. Physique Dés 3D
        const d = casino.dice;
        if (d.etat === "roll") {
            d.rx += d.vx * dt;
            d.ry += d.vy * dt;
            d.rz += d.vz * dt;
            if (d.resultatServeur && now >= d.tempsArret) {
                d.etat = "settle";
            }
        } else if (d.etat === "settle") {
            const dx = d.targetRx - d.rx;
            const dy = d.targetRy - d.ry;
            const dz = d.targetRz - d.rz;
            if (Math.hypot(dx, dy, dz) < 0.06) {
                d.rx = d.targetRx;
                d.ry = d.targetRy;
                d.rz = d.targetRz;
                d.etat = "idle";
                finaliserDe3D();
            } else {
                d.rx += dx * Math.min(1, dt * 8);
                d.ry += dy * Math.min(1, dt * 8);
                d.rz += dz * Math.min(1, dt * 8);
            }
        } else if (casino.onglet === "dice" && !casino.enCours && d.gagneDernier === null) {
            d.ry += dt * 0.65;
        }

        // 3. Physique Pile ou Face 3D
        const c = casino.coin;
        if (c.etat === "flip") {
            c.angle += c.vitesse * dt;
            c.tiltX = -0.35 + Math.sin(c.angle * 0.5) * 0.32;
            c.tiltZ = Math.cos(c.angle * 0.35) * 0.22;
            c.hauteurSaut = Math.abs(Math.sin((now / 950) * Math.PI)) * 30;
            if (c.resultatServeur && now >= c.tempsArret) {
                c.etat = "settle";
            }
        } else if (c.etat === "settle") {
            const reste = c.angleCible - c.angle;
            c.hauteurSaut = Math.max(0, c.hauteurSaut - dt * 68);
            c.tiltX += (-0.15 - c.tiltX) * Math.min(1, dt * 8);
            c.tiltZ += (0 - c.tiltZ) * Math.min(1, dt * 8);
            if (reste <= 0.12 && c.hauteurSaut === 0) {
                c.angle = c.angleCible;
                c.tiltX = -0.15;
                c.tiltZ = 0;
                c.etat = "idle";
                finaliserPiece3D();
            } else {
                c.angle += Math.max(4.5, reste * 5.5) * dt;
            }
        } else if (casino.onglet === "coin" && !casino.enCours && c.gagneDernier === null) {
            c.angle += dt * 1.15;
            c.tiltX = -0.18 + Math.sin(now / 650) * 0.08;
            c.tiltZ = Math.cos(now / 800) * 0.06;
        }

        // Rendu Global
        ctx.save();
        if (casino.shake > 0) {
            const dx = Math.round((Math.random() - 0.5) * 6);
            const dy = Math.round((Math.random() - 0.5) * 6);
            ctx.translate(dx, dy);
            casino.shake--;
        }

        dessinerFondSalle(now);

        if (casino.onglet === "slots") {
            dessinerBorne3D(now);
        } else if (casino.onglet === "dice") {
            dessinerSceneDe3D(now);
        } else {
            dessinerScenePiece3D(now);
        }

        // Particules
        for (let i = casino.particules.length - 1; i >= 0; i--) {
            const p = casino.particules[i];
            p.x += p.vx;
            p.y += p.vy;
            p.vy += 0.08;
            p.vie--;
            ctx.fillStyle = p.couleur;
            ctx.fillRect(Math.round(p.x), Math.round(p.y), 3, 3);
            if (p.vie <= 0) casino.particules.splice(i, 1);
        }

        // Textes flottants
        ctx.font = "8px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        for (let i = casino.textesFlottants.length - 1; i >= 0; i--) {
            const tf = casino.textesFlottants[i];
            tf.y -= 0.5;
            tf.vie--;
            ctx.fillStyle = "#090a0f";
            ctx.fillText(tf.texte, Math.round(tf.x) + 1, Math.round(tf.y) + 1);
            ctx.fillStyle = tf.couleur;
            ctx.fillText(tf.texte, Math.round(tf.x), Math.round(tf.y));
            if (tf.vie <= 0) casino.textesFlottants.splice(i, 1);
        }

        if (casino.flashOr > 0) {
            casino.flashOr--;
            ctx.fillStyle = "rgba(250, 204, 21, 0.22)";
            ctx.fillRect(0, 0, CW, CH);
        }

        // Curseur Pixel Art unique
        if (casino.curseur.actif) {
            const cx = Math.round(casino.curseur.x);
            const cy = Math.round(casino.curseur.y);
            ctx.fillStyle = casino.curseur.clicFlash > 0 ? "#facc15" : "#38bdf8";
            if (casino.curseur.clicFlash > 0) casino.curseur.clicFlash--;
            ctx.fillRect(cx - 7, cy - 1, 4, 2);
            ctx.fillRect(cx + 4, cy - 1, 4, 2);
            ctx.fillRect(cx - 1, cy - 7, 2, 4);
            ctx.fillRect(cx - 1, cy + 4, 2, 4);
            ctx.fillStyle = "#f8fafc";
            ctx.fillRect(cx - 1, cy - 1, 2, 2);
        }

        ctx.restore();
        requestAnimationFrame(boucle);
    }

    // =========================================================================
    // INTERACTIONS SOURIS / TACTILE (GLISSER LE LEVIER 3D MANUELLEMENT)
    // =========================================================================
    function getCanvasCoords(e) {
        const rect = canvas.getBoundingClientRect();
        return {
            cx: ((e.clientX - rect.left) / rect.width) * CW,
            cy: ((e.clientY - rect.top) / rect.height) * CH
        };
    }

    canvas.addEventListener("pointerdown", e => {
        const { cx, cy } = getCanvasCoords(e);
        casino.curseur.x = cx;
        casino.curseur.y = cy;
        casino.curseur.actif = true;
        casino.curseur.clicFlash = 5;

        if (casino.enCours) return;

        if (casino.onglet === "slots") {
            const k = casino.slots.knobPos;
            const distKnob = Math.hypot(cx - k.x, cy - k.y);
            if (distKnob <= k.r + 8 || (cx >= 342 && cx <= 385 && cy >= 55 && cy <= 185)) {
                casino.slots.levierGrab = true;
                casino.slots.levierRetour = false;
                casino.slots.dernierCranSon = 0;
                try { canvas.setPointerCapture(e.pointerId); } catch (_) {}
            }
        } else if (casino.onglet === "dice") {
            if (Math.hypot(cx - 210, cy - 104) <= 65) {
                lancerDe3D();
            }
        } else if (casino.onglet === "coin") {
            if (Math.hypot(cx - 210, cy - 101) <= 65) {
                lancerPiece3D();
            }
        }
    });

    canvas.addEventListener("pointermove", e => {
        const { cx, cy } = getCanvasCoords(e);
        casino.curseur.x = cx;
        casino.curseur.y = cy;
        casino.curseur.actif = true;

        if (casino.onglet === "slots" && casino.slots.levierGrab && !casino.enCours) {
            const pull = Math.max(0, Math.min(1, (cy - 76) / 102));
            casino.slots.levierPull = pull;

            const cran = Math.floor(pull * 5);
            if (cran > casino.slots.dernierCranSon) {
                casino.slots.dernierCranSon = cran;
                SFX.cranLevier(pull);
            }

            if (pull >= 0.88) {
                casino.slots.levierGrab = false;
                try { canvas.releasePointerCapture(e.pointerId); } catch (_) {}
                lancerSpin();
            }
        }
    });

    function relacherLevier(e) {
        if (casino.slots.levierGrab) {
            casino.slots.levierGrab = false;
            casino.slots.levierRetour = true;
            try { canvas.releasePointerCapture(e.pointerId); } catch (_) {}
        }
    }

    canvas.addEventListener("pointerup", relacherLevier);
    canvas.addEventListener("pointercancel", relacherLevier);

    canvas.addEventListener("pointerleave", () => {
        if (!casino.slots.levierGrab) {
            casino.curseur.actif = false;
        }
    });

    btnAction.addEventListener("click", () => {
        if (casino.enCours) return;
        if (casino.onglet === "slots") lancerSpin();
        else if (casino.onglet === "dice") lancerDe3D();
        else lancerPiece3D();
    });

    window.addEventListener("keydown", e => {
        if (e.code === "Space" && document.activeElement !== inputMise) {
            e.preventDefault();
            if (!casino.enCours) {
                if (casino.onglet === "slots") lancerSpin();
                else if (casino.onglet === "dice") lancerDe3D();
                else lancerPiece3D();
            }
        }
    });

    majTableGains();
    majHud();
    requestAnimationFrame(boucle);
})();
</script>
</body>
</html>