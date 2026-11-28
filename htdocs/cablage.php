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

function charger_etat_cablage(PDO $pdo, int $idJoueur, bool $verrouiller = false): array {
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
    $tps = (float) ($partie["tokens_par_sec"] ?? ($partie["production"] ?? 0));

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
        "tps" => max(0.0, $tps),
        "mult" => $mult,
    ];
}

// Traitement AJAX de fin de partie
if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST["action"] ?? "";
    if ($action !== "terminer") {
        envoyer_json(["ok" => false, "erreur" => "Action invalide."], 400);
    }

    $score = filter_input(INPUT_POST, "score", FILTER_VALIDATE_INT);
    $cables = filter_input(INPUT_POST, "cables", FILTER_VALIDATE_INT);
    $racks = filter_input(INPUT_POST, "racks", FILTER_VALIDATE_INT);
    $maxCombo = filter_input(INPUT_POST, "max_combo", FILTER_VALIDATE_INT);

    if ($score === false || $score === null || $score < 0 || $score > 150000) {
        envoyer_json(["ok" => false, "erreur" => "Score invalide."], 400);
    }

    $cables = max(0, min(500, (int) $cables));
    $racks = max(0, min(100, (int) $racks));
    $maxCombo = max(1, min(300, (int) $maxCombo));

    try {
        $pdo->beginTransaction();
        $etat = charger_etat_cablage($pdo, $idJoueur, true);

        $gain = 0.0;
        if ($score > 0) {
            $gainBase = ($score * 25.0 + $cables * 45.0 + $racks * 180.0) * $etat["mult"];
            $echelleProd = $etat["tps"] > 0
                ? ($etat["tps"] * min(45.0, $score / 90.0))
                : ($etat["tokens"] * min(0.004, $score / 600000.0));
            $gain = floor($gainBase + $echelleProd);
        }

        $nouveauSolde = $etat["tokens"] + $gain;
        $upd = $pdo->prepare("UPDATE partie SET tokens = ? WHERE id_partie = ?");
        $upd->execute([$nouveauSolde, $etat["id_partie"]]);
        $pdo->commit();

        envoyer_json([
            "ok" => true,
            "tokens" => $nouveauSolde,
            "gain" => $gain,
            "score" => $score,
            "cables" => $cables,
            "racks" => $racks,
            "max_combo" => $maxCombo,
        ]);
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        envoyer_json([
            "ok" => false,
            "erreur" => "Erreur SQL : " . $e->getMessage()
        ], 500);
    }
}

