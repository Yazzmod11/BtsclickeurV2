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

function charger_etat_debug(PDO $pdo, int $idJoueur, bool $verrouiller = false): array {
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
    $ecrases = filter_input(INPUT_POST, "ecrases", FILTER_VALIDATE_INT);
    $maxCombo = filter_input(INPUT_POST, "max_combo", FILTER_VALIDATE_INT);

    if ($score === false || $score === null || $score < 0 || $score > 100000) {
        envoyer_json(["ok" => false, "erreur" => "Score invalide."], 400);
    }

    $ecrases = max(0, min(500, (int) $ecrases));
    $maxCombo = max(1, min(300, (int) $maxCombo));

    try {
        $pdo->beginTransaction();
        $etat = charger_etat_debug($pdo, $idJoueur, true);

        $gain = 0.0;
        if ($score > 0) {
            $gainBase = ($score * 25.0 + $ecrases * 40.0) * $etat["mult"];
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
            "ecrases" => $ecrases,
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

$etatInitial = charger_etat_debug($pdo, $idJoueur, false);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Chasse aux Bugs - BTSClickeur</title>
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

        /* Barre du haut identique à Flappy / Trading */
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

        #canvas-bugs {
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

        /* Grille de 4 stats comme dans Trading BTS */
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

        /* Panneaux bas (Bestiaire & Journal Terminal) */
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

        .bestiaire-liste {
            display: flex;
            flex-direction: column;
            gap: 8px;
        }

        .mob-carte {
            background: #192133;
            border: 2px solid #334155;
            border-radius: 10px;
            padding: 8px 10px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .mob-carte.boss {
            border-color: #ef4444;
        }

        .mob-carte.piege {
            border-color: #38bdf8;
        }

        .mob-gauche {
            display: flex;
            align-items: center;
            gap: 10px;
            min-width: 0;
        }

        .mob-sprite-box {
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

        .mob-sprite-box img {
            width: 24px;
            height: 24px;
            image-rendering: pixelated;
            display: block;
        }

        .mob-texte h3 {
            margin: 0 0 3px;
            font-size: 0.58rem;
            color: #f8fafc;
        }

        .mob-texte p {
            margin: 0;
            font-family: sans-serif;
            font-size: 0.76rem;
            color: #94a3b8;
            line-height: 1.25;
        }

        .mob-pts {
            font-size: 0.56rem;
            padding: 5px 8px;
            border-radius: 6px;
            background: #0b1120;
            border: 1px solid #4ade80;
            color: #4ade80;
            white-space: nowrap;
        }

        .mob-carte.boss .mob-pts {
            border-color: #ef4444;
            color: #fca5a5;
        }

        .mob-carte.piege .mob-pts {
            border-color: #38bdf8;
            color: #7dd3fc;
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
        <h1>CHASSE AUX BUGS</h1>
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
            <canvas id="canvas-bugs" width="420" height="215"></canvas>
            <div class="crt-overlay" id="crt-overlay"></div>
        </div>
        <div class="tv-bas">
            <span><span class="led"></span>TRINITRON BTS-98</span>
            <span>VISER / ÉCRASER : CLIC · BONUS ×<?= number_format($etatInitial["mult"], 1, ",", " ") ?></span>
        </div>
    </div>

    <div id="stats">
        <div><div class="lib">TOKENS</div><div class="val" id="s-tokens">-</div></div>
        <div><div class="lib">SCORE</div><div class="val haut" id="s-score">0 PTS</div></div>
        <div><div class="lib">RECORD</div><div class="val cyan" id="s-record">0 PTS</div></div>
        <div><div class="lib">COMBO MAX</div><div class="val" id="s-combo">×1</div></div>
    </div>

    <div class="panneau-action">
        <button type="button" class="btn-lancer" id="btn-start">▶ LANCER LE DEBUG (30s)</button>
        <div id="message">Élimine les bugs du serveur avant le Kernel Panic (30 secondes).</div>
    </div>

    <div class="grille-bas">
        <section class="panneau-arcade">
            <div class="panneau-entete">
                <h2>BESTIAIRE SYSTÈME</h2>
                <span class="badge-info">4 ENTITÉS</span>
            </div>
            <div class="bestiaire-liste" id="bestiaire-body"></div>
        </section>

        <section class="panneau-arcade">
            <div class="panneau-entete">
                <h2>JOURNAL TERMINAL</h2>
                <span class="badge-info">DEBUG-84</span>
            </div>
            <div id="log-terminal">
                <div class="log-line info">&gt; KERNEL PRÊT. EN ATTENTE DE SCAN.</div>
            </div>
        </section>
    </div>
</div>

<script>
(() => {
    let solde = <?= json_encode($etatInitial["tokens"]) ?>;

    // --- Toggle CRT identique à Trading BTS ---
    const CLE_CRT = "bts_bugs_crt";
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

    // --- Formatage grands nombres identique à Trading BTS ---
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
        start: () => bip8Bit([[440, 0.06], [587, 0.06], [784, 0.06], [1046, 0.14]]),
        squash: (combo = 1) => {
            const base = Math.min(900, 380 + combo * 45);
            bip8Bit([[base, 0.04, "square"], [base * 1.45, 0.08, "triangle"]]);
        },
        armor: () => bip8Bit([[260, 0.04, "triangle"], [520, 0.05, "square"]]),
        miss: () => bip8Bit([[190, 0.04, "triangle"]]),
        error: () => bip8Bit([[180, 0.09, "sawtooth"], [125, 0.14, "sawtooth"]]),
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

    // --- Sprites Pixel Art 16x16 (2 frames par entité) ---
    const PALETTE = {
        ".": null,
        "G": "#22c55e", "g": "#15803d", "L": "#86efac",
        "Y": "#facc15", "O": "#d97706", "y": "#fef08a",
        "R": "#ef4444", "r": "#991b1b", "M": "#fca5a5",
        "C": "#38bdf8", "b": "#0284c7", "W": "#f8fafc",
        "K": "#090d16"
    };

    const MATRICES = {
        vert_0: [
            "................",
            "....L......L....",
            ".....G....G.....",
            "....GGGGGGGG....",
            "...GRRGGGGRRG...",
            "..GGGGGGGGGGGG..",
            ".GGGGKGGGGKGGGG.",
            ".GGGGGGGGGGGGGG.",
            "..GGGGGGGGGGGG..",
            ".GG.GGGGGGGG.GG.",
            "GG..GGGGGGGG..GG",
            "....GGGGGGGG....",
            "...GG......GG...",
            "..GG........GG..",
            "................",
            "................"
        ],
        vert_1: [
            "................",
            "...L........L...",
            "....G......G....",
            "....GGGGGGGG....",
            "...GRRGGGGRRG...",
            "..GGGGGGGGGGGG..",
            ".GGGGKGGGGKGGGG.",
            ".GGGGGGGGGGGGGG.",
            "GG..GGGGGGGG..GG",
            ".GG.GGGGGGGG.GG.",
            "....GGGGGGGG....",
            "...GG.GGGG.GG...",
            "..GG........GG..",
            "................",
            "................",
            "................"
        ],
        jaune_0: [
            "................",
            "..yy........yy..",
            ".yyyy......yyyy.",
            "..yyyy.YY.yyyy..",
            "....YYYYYYYY....",
            "...YRRYYYYRRY...",
            "..YYYYYYYYYYYY..",
            "..YYYKYYYYKYYY..",
            "...YYYYYYYYYY...",
            "....OOYYYYOO....",
            ".....YYYYYY.....",
            "......OOOO......",
            ".......YY.......",
            "................",
            "................",
            "................"
        ],
        jaune_1: [
            "................",
            "................",
            "......YYYY......",
            "....YYYYYYYY....",
            "...YRRYYYYRRY...",
            "..YYYYYYYYYYYY..",
            ".yyyyYKYYKYyyyy.",
            "yyyy.YYYYYY.yyyy",
            ".yy..OOYYYYOO..yy",
            ".....YYYYYY.....",
            "......OOOO......",
            ".......YY.......",
            "................",
            "................",
            "................",
            "................"
        ],
        rouge_0: [
            "................",
            "..RR........RR..",
            "...RR..MM..RR...",
            "...RRRRRRRRRR...",
            "..RYYRRRRRRYYR..",
            ".RRRRRRRRRRRRRR.",
            ".RRRRKRRRRKRRRR.",
            ".RRRRRRRRRRRRRR.",
            "rRRRRRRRRRRRRRRr",
            "r.RRRRRRRRRRRR.r",
            "r..RRRRRRRRRR..r",
            "...rr.RRRR.rr...",
            "..rr........rr..",
            "................",
            "................",
            "................"
        ],
        rouge_1: [
            "................",
            ".RR..........RR.",
            "..RR...MM...RR..",
            "...RRRRRRRRRR...",
            "..RYYRRRRRRYYR..",
            ".RRRRRRRRRRRRRR.",
            ".RRRRKRRRRKRRRR.",
            ".RRRRRRRRRRRRRR.",
            ".rRRRRRRRRRRRRr.",
            "r..RRRRRRRRRR..r",
            "....RRRRRRRR....",
            "..rr..RRRR..rr..",
            ".rr..........rr.",
            "................",
            "................",
            "................"
        ],
        fichier_0: [
            "................",
            "...CCCCCCCCCC...",
            "...CWWWWWWWWCC..",
            "...CWbbbbbbWCWC.",
            "...CWbbbbbbWCWC.",
            "...CWWWWWWWWWWC.",
            "...CCCCCCCCCCCC.",
            "...CCGGGGGGCCCC.",
            "...CCG....GCCCC.",
            "...CCG.WW.GCCCC.",
            "...CCG....GCCCC.",
            "...CCGGGGGGCCCC.",
            "...CCCCCCCCCCCC.",
            "................",
            "................",
            "................"
        ],
        fichier_1: [
            "................",
            "................",
            "...CCCCCCCCCC...",
            "...CWWWWWWWWCC..",
            "...CWbbbbbbWCWC.",
            "...CWbbbbbbWCWC.",
            "...CWWWWWWWWWWC.",
            "...CCCCCCCCCCCC.",
            "...CCLLLLLLCCCC.",
            "...CCL....LCCCC.",
            "...CCL.WW.LCCCC.",
            "...CCL....LCCCC.",
            "...CCLLLLLLCCCC.",
            "...CCCCCCCCCCCC.",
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

    function remplirBestiaire() {
        const bestiaire = [
            {
                icon: "vert_0",
                nom: "BUG SYNTAXIQUE",
                desc: "1 clic · Cible standard sur la carte mère.",
                pts: "+50 PTS",
                classe: ""
            },
            {
                icon: "jaune_0",
                nom: "GLITCH RAM",
                desc: "1 clic · Se déplace rapidement en zigzag.",
                pts: "+120 PTS",
                classe: ""
            },
            {
                icon: "rouge_0",
                nom: "VIRUS CRITIQUE",
                desc: "2 clics (blindé) · Ajoute +2.0s au chrono.",
                pts: "+300 PTS",
                classe: "boss"
            },
            {
                icon: "fichier_0",
                nom: "FICHIER SAIN [OK]",
                desc: "Ne pas toucher · Casse le combo et retire 2s.",
                pts: "-2.0s",
                classe: "piege"
            }
        ];

        document.getElementById("bestiaire-body").innerHTML = bestiaire.map(b => `
            <div class="mob-carte ${b.classe}">
                <div class="mob-gauche">
                    <div class="mob-sprite-box"><img src="${SPRITE_URLS[b.icon]}" alt=""></div>
                    <div class="mob-texte">
                        <h3>${b.nom}</h3>
                        <p>${b.desc}</p>
                    </div>
                </div>
                <span class="mob-pts">${b.pts}</span>
            </div>
        `).join("");
    }

    // --- Références DOM & État du jeu ---
    const canvas = document.getElementById("canvas-bugs");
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
        ecrases: 0,
        combo: 1,
        maxCombo: 1,
        entites: [],
        taches: [],
        particules: [],
        textesFlottants: [],
        spawnTimer: 0,
        shake: 0,
        flashRouge: 0,
        curseur: { x: CW / 2, y: CH / 2, actif: false, clicFlash: 0 }
    };

    function majHud() {
        document.getElementById("s-tokens").textContent = fr(solde);
        document.getElementById("s-score").textContent = `${jeu.score.toLocaleString("fr-FR")} PTS`;
        document.getElementById("s-record").textContent = `${jeu.record.toLocaleString("fr-FR")} PTS`;
        document.getElementById("s-combo").textContent = `×${jeu.maxCombo}`;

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
            const vit = 1.0 + Math.random() * 3.4;
            jeu.particules.push({
                x, y,
                vx: Math.cos(angle) * vit,
                vy: Math.sin(angle) * vit,
                vie: 22 + Math.floor(Math.random() * 16),
                couleur: i % 3 === 0 ? "#ffffff" : couleur
            });
        }
    }

    function spawnTexte(x, y, texte, couleur = "#facc15") {
        jeu.textesFlottants.push({ x, y, texte, couleur, vie: 40 });
    }

    function genererEntite() {
        const r = Math.random();
        let type = "vert";
        if (r < 0.16) type = "rouge";
        else if (r < 0.42) type = "jaune";
        else if (r < 0.56) type = "fichier";

        const configs = {
            vert:    { pv: 1, pts: 50,  vitesse: 0.62, taille: 28, couleur: "#22c55e", dureeVie: 4.6 },
            jaune:   { pv: 1, pts: 120, vitesse: 1.05, taille: 28, couleur: "#facc15", dureeVie: 3.6 },
            rouge:   { pv: 2, pts: 300, vitesse: 0.50, taille: 32, couleur: "#ef4444", dureeVie: 5.2 },
            fichier: { pv: 1, pts: 0,   vitesse: 0.44, taille: 28, couleur: "#38bdf8", dureeVie: 4.2 }
        };

        const cfg = configs[type];
        const bord = Math.floor(Math.random() * 4);
        let x, y;
        if (bord === 0) { x = 26 + Math.random() * (CW - 52); y = 20; }
        else if (bord === 1) { x = 26 + Math.random() * (CW - 52); y = CH - 20; }
        else if (bord === 2) { x = 22; y = 22 + Math.random() * (CH - 44); }
        else { x = CW - 22; y = 22 + Math.random() * (CH - 44); }

        const cibleX = 70 + Math.random() * (CW - 140);
        const cibleY = 40 + Math.random() * (CH - 80);
        const angle = Math.atan2(cibleY - y, cibleX - x);

        jeu.entites.push({
            type,
            x, y,
            vx: Math.cos(angle) * cfg.vitesse,
            vy: Math.sin(angle) * cfg.vitesse,
            pv: cfg.pv,
            pts: cfg.pts,
            taille: cfg.taille,
            couleur: cfg.couleur,
            age: 0,
            dureeVie: cfg.dureeVie,
            phase: Math.random() * Math.PI * 2,
            hitFlash: 0
        });
    }

    function demarrerPartie() {
        if (jeu.actif || jeu.envoiEnCours) return;
        jeu.actif = true;
        jeu.tempsRestant = DUREE_MANCHE;
        jeu.dernierTickSec = 6;
        jeu.score = 0;
        jeu.ecrases = 0;
        jeu.combo = 1;
        jeu.maxCombo = 1;
        jeu.entites = [];
        jeu.taches = [];
        jeu.particules = [];
        jeu.textesFlottants = [];
        jeu.spawnTimer = 0.2;
        jeu.shake = 0;
        jeu.flashRouge = 0;

        btnStart.disabled = true;
        btnStart.textContent = "⚡ DEBUG EN COURS...";
        setMessage("Écrase les bugs et évite les fichiers sains [OK] !", "");
        SFX.start();
        majHud();

        for (let i = 0; i < 3; i++) genererEntite();
    }

    async function terminerPartie() {
        jeu.actif = false;
        jeu.envoiEnCours = true;
        jeu.entites = [];
        btnStart.textContent = "⏳ SAUVEGARDE...";

        if (jeu.score > jeu.record) {
            jeu.record = jeu.score;
        }
        majHud();

        try {
            const body = new URLSearchParams({
                action: "terminer",
                score: String(jeu.score),
                ecrases: String(jeu.ecrases),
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
                setMessage(`Debug terminé : ${jeu.score.toLocaleString("fr-FR")} pts -> +${fr(gain)} tokens !`, "win");
                logLigne(`${jeu.ecrases} BUGS (COMBO ×${jeu.maxCombo}) -> +${fr(gain)}`, "gain");
                spawnParticules(CW / 2, CH / 2, "#facc15", 45);
                SFX.win();
            } else {
                setMessage("Aucun bug écrasé. Relance un scan !", "lose");
                logLigne("SCAN VIDE : 0 TOKEN GAGNÉ.", "perte");
            }
        } catch (err) {
            setMessage("Erreur réseau lors du transfert.", "lose");
            logLigne("FETCH ERR: " + (err && err.message ? err.message : "INCONNUE"), "perte");
        } finally {
            jeu.envoiEnCours = false;
            btnStart.disabled = false;
            btnStart.textContent = "▶ RELANCER LE DEBUG (30s)";
        }
    }

    // --- Rendu Canvas dans la palette #0b1120 / #131c31 / #38bdf8 de Flappy & Trading ---
    function dessinerFondPCB(now) {
        ctx.fillStyle = "#0b1120";
        ctx.fillRect(0, 0, CW, CH);

        // Grille fine style oscillographe Trading
        ctx.fillStyle = "#131c31";
        for (let gx = 0; gx < CW; gx += 20) ctx.fillRect(gx, 0, 1, CH);
        for (let gy = 0; gy < CH; gy += 20) ctx.fillRect(0, gy, CW, 1);

        // Pistes PCB bleu-gris (#1e293b)
        ctx.strokeStyle = "#1e293b";
        ctx.lineWidth = 2;
        const pistes = [
            [[20, 42], [110, 42], [132, 64], [182, 64]],
            [[400, 48], [310, 48], [288, 70], [238, 70]],
            [[24, 176], [118, 176], [140, 152], [184, 152]],
            [[396, 170], [302, 170], [280, 146], [236, 146]]
        ];
        for (const pts of pistes) {
            ctx.beginPath();
            ctx.moveTo(pts[0][0], pts[0][1]);
            for (let i = 1; i < pts.length; i++) ctx.lineTo(pts[i][0], pts[i][1]);
            ctx.stroke();

            ctx.fillStyle = "#334155";
            ctx.fillRect(pts[0][0] - 2, pts[0][1] - 2, 4, 4);
            const last = pts[pts.length - 1];
            ctx.fillRect(last[0] - 2, last[1] - 2, 4, 4);
        }

        // Impulsions cyan (#38bdf8)
        const pulse = Math.floor((now / 22) % 160);
        ctx.fillStyle = "#38bdf8";
        ctx.fillRect(20 + pulse, 41, 5, 2);
        ctx.fillRect(396 - pulse, 169, 5, 2);

        // Processeur central style rack Flappy BTS
        ctx.fillStyle = "#131c31";
        ctx.fillRect(184, 84, 52, 46);
        ctx.strokeStyle = "#334155";
        ctx.lineWidth = 2;
        ctx.strokeRect(184, 84, 52, 46);

        for (let p = 190; p <= 228; p += 6) {
            ctx.fillStyle = "#475569";
            ctx.fillRect(p, 80, 3, 4);
            ctx.fillRect(p, 130, 3, 4);
        }
        ctx.fillStyle = "#38bdf8";
        ctx.font = "7px 'Press Start 2P', monospace";
        ctx.textAlign = "center";
        ctx.fillText("CPU", 210, 104);
        ctx.fillStyle = "#64748b";
        ctx.fillText("BTS-98", 210, 117);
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
            majHud();

            jeu.spawnTimer -= dt;
            if (jeu.spawnTimer <= 0) {
                genererEntite();
                const progression = 1 - (jeu.tempsRestant / DUREE_MANCHE);
                jeu.spawnTimer = Math.max(0.32, 0.78 - progression * 0.42);
            }
        }

        ctx.save();
        if (jeu.shake > 0) {
            const dx = Math.round((Math.random() - 0.5) * 6);
            const dy = Math.round((Math.random() - 0.5) * 6);
            ctx.translate(dx, dy);
            jeu.shake--;
        }

        dessinerFondPCB(now);

        // Traces de pixels écrasés
        for (let i = jeu.taches.length - 1; i >= 0; i--) {
            const t = jeu.taches[i];
            t.vie -= dt;
            if (t.vie <= 0) {
                jeu.taches.splice(i, 1);
                continue;
            }
            ctx.globalAlpha = Math.min(0.4, t.vie * 0.14);
            ctx.fillStyle = t.couleur;
            ctx.fillRect(Math.round(t.x - 7), Math.round(t.y - 4), 14, 8);
            ctx.fillRect(Math.round(t.x - 4), Math.round(t.y - 7), 8, 14);
            ctx.globalAlpha = 1.0;
        }

        // Entités animées
        const frameAnim = Math.floor(now / 150) % 2;
        for (let i = jeu.entites.length - 1; i >= 0; i--) {
            const e = jeu.entites[i];
            e.age += dt;
            if (e.age >= e.dureeVie) {
                jeu.entites.splice(i, 1);
                continue;
            }

            if (e.type === "jaune") {
                const perpX = -e.vy;
                const perpY = e.vx;
                const osc = Math.sin(e.age * 11 + e.phase) * 0.7;
                e.x += e.vx + perpX * osc;
                e.y += e.vy + perpY * osc;
            } else {
                e.x += e.vx;
                e.y += e.vy;
            }

            if (e.x < 20) { e.x = 20; e.vx = Math.abs(e.vx); }
            if (e.x > CW - 20) { e.x = CW - 20; e.vx = -Math.abs(e.vx); }
            if (e.y < 20) { e.y = 20; e.vy = Math.abs(e.vy); }
            if (e.y > CH - 20) { e.y = CH - 20; e.vy = -Math.abs(e.vy); }

            if (e.dureeVie - e.age < 0.8 && Math.floor(now / 70) % 2 === 0) {
                continue;
            }

            const spriteKey = `${e.type}_${frameAnim}`;
            const half = Math.floor(e.taille / 2);
            const sx = Math.round(e.x - half);
            const sy = Math.round(e.y - half);

            ctx.drawImage(SPRITES[spriteKey], sx, sy, e.taille, e.taille);

            if (e.type === "rouge" && e.pv === 1) {
                ctx.fillStyle = "#fef08a";
                ctx.fillRect(Math.round(e.x - 2), Math.round(e.y - 7), 3, 6);
                ctx.fillRect(Math.round(e.x + 1), Math.round(e.y - 1), 3, 6);
            }

            if (e.hitFlash > 0) {
                e.hitFlash--;
                ctx.strokeStyle = "#f8fafc";
                ctx.lineWidth = 2;
                ctx.strokeRect(sx - 2, sy - 2, e.taille + 4, e.taille + 4);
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
            tf.y -= 0.55;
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

        // Fenêtre d'accueil identique à Flappy BTS
        if (!jeu.actif && !jeu.envoiEnCours) {
            ctx.fillStyle = "rgba(9, 13, 22, 0.78)";
            ctx.fillRect(55, 56, CW - 110, 102);
            ctx.strokeStyle = "#38bdf8";
            ctx.lineWidth = 3;
            ctx.strokeRect(55, 56, CW - 110, 102);

            ctx.textAlign = "center";
            ctx.fillStyle = "#4ade80";
            ctx.font = "11px 'Press Start 2P', monospace";
            ctx.fillText("TERMINAL INFECTÉ", CW / 2, 86);

            ctx.fillStyle = "#f8fafc";
            ctx.font = "7px 'Press Start 2P', monospace";
            ctx.fillText("CLIC : ÉCRASER LES BUGS", CW / 2, 114);

            ctx.fillStyle = "#facc15";
            ctx.fillText("CLIQUE POUR DÉMARRER", CW / 2, 136);
        }

        // Viseur pixel-art
        if (jeu.curseur.actif) {
            const cx = Math.round(jeu.curseur.x);
            const cy = Math.round(jeu.curseur.y);
            ctx.fillStyle = jeu.curseur.clicFlash > 0 ? "#facc15" : "#38bdf8";
            if (jeu.curseur.clicFlash > 0) jeu.curseur.clicFlash--;
            ctx.fillRect(cx - 7, cy - 1, 4, 2);
            ctx.fillRect(cx + 4, cy - 1, 4, 2);
            ctx.fillRect(cx - 1, cy - 7, 2, 4);
            ctx.fillRect(cx - 1, cy + 4, 2, 4);
        }

        ctx.restore();
        requestAnimationFrame(boucle);
    }

    // --- Interactions sur le Canvas ---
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

        let touche = null;
        let distMin = 999;
        for (let i = jeu.entites.length - 1; i >= 0; i--) {
            const ent = jeu.entites[i];
            const dist = Math.hypot(cx - ent.x, cy - ent.y);
            const rayonHit = ent.taille * 0.68;
            if (dist <= rayonHit && dist < distMin) {
                distMin = dist;
                touche = { ent, idx: i };
            }
        }

        if (!touche) {
            if (jeu.combo > 1) {
                jeu.combo = 1;
                spawnTexte(cx, cy - 6, "RATÉ!", "#94a3b8");
                majHud();
            }
            SFX.miss();
            return;
        }

        const { ent, idx } = touche;

        if (ent.type === "fichier") {
            jeu.entites.splice(idx, 1);
            jeu.combo = 1;
            jeu.tempsRestant = Math.max(0.5, jeu.tempsRestant - 2.0);
            jeu.flashRouge = 10;
            jeu.shake = 8;
            spawnParticules(ent.x, ent.y, "#38bdf8", 18);
            spawnTexte(ent.x, ent.y - 8, "FICHIER OK! -2s", "#ef4444");
            SFX.error();
            majHud();
            return;
        }

        ent.pv--;
        ent.hitFlash = 4;

        if (ent.pv > 0) {
            jeu.shake = 4;
            spawnParticules(ent.x, ent.y, "#facc15", 10);
            spawnTexte(ent.x, ent.y - 8, "ARMURE!", "#facc15");
            SFX.armor();
            return;
        }

        jeu.entites.splice(idx, 1);
        jeu.ecrases++;

        const gainPts = Math.round(ent.pts * jeu.combo);
        jeu.score += gainPts;
        if (jeu.combo > jeu.maxCombo) jeu.maxCombo = jeu.combo;

        jeu.taches.push({ x: ent.x, y: ent.y, couleur: ent.couleur, vie: 3.2 });
        spawnParticules(ent.x, ent.y, ent.couleur, ent.type === "rouge" ? 26 : 16);

        if (ent.type === "rouge") {
            jeu.tempsRestant = Math.min(DUREE_MANCHE, jeu.tempsRestant + 2.0);
            jeu.shake = 7;
            spawnTexte(ent.x, ent.y - 8, `+${gainPts} (+2s)`, "#facc15");
        } else {
            spawnTexte(ent.x, ent.y - 8, `+${gainPts}`, ent.couleur);
        }

        SFX.squash(jeu.combo);
        jeu.combo = Math.min(5, jeu.combo + 1);
        majHud();
    });

    btnStart.addEventListener("click", demarrerPartie);

    majHud();
    remplirBestiaire();
    requestAnimationFrame(boucle);
})();
</script>
</body>
</html>