$etatInitial = charger_etat_cablage($pdo, $idJoueur, false);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Câblage Réseau - BTSClickeur</title>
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

        /* Barre du haut identique aux autres jeux CRT */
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
            gap: 10px;
            padding: 12px 16px 8px;
            background: #090e1a;
            border-bottom: 2px solid #1e293b;
        }

        .chrono-bloc {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 0.65rem;
            color: #94a3b8;
        }

        #chrono-val {
            color: #22c55e;
            font-size: 0.78rem;
            text-shadow: 2px 2px 0 #000;
        }

        #chrono-val.alerte { color: #facc15; }
        #chrono-val.critique { color: #ef4444; }

        .jauge-temps {
            width: 170px;
            height: 10px;
            background: #131c31;
            border: 2px solid #334155;
            border-radius: 5px;
            overflow: hidden;
        }

        #jauge-fill {
            height: 100%;
            width: 100%;
            background: #22c55e;
            transition: width 0.08s linear, background-color 0.2s ease;
        }

        .combo-badge {
            font-size: 0.68rem;
            color: #38bdf8;
            background: #131c31;
            border: 2px solid #2e3a52;
            padding: 5px 10px;
            border-radius: 8px;
        }

        .combo-badge.hot {
            color: #facc15;
            border-color: #ca8a04;
        }

        #canvas-cablage {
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

        /* Panneau d'action principal */
        .panneau-action {
            background: #121724;
            border: 3px solid #2e3a52;
            border-radius: 16px;
            padding: 14px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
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

        .btn-lancer:hover:not(:disabled) {
            filter: brightness(1.12);
        }

        .btn-lancer:active:not(:disabled) {
            transform: translateY(3px);
            box-shadow: 0 1px 0 #052e16;
        }

        .btn-lancer:disabled {
            opacity: 0.45;
            cursor: default;
        }

        #message {
            min-height: 1.5em;
            font-size: 0.6rem;
            color: #38bdf8;
        }

        #message.win { color: #facc15; }
        #message.lose { color: #ef4444; }

        /* Panneaux bas (Normes RJ45 & Journal Terminal) */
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

        .normes-liste {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .norme-carte {
            background: #192133;
            border: 2px solid #334155;
            border-radius: 10px;
            padding: 8px 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .norme-carte.bonus { border-color: #4ade80; }
        .norme-carte.danger { border-color: #ef4444; }

        .norme-gauche {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }

        .norme-sprite-box {
            width: 34px;
            height: 34px;
            border-radius: 8px;
            background: #0f1521;
            border: 2px solid #2d3748;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }

        .norme-sprite-box img {
            width: 24px;
            height: 24px;
            image-rendering: pixelated;
            display: block;
        }

        .norme-texte h3 {
            margin: 0 0 3px;
            font-size: 0.58rem;
            color: #f8fafc;
        }

        .norme-texte p {
            margin: 0;
            font-family: sans-serif;
            font-size: 0.76rem;
            color: #94a3b8;
            line-height: 1.25;
        }

        .norme-pts {
            font-size: 0.56rem;
            padding: 5px 8px;
            border-radius: 6px;
            background: #0b1120;
            border: 1px solid #4ade80;
            color: #4ade80;
            white-space: nowrap;
        }

        .norme-carte.danger .norme-pts {
            border-color: #ef4444;
            color: #fca5a5;
        }

        #log-terminal {
            background: #0b1120;
            border: 2px solid #1e293b;
            border-radius: 10px;
            padding: 10px;
            height: 214px;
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
            .jauge-temps { width: 110px; }
        }
    </style>
</head>
<body>
<div class="page">
    <div class="header-crt">
        <a href="index.php">← RETOUR AU JEU</a>
        <h1>CÂBLAGE RÉSEAU</h1>
        <div class="header-actions">
            <button type="button" class="btn-crt" id="toggle-son">SON : ON</button>
            <button type="button" class="btn-crt" id="toggle-crt">CRT : ON</button>
        </div>
    </div>

    <div class="tv-boitier">
        <div class="tv-ecran">
            <div class="entete-ecran">
                <div class="chrono-bloc">
                    <span>TEMPS : <strong id="chrono-val">30.0s</strong></span>
                    <div class="jauge-temps">
                        <div id="jauge-fill"></div>
                    </div>
                </div>
                <div class="combo-badge" id="combo-badge">COMBO ×1</div>
            </div>
            <canvas id="canvas-cablage" width="420" height="215"></canvas>
            <div class="crt-overlay" id="crt-overlay"></div>
        </div>
        <div class="tv-bas">
            <span><span class="led"></span>TRINITRON BTS-98</span>
            <span>RELIER PORTS : GLISSER OU CLIC · BONUS ×<?= number_format($etatInitial["mult"], 1, ",", " ") ?></span>
        </div>
    </div>

    <div id="stats">
        <div><div class="lib">TOKENS</div><div class="val" id="s-tokens">-</div></div>
        <div><div class="lib">SCORE</div><div class="val haut" id="s-score">0 PTS</div></div>
        <div><div class="lib">RECORD</div><div class="val cyan" id="s-record">0 PTS</div></div>
        <div><div class="lib">RACKS RELIÉS</div><div class="val" id="s-racks">0</div></div>
    </div>

    <div class="panneau-action">
        <button type="button" class="btn-lancer" id="btn-start">▶ LANCER LE CÂBLAGE (30s)</button>
        <div id="message">Branche chaque port du Switch vers la Baie de Brassage correspondante.</div>
    </div>

    <div class="grille-bas">
        <section class="panneau-arcade">
            <div class="panneau-entete">
                <h2>NORMES DE BRASSAGE</h2>
                <span class="badge-info">CAT-6A</span>
            </div>
            <div class="normes-liste" id="normes-body"></div>
        </section>

        <section class="panneau-arcade">
            <div class="panneau-entete">
                <h2>JOURNAL TERMINAL</h2>
                <span class="badge-info">PATCH-84</span>
            </div>
            <div id="log-terminal">
                <div class="log-line info">&gt; SWITCH CISCO-98 EN VEILLE.</div>
            </div>
        </section>
    </div>
</div>

<script>
(() => {
    let solde = <?= json_encode($etatInitial["tokens"]) ?>;

    // --- Toggle CRT ---
    const CLE_CRT = "bts_cablage_crt";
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
        start: () => bip8Bit([[392, 0.06], [523, 0.06], [659, 0.06], [784, 0.14]]),
        select: () => bip8Bit([[520, 0.03, "square"]]),
        plug: (combo = 1) => {
            const base = Math.min(920, 420 + combo * 45);
            bip8Bit([[base, 0.04, "square"], [base * 1.35, 0.08, "triangle"]]);
        },
        rack: () => bip8Bit([[523, 0.06], [659, 0.06], [784, 0.06], [1046, 0.16]]),
        short: () => bip8Bit([[170, 0.09, "sawtooth"], [115, 0.15, "sawtooth"]]),
        tick: () => bip8Bit([[880, 0.025, "square"]]),
        win: () => bip8Bit([[523, 0.07], [659, 0.07], [784, 0.07], [1046, 0.22]])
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

    // --- Icônes Pixel Art 16x16 pour le panneau Normes RJ45 ---
    const PALETTE_ICONES = {
        ".": null,
        "C": "#38bdf8", "b": "#0284c7",
        "G": "#22c55e", "g": "#15803d",
        "Y": "#facc15", "O": "#d97706",
        "R": "#ef4444", "r": "#991b1b",
        "W": "#f8fafc", "S": "#64748b", "K": "#090d16"
    };

    const MATRICES_ICONES = {
        rj45_cyan: [
            "................",
            ".....CCCCCC.....",
            ".....CWWWWC.....",
            "....CCCCCCCC....",
            "....CYYYYYYC....",
            "....CYYYYYYC....",
            "....CCCCCCCC....",
            ".....CCCCCC.....",
            "......bbbb......",
            "......CCCC......",
            "......CCCC......",
            "......bbbb......",
            "......CCCC......",
            "......CCCC......",
            "................",
            "................"
        ],
        rack_ok: [
            "................",
            "..SSSSSSSSSSSS..",
            ".SWWWWWWWWWWWWS.",
            ".SKKKGKKKKGKKKS.",
            ".SKKKGKKKKGKKKS.",
            ".SWWWWWWWWWWWWS.",
            "..SSSSSSSSSSSS..",
            "................",
            "..SSSSSSSSSSSS..",
            ".SWWWWWWWWWWWWS.",
            ".SKKKGKKKKGKKKS.",
            ".SKKKGKKKKGKKKS.",
            ".SWWWWWWWWWWWWS.",
            "..SSSSSSSSSSSS..",
            "................",
            "................"
        ],
        etincelle: [
            "................",
            ".......YY.......",
            "....R..YY..R....",
            ".....R.YY.R.....",
            "......RYYR......",
            "..RRRRYYYYRRRR..",
            "....RRYYYYRR....",
            "..YYYYWWWWYYYY..",
            "....RRYYYYRR....",
            "..RRRRYYYYRRRR..",
            "......RYYR......",
            ".....R.YY.R.....",
            "....R..YY..R....",
            ".......YY.......",
            "................",
            "................"
        ]
    };

    const ICONE_URLS = {};
    for (const [cle, grille] of Object.entries(MATRICES_ICONES)) {
        const off = document.createElement("canvas");
        off.width = 16;
        off.height = 16;
        const octx = off.getContext("2d");
        for (let y = 0; y < 16; y++) {
            for (let x = 0; x < 16; x++) {
                const c = PALETTE_ICONES[grille[y][x]];
                if (c) {
                    octx.fillStyle = c;
                    octx.fillRect(x, y, 1, 1);
                }
            }
        }
        ICONE_URLS[cle] = off.toDataURL();
    }

    function remplirNormes() {
        const normes = [
            {
                icon: "rj45_cyan",
                nom: "BRASSAGE DIRECT RJ45",
                desc: "Relie chaque port du Switch au port de même couleur & code.",
                pts: "+80 PTS",
                classe: ""
            },
            {
                icon: "rack_ok",
                nom: "RACK COMPLET",
                desc: "Toutes les LEDs au vert : bonus de rack + gain de temps.",
                pts: "+250 PTS / +2.5s",
                classe: "bonus"
            },
            {
                icon: "etincelle",
                nom: "COURT-CIRCUIT",
                desc: "Mauvais branchement : casse le combo et retire 1.5s.",
                pts: "-1.5s",
                classe: "danger"
            }
        ];

        document.getElementById("normes-body").innerHTML = normes.map(n => `
            <div class="norme-carte ${n.classe}">
                <div class="norme-gauche">
                    <div class="norme-sprite-box"><img src="${ICONE_URLS[n.icon]}" alt=""></div>
                    <div class="norme-texte">
                        <h3>${n.nom}</h3>
                        <p>${n.desc}</p>
                    </div>
                </div>
                <span class="norme-pts">${n.pts}</span>
            </div>
        `).join("");
    }

    // --- Définition des canaux réseau (Couleur + Code texte pour accessibilité) ---
    const CANAUX = [
        { id: "WAN",  couleur: "#38bdf8", sombre: "#0284c7", clair: "#bae6fd" },
        { id: "LAN",  couleur: "#22c55e", sombre: "#15803d", clair: "#bbf7d0" },
        { id: "SRV",  couleur: "#facc15", sombre: "#ca8a04", clair: "#fef08a" },
        { id: "DMZ",  couleur: "#ef4444", sombre: "#991b1b", clair: "#fecaca" },
        { id: "VOIP", couleur: "#c084fc", sombre: "#7e22ce", clair: "#e9d5ff" },
        { id: "SAN",  couleur: "#fb923c", sombre: "#c2410c", clair: "#fed7aa" }
    ];

    // --- Références DOM & État du jeu ---
    const canvas = document.getElementById("canvas-cablage");
    const ctx = canvas.getContext("2d");
    ctx.imageSmoothingEnabled = false;

    const CW = 420;
    const CH = 215;

    const chronoVal = document.getElementById("chrono-val");
    const jaugeFill = document.getElementById("jauge-fill");
    const comboBadge = document.getElementById("combo-badge");
    const msgEl = document.getElementById("message");
    const btnStart = document.getElementById("btn-start");
    const logTerminal = document.getElementById("log-terminal");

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

    const DUREE_MANCHE = 30.0;
    let jeu = {
        actif: false,
        envoiEnCours: false,
        tempsRestant: DUREE_MANCHE,
        dernierTickSec: 6,
        score: 0,
        record: 0,
        cablesRelies: 0,
        racksTermines: 0,
        combo: 1,
        maxCombo: 1,
        portsGauche: [],
        portsDroite: [],
        cables: [],
        portSelectionne: null, // { cote: "G"|"D", index: number }
        enGlisser: false,
        rackTransition: 0,
        particules: [],
        textesFlottants: [],
        shake: 0,
        flashRouge: 0,
        flashVert: 0,
        curseur: { x: CW / 2, y: CH / 2, actif: false, clicFlash: 0 }
    };

    function majHud() {
        document.getElementById("s-tokens").textContent = fr(solde);
        document.getElementById("s-score").textContent = `${jeu.score.toLocaleString("fr-FR")} PTS`;
        document.getElementById("s-record").textContent = `${jeu.record.toLocaleString("fr-FR")} PTS`;
        document.getElementById("s-racks").textContent = `${jeu.racksTermines}`;

        chronoVal.textContent = `${jeu.tempsRestant.toFixed(1)}s`;
        const ratio = Math.max(0, Math.min(1, jeu.tempsRestant / DUREE_MANCHE));
        jaugeFill.style.width = `${(ratio * 100).toFixed(1)}%`;

        if (jeu.tempsRestant <= 6) {
            chronoVal.className = "critique";
            jaugeFill.style.backgroundColor = "#ef4444";
        } else if (jeu.tempsRestant <= 12) {
            chronoVal.className = "alerte";
            jaugeFill.style.backgroundColor = "#facc15";
        } else {
            chronoVal.className = "";
            jaugeFill.style.backgroundColor = "#22c55e";
        }

        comboBadge.textContent = `COMBO ×${jeu.combo}`;
        comboBadge.className = "combo-badge" + (jeu.combo >= 3 ? " hot" : "");
    }

    function spawnParticules(x, y, couleur, nb = 16) {
        for (let i = 0; i < nb; i++) {
            const angle = Math.random() * Math.PI * 2;
            const vit = 1.0 + Math.random() * 3.2;
            jeu.particules.push({
                x, y,
                vx: Math.cos(angle) * vit,
                vy: Math.sin(angle) * vit,
                vie: 20 + Math.floor(Math.random() * 14),
                couleur: i % 3 === 0 ? "#ffffff" : couleur
            });
        }
    }

    function spawnTexte(x, y, texte, couleur = "#facc15") {
        jeu.textesFlottants.push({ x, y, texte, couleur, vie: 42 });
    }

    function melanger(arr) {
        const copie = [...arr];
        for (let i = copie.length - 1; i > 0; i--) {
            const j = Math.floor(Math.random() * (i + 1));
            [copie[i], copie[j]] = [copie[j], copie[i]];
        }
        return copie;
    }

    function genererRack() {
        // 4 ports aux racks 1-2, 5 ports aux racks 3-4, 6 ports ensuite
        const nbPorts = jeu.racksTermines < 2 ? 4 : (jeu.racksTermines < 4 ? 5 : 6);
        const selection = melanger(CANAUX).slice(0, nbPorts);
        const gaucheCanaux = melanger(selection);
        let droiteCanaux = melanger(selection);

        // Éviter que tous les ports soient déjà alignés en face
        let alignes = 0;
        for (let i = 0; i < nbPorts; i++) {
            if (gaucheCanaux[i].id === droiteCanaux[i].id) alignes++;
        }
        if (alignes === nbPorts) {
            droiteCanaux.push(droiteCanaux.shift());
        }

        const topZone = 42;
        const botZone = CH - 22;
        const pasY = (botZone - topZone) / nbPorts;

        jeu.portsGauche = gaucheCanaux.map((canal, idx) => ({
            cote: "G",
            index: idx,
            canal,
            x: 112,
            y: Math.round(topZone + pasY * (idx + 0.5)),
            relie: false
        }));

        jeu.portsDroite = droiteCanaux.map((canal, idx) => ({
            cote: "D",
            index: idx,
            canal,
            x: 308,
            y: Math.round(topZone + pasY * (idx + 0.5)),
            relie: false
        }));

        jeu.cables = [];
        jeu.portSelectionne = null;
        jeu.enGlisser = false;
    }

    function demarrerPartie() {
        if (jeu.actif || jeu.envoiEnCours) return;
        jeu.actif = true;
        jeu.tempsRestant = DUREE_MANCHE;
        jeu.dernierTickSec = 6;
        jeu.score = 0;
        jeu.cablesRelies = 0;
        jeu.racksTermines = 0;
        jeu.combo = 1;
        jeu.maxCombo = 1;
        jeu.particules = [];
        jeu.textesFlottants = [];
        jeu.shake = 0;
        jeu.flashRouge = 0;
        jeu.flashVert = 0;
        jeu.rackTransition = 0;

        genererRack();

        btnStart.disabled = true;
        btnStart.textContent = "⚡ CÂBLAGE EN COURS...";
        setMessage("Relie les ports de même couleur entre le Switch et la Baie !", "");
        SFX.start();
        majHud();
    }

    async function terminerPartie() {
        jeu.actif = false;
        jeu.envoiEnCours = true;
        jeu.portSelectionne = null;
        jeu.enGlisser = false;
        btnStart.textContent = "⏳ SAUVEGARDE...";

        if (jeu.score > jeu.record) {
            jeu.record = jeu.score;
        }
        majHud();

        try {
            const body = new URLSearchParams({
                action: "terminer",
                score: String(jeu.score),
                cables: String(jeu.cablesRelies),
                racks: String(jeu.racksTermines),
                max_combo: String(jeu.maxCombo)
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

            const texteBrut = await rep.text();
            let data = null;
            try {
                data = JSON.parse(texteBrut);
            } catch (_) {
                setMessage("Erreur réponse serveur (HTTP " + rep.status + ")", "lose");
                logLigne("BRUT: " + texteBrut.slice(0, 70), "perte");
                return;
            }

            if (!rep.ok || !data.ok) {
                setMessage(data.erreur || "Erreur de sauvegarde.", "lose");
                logLigne(data.erreur || "Erreur serveur", "perte");
                return;
            }

            solde = Number(data.tokens);
            majHud();

            const gain = Number(data.gain);
            if (gain > 0) {
                setMessage(`Brassage terminé : ${jeu.score.toLocaleString("fr-FR")} pts -> +${fr(gain)} tokens !`, "win");
                logLigne(`${jeu.racksTermines} RACKS / ${jeu.cablesRelies} CÂBLES -> +${fr(gain)}`, "gain");
                spawnParticules(CW / 2, CH / 2, "#facc15", 45);
                SFX.win();
            } else {
                setMessage("Aucun câble branché. Relance un brassage !", "lose");
                logLigne("RACK NON CÂBLÉ : 0 TOKEN GAGNÉ.", "perte");
            }
        } catch (err) {
            setMessage("Erreur réseau lors du transfert.", "lose");
            logLigne("FETCH ERR: " + (err && err.message ? err.message : "INCONNUE"), "perte");
        } finally {
            jeu.envoiEnCours = false;
            btnStart.disabled = false;
            btnStart.textContent = "▶ RELANCER LE CÂBLAGE (30s)";
        }
    }

    // --- Rendu Pixel Art du Câble RJ45 (courbe pixellisée à pas de 2px) ---
    function dessinerCablePixel(x1, y1, x2, y2, canal, anime, now) {
        const sag = Math.min(28, Math.abs(x2 - x1) * 0.14 + 8);
        const cx = (x1 + x2) / 2;
        const cy = Math.max(y1, y2) + sag;
        const steps = 44;

        // 1. Contour sombre 6px
        ctx.fillStyle = "#090a0f";
        for (let i = 0; i <= steps; i++) {
            const t = i / steps;
            const u = 1 - t;
            const px = Math.round((u * u * x1 + 2 * u * t * cx + t * t * x2) / 2) * 2;
            const py = Math.round((u * u * y1 + 2 * u * t * cy + t * t * y2) / 2) * 2;
            ctx.fillRect(px - 3, py - 3, 6, 6);
        }

        // 2. Gaine colorée 4px + reflet clair 2px
        for (let i = 0; i <= steps; i++) {
            const t = i / steps;
            const u = 1 - t;
            const px = Math.round((u * u * x1 + 2 * u * t * cx + t * t * x2) / 2) * 2;
            const py = Math.round((u * u * y1 + 2 * u * t * cy + t * t * y2) / 2) * 2;
            ctx.fillStyle = canal.couleur;
            ctx.fillRect(px - 2, py - 2, 4, 4);
            ctx.fillStyle = canal.clair;
            ctx.fillRect(px - 1, py - 2, 2, 1);
        }

        // 3. Impulsion de données sur les câbles connectés
        if (anime) {
            const tPulse = ((now / 650) % 1);
            const u = 1 - tPulse;
            const px = Math.round((u * u * x1 + 2 * u * tPulse * cx + tPulse * tPulse * x2) / 2) * 2;
            const py = Math.round((u * u * y1 + 2 * u * tPulse * cy + tPulse * tPulse * y2) / 2) * 2;
            ctx.fillStyle = "#ffffff";
            ctx.fillRect(px - 3, py - 3, 6, 6);
        }

        // 4. Manchon connecteur RJ45 aux extrémités
        ctx.fillStyle = canal.sombre;
        ctx.fillRect(Math.round(x1) - 4, Math.round(y1) - 4, 8, 8);
        ctx.fillRect(Math.round(x2) - 4, Math.round(y2) - 4, 8, 8);
        ctx.fillStyle = canal.clair;
        ctx.fillRect(Math.round(x1) - 2, Math.round(y1) - 2, 4, 4);
        ctx.fillRect(Math.round(x2) - 2, Math.round(y2) - 2, 4, 4);
    }

    function dessinerPortRJ45(port, estSelectionne, estSurvole, now) {
        const estGauche = port.cote === "G";
        const bx = estGauche ? 24 : 302;
        const bw = 94;
        const bh = 22;
        const by = port.y - Math.floor(bh / 2);

        // Châssis du module port
        ctx.fillStyle = estSelectionne ? "#1e293b" : "#131c31";
        ctx.fillRect(bx, by, bw, bh);

        ctx.strokeStyle = estSelectionne
            ? "#facc15"
            : (port.relie ? "#22c55e" : (estSurvole ? "#38bdf8" : "#334155"));
        ctx.lineWidth = 2;
        ctx.strokeRect(bx, by, bw, bh);

        // LED d'état du port
        const ledX = estGauche ? bx + 6 : bx + bw - 11;
        const ledY = port.y - 2;
        if (port.relie) {
            ctx.fillStyle = "#22c55e";
        } else if (estSelectionne && Math.floor(now / 120) % 2 === 0) {
            ctx.fillStyle = "#facc15";
        } else {
            ctx.fillStyle = port.canal.couleur;
        }
        ctx.fillRect(ledX, ledY, 5, 5);

        // Étiquette canal (WAN, LAN, SRV...)
        ctx.font = "7px 'Press Start 2P', monospace";
        ctx.textAlign = estGauche ? "left" : "right";
        ctx.fillStyle = port.relie ? "#4ade80" : port.canal.clair;
        const labelX = estGauche ? bx + 16 : bx + bw - 16;
        ctx.fillText(port.canal.id, labelX, port.y + 3);

        // Prise femelle RJ45 (coté intérieur)
        const jackX = estGauche ? bx + bw - 22 : bx + 4;
        const jackY = port.y - 7;
        ctx.fillStyle = "#090a0f";
        ctx.fillRect(jackX, jackY, 18, 14);
        ctx.strokeStyle = port.canal.couleur;
        ctx.lineWidth = 2;
        ctx.strokeRect(jackX, jackY, 18, 14);

        // Broches dorées RJ45 si non relié
        if (!port.relie) {
            ctx.fillStyle = "#facc15";
            for (let p = 0; p < 4; p++) {
                ctx.fillRect(jackX + 3 + p * 3, jackY + 2, 2, 4);
            }
        } else {
            // Fiche RJ45 enclenchée
            ctx.fillStyle = port.canal.couleur;
            ctx.fillRect(jackX + 2, jackY + 2, 14, 10);
        }
    }

    function dessinerFondBaie(now) {
        ctx.fillStyle = "#0b1120";
        ctx.fillRect(0, 0, CW, CH);

        // Grille technique style oscillographe
        ctx.fillStyle = "#131c31";
        for (let gx = 0; gx < CW; gx += 20) ctx.fillRect(gx, 0, 1, CH);
        for (let gy = 0; gy < CH; gy += 20) ctx.fillRect(0, gy, CW, 1);

        // Montants des deux baies 19 pouces (Gauche : Switch / Droite : Patch Panel)
        ctx.fillStyle = "#0f172a";
        ctx.fillRect(14, 12, 110, CH - 24);
        ctx.strokeStyle = "#334155";
        ctx.lineWidth = 2;
        ctx.strokeRect(14, 12, 110, CH - 24);

        ctx.fillStyle = "#0f172a";
        ctx.fillRect(296, 12, 110, CH - 24);
        ctx.strokeStyle = "#334155";
        ctx.strokeRect(296, 12, 110, CH - 24);

        // En-têtes des baies
        ctx.fillStyle = "#1e293b";
        ctx.fillRect(16, 14, 106, 20);
        ctx.fillRect(298, 14, 106, 20);

        ctx.font = "6px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        ctx.fillStyle = "#38bdf8";
        ctx.fillText("SWITCH-01", 69, 27);
        ctx.fillStyle = "#facc15";
        ctx.fillText("BAIE PATCH", 351, 27);

        // Compteur de rack au centre
        ctx.fillStyle = "#131c31";
        ctx.fillRect(166, 14, 88, 20);
        ctx.strokeStyle = "#2e3a52";
        ctx.strokeRect(166, 14, 88, 20);
        ctx.fillStyle = "#4ade80";
        ctx.fillText(`RACK #${String(jeu.racksTermines + 1).padStart(2, "0")}`, 210, 27);

        // LEDs d'activité serveur en bas des baies
        const blink = Math.floor(now / 180) % 2 === 0;
        ctx.fillStyle = blink ? "#22c55e" : "#15803d";
        ctx.fillRect(22, CH - 18, 4, 4);
        ctx.fillStyle = !blink ? "#38bdf8" : "#0284c7";
        ctx.fillRect(30, CH - 18, 4, 4);

        ctx.fillStyle = blink ? "#facc15" : "#ca8a04";
        ctx.fillRect(394, CH - 18, 4, 4);
    }

    function trouverPortSousCurseur(cx, cy) {
        const tous = [...jeu.portsGauche, ...jeu.portsDroite];
        for (const port of tous) {
            const bx = port.cote === "G" ? 20 : 298;
            const bw = 102;
            const bh = 26;
            const by = port.y - Math.floor(bh / 2);
            if (cx >= bx && cx <= bx + bw && cy >= by && cy <= by + bh) {
                return port;
            }
        }
        return null;
    }

    function tenterConnexion(portA, portB) {
        if (!portA || !portB) return;
        if (portA.cote === portB.cote) {
            // Changement de port sélectionné du même côté
            if (!portB.relie) {
                jeu.portSelectionne = { cote: portB.cote, index: portB.index };
                SFX.select();
            }
            return;
        }

        const gauche = portA.cote === "G" ? portA : portB;
        const droite = portA.cote === "D" ? portA : portB;

        if (gauche.relie || droite.relie) {
            jeu.portSelectionne = null;
            return;
        }

        if (gauche.canal.id === droite.canal.id) {
            // Connexion valide !
            gauche.relie = true;
            droite.relie = true;
            jeu.cables.push({
                gIdx: gauche.index,
                dIdx: droite.index,
                canal: gauche.canal
            });

            jeu.cablesRelies++;
            const gainPts = Math.round(80 * jeu.combo);
            jeu.score += gainPts;
            if (jeu.combo > jeu.maxCombo) jeu.maxCombo = jeu.combo;

            const midX = (gauche.x + droite.x) / 2;
            const midY = (gauche.y + droite.y) / 2;
            spawnParticules(droite.x, droite.y, gauche.canal.couleur, 14);
            spawnTexte(midX, midY - 6, `+${gainPts}`, gauche.canal.clair);

            SFX.plug(jeu.combo);
            jeu.combo = Math.min(6, jeu.combo + 1);
            jeu.portSelectionne = null;

            // Vérifier si le rack entier est relié
            if (jeu.cables.length === jeu.portsGauche.length) {
                jeu.racksTermines++;
                const bonusRack = 250 + jeu.racksTermines * 30;
                jeu.score += bonusRack;
                jeu.tempsRestant = Math.min(DUREE_MANCHE, jeu.tempsRestant + 2.5);
                jeu.flashVert = 10;
                spawnParticules(CW / 2, CH / 2, "#22c55e", 28);
                spawnTexte(CW / 2, CH / 2 - 12, `RACK OK! +${bonusRack} (+2.5s)`, "#4ade80");
                SFX.rack();
                jeu.rackTransition = 0.28;
            }
            majHud();
        } else {
            // Court-circuit !
            jeu.combo = 1;
            jeu.tempsRestant = Math.max(0.5, jeu.tempsRestant - 1.5);
            jeu.shake = 8;
            jeu.flashRouge = 10;
            spawnParticules(droite.x, droite.y, "#ef4444", 18);
            spawnTexte(CW / 2, droite.y - 8, "COURT-CIRCUIT! -1.5s", "#ef4444");
            SFX.short();
            jeu.portSelectionne = null;
            majHud();
        }
    }

    let dernierFrame = performance.now();
    function boucle(now) {
        const dt = Math.min(0.05, (now - dernierFrame) / 1000);
        dernierFrame = now;

        if (jeu.actif) {
            jeu.tempsRestant -= dt;
            if (jeu.tempsRestant <= 5 && Math.ceil(jeu.tempsRestant) < jeu.dernierTickSec && jeu.tempsRestant > 0) {
                jeu.dernierTickSec = Math.ceil(jeu.tempsRestant);
                SFX.tick();
            }
            if (jeu.tempsRestant <= 0) {
                jeu.tempsRestant = 0;
                terminerPartie();
            }

            if (jeu.rackTransition > 0) {
                jeu.rackTransition -= dt;
                if (jeu.rackTransition <= 0) {
                    jeu.rackTransition = 0;
                    genererRack();
                }
            }
            majHud();
        }

        ctx.save();
        if (jeu.shake > 0) {
            const dx = Math.round((Math.random() - 0.5) * 6);
            const dy = Math.round((Math.random() - 0.5) * 6);
            ctx.translate(dx, dy);
            jeu.shake--;
        }

        dessinerFondBaie(now);

        const portSurvole = jeu.actif ? trouverPortSousCurseur(jeu.curseur.x, jeu.curseur.y) : null;

        // Dessiner les ports gauche & droite
        for (const p of jeu.portsGauche) {
            const sel = jeu.portSelectionne && jeu.portSelectionne.cote === "G" && jeu.portSelectionne.index === p.index;
            const hov = portSurvole && portSurvole.cote === "G" && portSurvole.index === p.index;
            dessinerPortRJ45(p, sel, hov, now);
        }
        for (const p of jeu.portsDroite) {
            const sel = jeu.portSelectionne && jeu.portSelectionne.cote === "D" && jeu.portSelectionne.index === p.index;
            const hov = portSurvole && portSurvole.cote === "D" && portSurvole.index === p.index;
            dessinerPortRJ45(p, sel, hov, now);
        }

        // Dessiner les câbles déjà branchés
        for (const c of jeu.cables) {
            const pg = jeu.portsGauche[c.gIdx];
            const pd = jeu.portsDroite[c.dIdx];
            if (pg && pd) {
                dessinerCablePixel(pg.x, pg.y, pd.x, pd.y, c.canal, true, now);
            }
        }

        // Dessiner le câble en cours de branchement vers le curseur
        if (jeu.actif && jeu.portSelectionne) {
            const source = jeu.portSelectionne.cote === "G"
                ? jeu.portsGauche[jeu.portSelectionne.index]
                : jeu.portsDroite[jeu.portSelectionne.index];
            if (source) {
                const cibleX = portSurvole ? portSurvole.x : jeu.curseur.x;
                const cibleY = portSurvole ? portSurvole.y : jeu.curseur.y;
                dessinerCablePixel(source.x, source.y, cibleX, cibleY, source.canal, false, now);
            }
        }

        // Particules
        for (let i = jeu.particules.length - 1; i >= 0; i--) {
            const p = jeu.particules[i];
            p.x += p.vx;
            p.y += p.vy;
            p.vie--;
            ctx.fillStyle = p.couleur;
            ctx.fillRect(Math.round(p.x), Math.round(p.y), 3, 3);
            if (p.vie <= 0) jeu.particules.splice(i, 1);
        }

        // Textes flottants
        ctx.font = "8px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        for (let i = jeu.textesFlottants.length - 1; i >= 0; i--) {
            const tf = jeu.textesFlottants[i];
            tf.y -= 0.5;
            tf.vie--;
            ctx.fillStyle = "#090a0f";
            ctx.fillText(tf.texte, Math.round(tf.x) + 1, Math.round(tf.y) + 1);
            ctx.fillStyle = tf.couleur;
            ctx.fillText(tf.texte, Math.round(tf.x), Math.round(tf.y));
            if (tf.vie <= 0) jeu.textesFlottants.splice(i, 1);
        }

        if (jeu.flashRouge > 0) {
            jeu.flashRouge--;
            ctx.fillStyle = "rgba(239, 68, 68, 0.24)";
            ctx.fillRect(0, 0, CW, CH);
        }
        if (jeu.flashVert > 0) {
            jeu.flashVert--;
            ctx.fillStyle = "rgba(34, 197, 94, 0.18)";
            ctx.fillRect(0, 0, CW, CH);
        }

        // Fenêtre d'accueil CRT avant le début
        if (!jeu.actif && !jeu.envoiEnCours) {
            ctx.fillStyle = "rgba(9, 13, 22, 0.84)";
            ctx.fillRect(50, 56, CW - 100, 102);
            ctx.strokeStyle = "#38bdf8";
            ctx.lineWidth = 3;
            ctx.strokeRect(50, 56, CW - 100, 102);

            ctx.textAlign = "center";
            ctx.fillStyle = "#4ade80";
            ctx.font = "11px 'Press Start 2P', monospace";
            ctx.fillText("BAIE NON CÂBLÉE", CW / 2, 86);

            ctx.fillStyle = "#f8fafc";
            ctx.font = "7px 'Press Start 2P', monospace";
            ctx.fillText("RELIE LES PORTS DE MÊME COULEUR", CW / 2, 114);

            ctx.fillStyle = "#facc15";
            ctx.fillText("CLIQUE POUR DÉMARRER", CW / 2, 136);
        }

        // Curseur Pixel Art unique (fiche / viseur RJ45)
        if (jeu.curseur.actif) {
            const cx = Math.round(jeu.curseur.x);
            const cy = Math.round(jeu.curseur.y);
            ctx.fillStyle = jeu.curseur.clicFlash > 0 ? "#facc15" : "#38bdf8";
            if (jeu.curseur.clicFlash > 0) jeu.curseur.clicFlash--;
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

    // --- Interactions sur le Canvas (Glisser-déposer + Clic-à-clic) ---
    function getCanvasCoords(e) {
        const rect = canvas.getBoundingClientRect();
        return {
            cx: ((e.clientX - rect.left) / rect.width) * CW,
            cy: ((e.clientY - rect.top) / rect.height) * CH
        };
    }

    canvas.addEventListener("pointermove", e => {
        const { cx, cy } = getCanvasCoords(e);
        jeu.curseur.x = cx;
        jeu.curseur.y = cy;
        jeu.curseur.actif = true;
    });

    canvas.addEventListener("pointerleave", () => {
        jeu.curseur.actif = false;
    });

    canvas.addEventListener("pointerdown", e => {
        const { cx, cy } = getCanvasCoords(e);
        jeu.curseur.x = cx;
        jeu.curseur.y = cy;
        jeu.curseur.actif = true;
        jeu.curseur.clicFlash = 5;

        if (!jeu.actif) {
            if (!jeu.envoiEnCours) demarrerPartie();
            return;
        }
        if (jeu.rackTransition > 0) return;

        const portClique = trouverPortSousCurseur(cx, cy);

        if (!jeu.portSelectionne) {
            if (portClique && !portClique.relie) {
                jeu.portSelectionne = { cote: portClique.cote, index: portClique.index };
                jeu.enGlisser = true;
                SFX.select();
            }
            return;
        }

        // Un port était déjà sélectionné (mode clic-à-clic)
        if (!portClique) {
            jeu.portSelectionne = null;
            jeu.enGlisser = false;
            return;
        }

        if (portClique.cote === jeu.portSelectionne.cote && portClique.index === jeu.portSelectionne.index) {
            jeu.portSelectionne = null;
            jeu.enGlisser = false;
            return;
        }

        const source = jeu.portSelectionne.cote === "G"
            ? jeu.portsGauche[jeu.portSelectionne.index]
            : jeu.portsDroite[jeu.portSelectionne.index];

        tenterConnexion(source, portClique);
        jeu.enGlisser = false;
    });

    canvas.addEventListener("pointerup", e => {
        if (!jeu.actif || !jeu.enGlisser || !jeu.portSelectionne) return;
        const { cx, cy } = getCanvasCoords(e);
        const portRelache = trouverPortSousCurseur(cx, cy);

        if (portRelache && portRelache.cote !== jeu.portSelectionne.cote) {
            const source = jeu.portSelectionne.cote === "G"
                ? jeu.portsGauche[jeu.portSelectionne.index]
                : jeu.portsDroite[jeu.portSelectionne.index];
            tenterConnexion(source, portRelache);
        }
        jeu.enGlisser = false;
    });

    btnStart.addEventListener("click", demarrerPartie);

    // Pré-remplir un rack d'aperçu en arrière-plan
    genererRack();
    majHud();
    remplirNormes();
    requestAnimationFrame(boucle);
})();
</script>
</body>
</html>