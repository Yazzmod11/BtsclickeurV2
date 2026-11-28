<?php
session_start();
if (!isset($_SESSION["id_joueur"])) {
    header("Location: connexion.php");
    exit;
}
require "db.php";
require "bonus.php";
require "vip_helper.php";
$bonus = bonus_joueur($pdo, $_SESSION["id_joueur"]);

$req = $pdo->prepare("SELECT id_partie, tokens FROM partie WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1");
$req->execute([$_SESSION["id_joueur"]]);
$partie = $req->fetch();

if (!$partie) {
    $req = $pdo->prepare("INSERT INTO partie (id_joueur, tokens) VALUES (?, ?)");
    $req->execute([$_SESSION["id_joueur"], (float) $bonus["depart"]]);
    $partie = ["id_partie" => $pdo->lastInsertId(), "tokens" => (float) $bonus["depart"]];
}

$vip = vip_bonus($pdo, (int) $partie["id_partie"]);

$req = $pdo->prepare("SELECT points_prestige FROM joueur WHERE id_joueur = ?");
$req->execute([$_SESSION["id_joueur"]]);
$pointsPrestige = (int) $req->fetchColumn();

$req = $pdo->prepare("SELECT u.*, COALESCE(p.quantite, 0) AS quantite
                      FROM usine u
                      LEFT JOIN posseder p ON p.id_usine = u.id_usine AND p.id_partie = ?
                      ORDER BY u.cout_base");
$req->execute([$partie["id_partie"]]);
$usines = $req->fetchAll();

$req = $pdo->prepare("SELECT a.*, (ac.id_partie IS NOT NULL) AS achetee, us.nom AS usine_nom
                      FROM amelioration a
                      LEFT JOIN acheter ac ON ac.id_amelioration = a.id_amelioration AND ac.id_partie = ?
                      LEFT JOIN usine us ON us.id_usine = a.id_usine
                      ORDER BY a.cout, a.id_amelioration");
$req->execute([$partie["id_partie"]]);
$ameliorations = $req->fetchAll();

// Mini-jeux
try {
    $req = $pdo->prepare("SELECT m.id_minijeu, m.nom, m.quantite_min, u.nom AS usine_nom,
                                 COALESCE(p.quantite, 0) AS possede
                          FROM minijeu m
                          JOIN usine u ON u.id_usine = m.id_usine
                          LEFT JOIN posseder p ON p.id_usine = m.id_usine AND p.id_partie = ?
                          ORDER BY m.id_minijeu");
    $req->execute([$partie["id_partie"]]);
    $minijeux = $req->fetchAll();
} catch (PDOException $e) {
    $minijeux = [];
}

// Ajout automatique de Flappy BTS dans la barre s'il n'est pas encore dans la table minijeu
$aFlappy = false;
foreach ($minijeux as $m) {
    if (str_contains(mb_strtolower($m["nom"], "UTF-8"), "flappy") || (int) $m["id_minijeu"] === 6) {
        $aFlappy = true;
        break;
    }
}
if (!$aFlappy) {
    $minijeux[] = [
        "id_minijeu"   => 6,
        "nom"          => "Flappy BTS",
        "quantite_min" => 0,
        "usine_nom"    => "",
        "possede"      => 1
    ];
}

function page_minijeu(array $m): ?string {
    $nom = mb_strtolower($m["nom"], "UTF-8");
    if (str_contains($nom, "bug")) return "bugs.php";
    if (str_contains($nom, "crypto") || str_contains($nom, "trading")) return "crypto.php";
    if (str_contains($nom, "potager")) return "potager.php";
    if (str_contains($nom, "cablage") || str_contains($nom, "câblage")) return "cablage.php";
    if (str_contains($nom, "casino") || str_contains($nom, "sous") || str_contains($nom, "vegas")) return "casino.php";
    if (str_contains($nom, "flappy") || str_contains($nom, "oiseau")) return "flappy.php";

    $pagesParId = [
        1 => "bugs.php",
        2 => "crypto.php",
        3 => "potager.php",
        4 => "cablage.php",
        5 => "casino.php",
        6 => "flappy.php"
    ];
    return $pagesParId[(int) $m["id_minijeu"]] ?? null;
}

function svg_pixel_art(string $cle): string {
    static $palette = [
        "R" => "#ef4444", "r" => "#991b1b",
        "Y" => "#facc15", "O" => "#ca8a04", "y" => "#fef08a",
        "C" => "#38bdf8", "B" => "#bae6fd",
        "G" => "#22c55e", "L" => "#86efac",
        "W" => "#f8fafc", "S" => "#94a3b8", "K" => "#090d16"
    ];

    static $sprites = [
        "bug" => [
            "................",
            "....G......G....",
            ".....G....G.....",
            "......RRRR......",
            "....RRRRRRRR....",
            "..G.RWWWRWWWR.G.",
            "...RRRRRRRRRR...",
            "..G.RRKKKKRR.G..",
            "....RRKGGKRR....",
            "..G.RRKGGKRR.G..",
            "....RRKKKKRR....",
            "..G..RRRRRR..G..",
            "......RRRR......",
            "................",
            "................",
            "................"
        ],
        "crypto" => [
            "................",
            "............CCC.",
            "...........CCCC.",
            "..........CC.CC.",
            ".........CC..CC.",
            "........CC......",
            "......GCC.......",
            ".....GG.....G...",
            "....GG.R...GGG..",
            "...GG..RR..GGG..",
            "..GG...RR..GGG..",
            "..G....R....G...",
            "................",
            ".SSSSSSSSSSSSSS.",
            "................",
            "................"
        ],
        "potager" => [
            "................",
            "................",
            "...GGGG..GGGG...",
            "..GLLLLGGLLLLG..",
            "..GLLLLGGLLLLG..",
            "...GGGGGGGGGG...",
            ".......GG.......",
            ".......GG.......",
            "...OOOOOOOOOO...",
            "..OyyyyyyyyyyO..",
            "...OOOOOOOOOO...",
            "....OOOOOOOO....",
            "....OOOOOOOO....",
            ".....OOOOOO.....",
            "................",
            "................"
        ],
        "cablage" => [
            "................",
            ".....SS..SS.....",
            ".....SS..SS.....",
            "....CCCCCCCC....",
            "....CBBBBBBC....",
            "....CYYYYYYC....",
            "....CCCCCCCC....",
            ".....CCCCCC.....",
            "......YYYY......",
            ".......YY.......",
            "......YY........",
            ".....YY.........",
            ".....YYY........",
            ".......YY.......",
            "................",
            "................"
        ],
        "casino" => [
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
        "flappy" => [
            "................",
            "................",
            ".....YYYYYY.....",
            "...YYYYYYYYYY...",
            "..YYYYYYYYWWWY..",
            ".YYYYYYYYYWWKY..",
            ".YYYYYYYYYWWWY..",
            ".YLLLLYYYYRRRRR.",
            ".YLLLLYYYRRRRRR.",
            "..YYYYYYYYRRRR..",
            "...YYYYYYYYYY...",
            ".....YYYYYY.....",
            "......O..O......",
            "................",
            "................",
            "................"
        ],
        "lock" => [
            "................",
            ".....SSSSSS.....",
            "....SS....SS....",
            "....SS....SS....",
            "....SS....SS....",
            "...YYYYYYYYYY...",
            "...YyyyyyyyyY...",
            "...YYYYKKYYYY...",
            "...YYYYKKYYYY...",
            "...YYYYKKYYYY...",
            "...YOOOOOOOOY...",
            "...YYYYYYYYYY...",
            "................",
            "................",
            "................",
            "................"
        ],
        "default" => [
            "................",
            "................",
            "................",
            "...CCCCCCCCCC...",
            "..CCCCCCCCCCCC..",
            "..CCWWCCCCRCCC..",
            "..CWWWWCCRCBCC..",
            "..CCWWCCCCGCCC..",
            "..CCCCCCCCCCCC..",
            "..CCC......CCC..",
            "..CC........CC..",
            "................",
            "................",
            "................",
            "................",
            "................"
        ]
    ];

    $grille = $sprites[$cle] ?? $sprites["default"];
    $rects = "";
    for ($y = 0; $y < 16; $y++) {
        $ligne = $grille[$y];
        for ($x = 0; $x < 16; $x++) {
            $ch = $ligne[$x];
            if (isset($palette[$ch])) {
                $rects .= '<rect x="' . $x . '" y="' . $y . '" width="1" height="1" fill="' . $palette[$ch] . '"/>';
            }
        }
    }

    return '<svg class="mj-pixel-svg" viewBox="0 0 16 16" shape-rendering="crispEdges" aria-hidden="true">' . $rects . '</svg>';
}

function icone_minijeu(array $m): string {
    $id = (int) $m["id_minijeu"];
    $nom = mb_strtolower($m["nom"], "UTF-8");

    if (str_contains($nom, "bug")) return svg_pixel_art("bug");
    if (str_contains($nom, "crypto") || str_contains($nom, "trading")) return svg_pixel_art("crypto");
    if (str_contains($nom, "potager")) return svg_pixel_art("potager");
    if (str_contains($nom, "cablage") || str_contains($nom, "câblage")) return svg_pixel_art("cablage");
    if (str_contains($nom, "casino") || str_contains($nom, "sous") || str_contains($nom, "vegas")) return svg_pixel_art("casino");
    if (str_contains($nom, "flappy") || str_contains($nom, "oiseau")) return svg_pixel_art("flappy");

    $clesParId = [
        1 => "bug",
        2 => "crypto",
        3 => "potager",
        4 => "cablage",
        5 => "casino",
        6 => "flappy"
    ];
    return svg_pixel_art($clesParId[$id] ?? "default");
}

$req = $pdo->query("SELECT photo, id_usine FROM ami");
$teteClic = null;
$tetes = [];
foreach ($req->fetchAll() as $a) {
    if (!is_file(__DIR__ . "/" . $a["photo"])) {
        continue;
    }
    if ($a["id_usine"] === null) {
        $teteClic = $a["photo"];
    } else {
        $tetes[$a["id_usine"]] = $a["photo"];
    }
}

function emoji_usine(string $nom): string {
    $n = mb_strtolower($nom, "UTF-8");
    $correspondances = [
        "cyber"       => "🛡️",
        "gpu"         => "🟢",
        "nvidia"      => "🟢",
        "starlink"    => "🚀",
        "singularit"  => "🌌",
        "agi"         => "🌌",
        "html"        => "🌐",
        "css"         => "🎨",
        "javascript"  => "⚡",
        "js"          => "⚡",
        "php"         => "🐘",
        "sql"         => "🗄️",
        "bdd"         => "🗄️",
        "base"        => "🗄️",
        "python"      => "🐍",
        "java"        => "☕",
        "c#"          => "🎯",
        "c++"         => "⚙️",
        "linux"       => "🐧",
        "git"         => "🌿",
        "docker"      => "🐳",
        "réseau"      => "📡",
        "reseau"      => "📡",
        "routeur"     => "📶",
        "switch"      => "🔌",
        "serveur"     => "🖥️",
        "datacenter"  => "🏢",
        "cloud"       => "☁️",
        "claude"      => "🧠",
        "chatgpt"     => "🤖",
        "ia"          => "🤖",
        "tesla"       => "🚗",
        "amazon"      => "📦",
        "aws"         => "☁️",
        "crypto"      => "🪙",
        "stagiaire"   => "🎓",
        "alternant"   => "💼",
        "prof"        => "👨‍🏫",
        "café"        => "☕",
        "cafe"        => "☕",
        "pc"          => "💻",
        "clavier"     => "⌨️",
        "bug"         => "🐛",
        "fibre"       => "⚡",
        "quantique"   => "⚛️",
    ];
    foreach ($correspondances as $motCle => $emoji) {
        if (str_contains($n, $motCle)) {
            return $emoji;
        }
    }
    return "🏭";
}

function icone_amelioration(array $a): string {
    $photo = "images/amelio_" . (int) $a["id_amelioration"] . ".jpg";
    if (is_file(__DIR__ . "/" . $photo)) {
        return '<img src="' . $photo . '" alt="">';
    }
    return htmlspecialchars($a["icone"]);
}

function html_amelioration(array $a): string {
    $mineur = $a["gain_ouvrier"] !== null;
    ob_start(); ?>
    <div class="amelio"
         data-id="<?= (int) $a["id_amelioration"] ?>"
         data-type="<?= htmlspecialchars($a["bonus_type"]) ?>"
         data-valeur="<?= (float) $a["bonus_valeur"] ?>"
         data-usine="<?= $a["id_usine"] === null ? "" : (int) $a["id_usine"] ?>"
         data-qmin="<?= (int) $a["quantite_usine_min"] ?>"
         data-req="<?= $a["id_amelioration_requise"] === null ? "" : (int) $a["id_amelioration_requise"] ?>"
         data-cout="<?= (float) $a["cout"] ?>"
         data-achetee="<?= $a["achetee"] ? 1 : 0 ?>">
        <?= icone_amelioration($a) ?>
        <div class="bulle-contenu">
            <b><?= htmlspecialchars($a["nom"]) ?></b><br>
            <?= htmlspecialchars($a["description"]) ?><br>
            <span class="effet"><?= htmlspecialchars(texte_bonus($a["bonus_type"], (float) $a["bonus_valeur"], $a["usine_nom"])) ?></span><br>
            <?php if ($mineur): ?>
                <span class="effet">+<?= number_format((float) $a["gain_ouvrier"], 0, ",", " ") ?> tokens toutes les <?= (int) $a["delai_ouvrier"] ?> s</span><br>
            <?php endif; ?>
            <?php if ($a["id_usine"] !== null && (int) $a["quantite_usine_min"] > 1): ?>
                <span class="petit">Demande <?= (int) $a["quantite_usine_min"] ?> × <?= htmlspecialchars($a["usine_nom"]) ?></span><br>
            <?php endif; ?>
            <span class="prix">Coût : <?= number_format((float) $a["cout"], 0, ",", " ") ?> tokens</span>
        </div>
    </div>
    <?php
    return ob_get_clean();
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>BTSClickeur</title>
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Press+Start+2P&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="style.css?v=5">
    <script src="sons.js"></script>
    <style>
        body {
            font-family: sans-serif;
            background: #0e131d;
            color: #f8fafc;
            margin: 0;
            padding: 12px 18px 34px;
            text-align: center;
        }
        a { color: #6cf; }
        button { cursor: pointer; }
        button:disabled { opacity: 0.45; cursor: default; }
        .petit { font-size: 0.8rem; color: #94a3b8; }
        .vue-cachee { display: none !important; }

        /* --- Barre supérieure compacte --- */
        .entete-top {
            max-width: 1420px;
            margin: 0 auto 14px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 10px 16px;
            background: #141b29;
            border: 1px solid #263147;
            border-radius: 14px;
        }
        .entete-titre {
            display: flex;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .entete-titre h1 {
            margin: 0;
            font-size: 1.45rem;
            color: #4cc9f0;
        }
        .entete-actions {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px;
            font-size: 0.9rem;
        }
        .entete-actions button,
        .entete-actions a {
            padding: 6px 12px;
            border-radius: 8px;
            background: #1d2638;
            border: 1px solid #334155;
            color: #f8fafc;
            text-decoration: none;
            font-size: 0.86rem;
        }
        .entete-actions button:hover,
        .entete-actions a:hover {
            border-color: #4cc9f0;
        }
        .entete-actions a.btn-vip-presentoir {
            background: linear-gradient(90deg, rgba(245, 158, 11, 0.22), rgba(244, 63, 94, 0.22));
            border-color: #facc15;
            color: #fde047;
            font-weight: 800;
        }
        .entete-actions a.btn-vip-presentoir:hover {
            box-shadow: 0 0 14px rgba(250, 204, 21, 0.4);
        }

        /* =====================================================================
           DOCK VERTICAL DES MINI-JEUX CRT & PIXEL ART À L'EXTRÊME GAUCHE
           ===================================================================== */
        .dock-minijeux {
            position: sticky;
            top: 14px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 10px;
            padding: 11px 6px;
            background: linear-gradient(160deg, #1b202c, #0f131c);
            border: 2px solid #ef4444;
            border-radius: 16px;
            box-shadow: 0 0 22px rgba(239, 68, 68, 0.24), inset 0 1px 4px rgba(255, 255, 255, 0.08);
        }
        .dock-titre {
            font-family: 'Press Start 2P', monospace;
            font-size: 0.5rem;
            letter-spacing: 0.5px;
            text-transform: uppercase;
            color: #4ade80;
            text-shadow: 1px 0 #ef4444, -1px 0 #38bdf8;
        }
        .dock-minijeux .mj {
            position: relative;
            overflow: hidden;
            width: 68px;
            height: 68px;
            border-radius: 12px;
            background: radial-gradient(circle at 50% 42%, #16243d 0%, #080d18 90%);
            border: 2px solid #ef4444;
            box-shadow:
                inset 0 0 12px rgba(0, 0, 0, 0.95),
                inset 0 0 7px rgba(56, 189, 248, 0.22),
                0 2px 6px rgba(0, 0, 0, 0.65);
            color: #f8fafc;
            text-decoration: none;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 6px;
            padding: 5px 4px;
            box-sizing: border-box;
            transition: transform 0.14s ease, border-color 0.15s ease, box-shadow 0.15s ease;
        }
        /* Scanlines CRT à l'intérieur de chaque case */
        .dock-minijeux .mj::before {
            content: "";
            position: absolute;
            inset: 0;
            pointer-events: none;
            z-index: 3;
            background: repeating-linear-gradient(
                to bottom,
                rgba(255, 255, 255, 0) 0px,
                rgba(255, 255, 255, 0) 2px,
                rgba(0, 0, 0, 0.42) 3px,
                rgba(0, 0, 0, 0.42) 4px
            );
        }
        /* Vignettage et reflet bombé CRT à l'intérieur de chaque case */
        .dock-minijeux .mj::after {
            content: "";
            position: absolute;
            inset: 0;
            pointer-events: none;
            z-index: 4;
            border-radius: 10px;
            background:
                radial-gradient(circle at 50% 45%, transparent 50%, rgba(0, 0, 0, 0.68) 100%),
                linear-gradient(135deg, rgba(255, 255, 255, 0.11) 0%, transparent 42%);
        }
        .dock-minijeux .mj:hover:not(.verrou) {
            border-color: #facc15;
            box-shadow:
                inset 0 0 12px rgba(0, 0, 0, 0.9),
                inset 0 0 10px rgba(250, 204, 21, 0.35),
                0 0 16px rgba(239, 68, 68, 0.65);
            transform: scale(1.07);
            animation: crtCaseFlicker 0.14s infinite alternate;
        }
        @keyframes crtCaseFlicker {
            from { opacity: 0.95; }
            to { opacity: 1; }
        }
        .dock-minijeux .mj.verrou {
            border-color: #334155;
            opacity: 0.56;
            cursor: help;
            transition: border-color 0.15s ease, opacity 0.15s ease;
        }
        .dock-minijeux .mj.verrou:hover {
            border-color: #facc15;
            opacity: 0.88;
        }
        .mj-icone {
            position: relative;
            z-index: 2;
            line-height: 1;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .mj-pixel-svg {
            width: 30px;
            height: 30px;
            display: block;
            image-rendering: pixelated;
            image-rendering: crisp-edges;
            filter: drop-shadow(0 0 4px rgba(56, 189, 248, 0.4));
        }
        .mj-logo {
            width: 28px;
            height: 28px;
            object-fit: cover;
            border-radius: 4px;
            display: block;
            image-rendering: pixelated;
            image-rendering: crisp-edges;
        }
        .mj-court {
            position: relative;
            z-index: 2;
            font-family: 'Press Start 2P', monospace;
            font-size: 0.41rem;
            line-height: 1.2;
            max-width: 100%;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            color: #e2e8f0;
            text-shadow: 0 1px 2px #000, 0 0 5px rgba(56, 189, 248, 0.45);
        }

        /* --- Cockpit principal 3 colonnes : [Mini-jeux Gauche] [Cercle] [Boutique] --- */
        .cockpit-principal {
            max-width: 1420px;
            margin: 0 auto;
            display: grid;
            grid-template-columns: 86px 340px minmax(0, 1fr);
            gap: 18px;
            align-items: start;
        }

        /* Colonne du Cercle : Compteur + Gros cercle + Reset */
        .colonne-clic {
            position: sticky;
            top: 14px;
            background: #141b29;
            border: 1px solid #263147;
            border-radius: 18px;
            padding: 20px 16px;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 12px;
        }
        .compteur-bloc {
            width: 100%;
            box-sizing: border-box;
            padding: 10px;
            border-radius: 12px;
            background: #0f1521;
            border: 1px solid #243044;
        }
        .compteur-bloc h2 {
            margin: 0;
            font-size: 1.55rem;
            color: #facc15;
            word-break: break-word;
        }
        .compteur-bloc p {
            margin: 4px 0 0;
            font-size: 0.92rem;
            color: #94a3b8;
        }
        #clic {
            font-size: 2rem;
            width: 225px;
            height: 225px;
            padding: 0;
            margin: 6px 0;
            border-radius: 50%;
            border: 4px solid #4cc9f0;
            box-shadow: 0 0 28px rgba(76, 201, 240, 0.25);
            overflow: hidden;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            user-select: none;
            -webkit-user-select: none;
            transition: transform 0.06s ease, border-color 0.2s ease, box-shadow 0.2s ease;
        }
        #clic.en-feu {
            border-color: #fb923c;
            box-shadow: 0 0 36px rgba(251, 146, 60, 0.7), inset 0 0 20px rgba(251, 146, 60, 0.35);
        }
        #clic:active, #clic.actif-clavier {
            transform: scale(0.94);
        }
        #clic img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            border-radius: 50%;
            display: block;
            pointer-events: none;
        }

        .gain-flottant {
            position: fixed;
            pointer-events: none;
            user-select: none;
            -webkit-user-select: none;
            z-index: 150;
            font-weight: 800;
            font-size: 1.25rem;
            color: #facc15;
            text-shadow: 0 2px 8px rgba(0, 0, 0, 0.9), 0 0 12px rgba(250, 204, 21, 0.45);
            white-space: nowrap;
            will-change: transform, opacity;
            animation: flottementGain 0.85s cubic-bezier(0.16, 1, 0.3, 1) forwards;
        }
        .gain-flottant.feu {
            color: #fb923c;
            font-size: 1.5rem;
            text-shadow: 0 2px 10px rgba(0, 0, 0, 0.95), 0 0 16px rgba(251, 146, 60, 0.7);
        }
        @keyframes flottementGain {
            0% { opacity: 1; transform: translate(-50%, -40%) scale(0.85); }
            20% { opacity: 1; transform: translate(calc(-50% + var(--dx, 0px)), -95%) scale(1.08); }
            100% { opacity: 0; transform: translate(calc(-50% + var(--dx, 0px)), -230%) scale(0.95); }
        }

        #effets {
            width: 100%;
            display: flex;
            flex-direction: column;
            gap: 7px;
        }
        #effets:empty { display: none; }
        .buff-carte {
            background: #0f1521;
            border: 1px solid #334155;
            border-radius: 10px;
            padding: 7px 10px;
            text-align: left;
            font-size: 0.82rem;
            box-shadow: 0 4px 12px rgba(0, 0, 0, 0.35);
        }
        .buff-carte.feu { border-color: #f59e0b; }
        .buff-carte.elec { border-color: #fb923c; }
        .buff-carte.mineur { border-color: #38bdf8; }
        .buff-ligne {
            display: flex;
            justify-content: space-between;
            align-items: center;
            font-weight: 700;
            margin-bottom: 5px;
        }
        .buff-carte.feu .buff-ligne { color: #fde047; }
        .buff-carte.elec .buff-ligne { color: #fdba74; }
        .buff-carte.mineur .buff-ligne { color: #7dd3fc; }
        .buff-jauge {
            width: 100%;
            height: 5px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.1);
            overflow: hidden;
        }
        .buff-jauge-rempli {
            height: 100%;
            border-radius: 999px;
            transition: width 0.1s linear;
        }
        .buff-carte.feu .buff-jauge-rempli { background: linear-gradient(90deg, #f59e0b, #fde047); }
        .buff-carte.elec .buff-jauge-rempli { background: linear-gradient(90deg, #ea580c, #fb923c); }
        .buff-carte.mineur .buff-jauge-rempli { background: linear-gradient(90deg, #0284c7, #38bdf8); }

        #reset {
            width: 100%;
            margin-top: 4px;
            padding: 10px 14px;
            border-radius: 10px;
            background: #1e293b;
            border: 1px solid #475569;
            color: #f8fafc;
            font-weight: 700;
        }
        #reset:hover:not(:disabled) {
            border-color: #f59e0b;
            color: #fcd34d;
        }

        /* Jauge de progression vers le prochain point de prestige */
        .reset-barre-wrap {
            width: 100%;
            height: 8px;
            margin-top: 2px;
            background: #0f1521;
            border: 1px solid #334155;
            border-radius: 999px;
            overflow: hidden;
        }
        #reset-barre-rempli {
            height: 100%;
            width: 0%;
            background: linear-gradient(90deg, #f59e0b, #facc15);
            border-radius: 999px;
            transition: width 0.12s linear;
        }
        #reset-prochain {
            font-size: 0.78rem;
            color: #94a3b8;
        }

        /* Colonne de droite */
        .colonne-boutique {
            display: flex;
            flex-direction: column;
            gap: 14px;
            text-align: left;
            min-width: 0;
        }
        .barre-onglets {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 10px;
        }
        #onglets {
            display: flex;
            gap: 8px;
            margin: 0;
            flex-wrap: wrap;
        }
        #onglets button, #onglets a {
            padding: 8px 16px;
            border-radius: 10px;
            background: #161f30;
            border: 1px solid #334155;
            color: #e2e8f0;
            font-weight: 600;
            text-decoration: none;
            font-size: 0.88rem;
        }
        #onglets button.actif {
            background: #4cc9f0;
            border-color: #4cc9f0;
            color: #06121a;
            font-weight: 800;
        }
        #onglets a.onglet-vip {
            border-color: #facc15;
            color: #fde047;
            background: #231e14;
        }

        /* 1. Bloc Améliorations */
        #ameliorations {
            position: static !important;
            width: 100% !important;
            max-height: none !important;
            box-sizing: border-box;
            background: #141b29;
            border: 1px solid #263147;
            border-radius: 14px;
            padding: 12px 14px;
        }
        .amelio-entete {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 8px;
        }
        .amelio-entete h4 {
            margin: 0;
            font-size: 0.98rem;
            color: #e2e8f0;
        }
        .grille-amelio {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
        }
        .amelio {
            position: relative;
            width: 44px;
            height: 44px;
            border: 1px solid #64748b;
            border-radius: 8px;
            background: #1e293b;
            font-size: 1.45rem;
            line-height: 44px;
            text-align: center;
            cursor: pointer;
            user-select: none;
        }
        .amelio:hover:not(.chere):not(.achetee) {
            border-color: #4cc9f0;
            transform: translateY(-2px);
        }
        .amelio img {
            width: 100%;
            height: 100%;
            object-fit: cover;
            border-radius: 7px;
            display: block;
        }
        .amelio.chere { opacity: 0.4; cursor: default; }
        .amelio.achetee { opacity: 0.75; border-color: #4ade80; cursor: default; }
        .amelio.cache { display: none; }
        .bulle-contenu { display: none; }
        details summary {
            cursor: pointer;
            margin: 8px 0 4px;
            font-size: 0.84rem;
            color: #94a3b8;
        }

        /* 2. Bloc Usines */
        .bloc-section {
            background: #141b29;
            border: 1px solid #263147;
            border-radius: 14px;
            padding: 14px;
            box-sizing: border-box;
            width: 100%;
        }
        .usines-entete {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 10px;
        }
        .usines-entete h3 {
            margin: 0;
            font-size: 1.05rem;
        }
        .usines-sous-titre {
            font-size: 0.8rem;
            color: #94a3b8;
        }

        .selecteur-achat {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            background: #0f1521;
            border: 1px solid #263147;
            border-radius: 10px;
            padding: 4px 6px;
        }
        .selecteur-achat .petit {
            padding: 0 4px;
            font-weight: 600;
        }
        .btn-qte-achat {
            padding: 5px 11px;
            border-radius: 7px;
            background: #1b2436;
            border: 1px solid #334155;
            color: #cbd5e1;
            font-size: 0.82rem;
            font-weight: 700;
            transition: background 0.12s ease, color 0.12s ease, border-color 0.12s ease;
        }
        .btn-qte-achat:hover:not(.actif) {
            border-color: #4cc9f0;
            color: #f8fafc;
        }
        .btn-qte-achat.actif {
            background: #4cc9f0;
            border-color: #4cc9f0;
            color: #06121a;
            font-weight: 800;
        }

        #vue-jeu .liste-usines {
            display: grid !important;
            grid-template-columns: repeat(2, minmax(0, 1fr)) !important;
            gap: 10px !important;
            width: 100% !important;
        }
        #vue-jeu .liste-usines .usine {
            display: flex !important;
            flex-direction: row !important;
            align-items: center !important;
            justify-content: space-between !important;
            gap: 12px !important;
            width: 100% !important;
            max-width: none !important;
            min-width: 0 !important;
            margin: 0 !important;
            padding: 12px 14px !important;
            box-sizing: border-box !important;
            background: #1b2436 !important;
            border: 1px solid #334155 !important;
            border-radius: 12px !important;
            color: #f8fafc !important;
            text-align: left !important;
            transition: background 0.12s ease, border-color 0.12s ease, transform 0.08s ease;
        }
        #vue-jeu .liste-usines .usine:hover:not(:disabled) {
            background: #243047 !important;
            border-color: #4cc9f0 !important;
            transform: translateY(-1px);
        }
        #vue-jeu .usine-visuel {
            width: 44px;
            height: 44px;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
            font-size: 1.9rem;
            line-height: 1;
            background: rgba(15, 23, 42, 0.6);
            border-radius: 10px;
        }
        #vue-jeu .usine-visuel img {
            width: 38px;
            height: 38px;
            object-fit: cover;
            border-radius: 50%;
            display: block;
        }
        #vue-jeu .usine-infos {
            flex: 1;
            min-width: 0;
            display: flex;
            flex-direction: column;
            align-items: flex-start;
            gap: 4px;
        }
        #vue-jeu .usine-nom {
            width: 100%;
            font-size: 1rem;
            font-weight: 700;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        #vue-jeu .usine-cout {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 0.88rem;
            font-weight: 600;
            color: #4ade80;
            white-space: nowrap;
        }
        #vue-jeu .usine:disabled .usine-cout {
            color: #f87171;
        }
        .usine-lot:not(:empty) {
            font-size: 0.74rem;
            font-weight: 800;
            padding: 1px 6px;
            border-radius: 6px;
            background: rgba(76, 201, 240, 0.18);
            border: 1px solid rgba(76, 201, 240, 0.45);
            color: #7dd3fc;
        }
        #vue-jeu .usine-qte {
            font-size: 1.55rem;
            font-weight: 800;
            color: rgba(255, 255, 255, 0.42);
            flex-shrink: 0;
            padding-left: 6px;
        }

        /* 3. Bloc Étagères visuelles */
        .zone-etageres {
            display: flex;
            flex-direction: column;
            gap: 10px;
        }
        .etagere-vide {
            padding: 22px 16px;
            border: 1px dashed #334155;
            border-radius: 10px;
            color: #64748b;
            text-align: center;
            font-size: 0.9rem;
        }
        .etagere-ligne {
            position: relative;
            min-height: 58px;
            padding: 12px 14px;
            border-radius: 10px;
            background: linear-gradient(180deg, #1b2230 0%, #121722 100%);
            border: 1px solid #2d3748;
            box-shadow: inset 0 -6px 12px rgba(0, 0, 0, 0.45);
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 6px;
        }
        .etagere-titre {
            position: absolute;
            top: 4px;
            right: 10px;
            font-size: 0.7rem;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            color: rgba(255, 255, 255, 0.35);
            pointer-events: none;
        }
        .etagere-item {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 1.6rem;
            line-height: 1;
            transition: transform 0.12s ease;
        }
        .etagere-item:hover {
            transform: scale(1.22) translateY(-2px);
        }
        .etagere-item img {
            width: 30px;
            height: 30px;
            border-radius: 50%;
            object-fit: cover;
            border: 1px solid rgba(255, 255, 255, 0.25);
        }
        .etagere-surplus {
            font-size: 0.78rem;
            font-weight: 700;
            color: #cbd5e1;
            background: rgba(255, 255, 255, 0.1);
            padding: 3px 8px;
            border-radius: 999px;
        }

        /* Carrière */
        #mineurs {
            display: flex;
            flex-wrap: wrap;
            gap: 14px;
            justify-content: center;
            margin-top: 10px;
        }
        .mineur {
            width: 180px;
            padding: 10px;
            border: 1px solid #765;
            border-radius: 10px;
            background: #1b1814;
            text-align: center;
        }
        .mineur.cache { display: none; }
        .mineur .photo {
            width: 96px;
            height: 96px;
            margin: 0 auto 6px;
            border-radius: 50%;
            overflow: hidden;
            background: #333;
            font-size: 2.6rem;
            line-height: 96px;
            border: 3px solid #a85;
        }
        .mineur .photo img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .mineur .scene { font-size: 1.5rem; height: 32px; }
        .pioche { display: inline-block; transform-origin: 80% 80%; animation: frappe 0.9s ease-in-out infinite alternate; }
        @keyframes frappe { from { transform: rotate(-35deg); } to { transform: rotate(25deg); } }
        .barre { height: 10px; background: #333; border-radius: 5px; overflow: hidden; margin: 6px 0; }
        .rempli { height: 100%; width: 0; background: #fc6; }
        .gain { height: 20px; color: #fc6; font-weight: bold; opacity: 0; }
        .gain.flash { animation: monte 1.6s ease-out; }
        @keyframes monte { 0% { opacity: 1; transform: translateY(6px); } 100% { opacity: 0; transform: translateY(-14px); } }

        /* Infobulle partagée */
        #bulle {
            position: fixed;
            display: none;
            width: 270px;
            padding: 10px 12px;
            z-index: 100;
            pointer-events: none;
            background: #0b1120;
            border: 1px solid #475569;
            border-radius: 10px;
            text-align: left;
            font-size: 0.85rem;
            line-height: 1.45;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.7);
        }
        #bulle .effet { color: #8f8; }
        #bulle .prix { color: #fc6; }
        #bulle .bulle-titre {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 0.98rem;
            font-weight: 700;
            padding-bottom: 6px;
            margin-bottom: 6px;
            border-bottom: 1px solid #334155;
        }
        #bulle .bulle-stat { color: #cbd5e1; }
        #bulle .bulle-stat strong { color: #38bdf8; }

        /* Bouton flottant Trophée */
        #btn-succes-flottant {
            position: fixed;
            right: 20px;
            bottom: 20px;
            z-index: 115;
            width: 66px;
            height: 66px;
            border-radius: 18px;
            background: linear-gradient(145deg, #1b2436, #0f1521);
            border: 2px solid #facc15;
            box-shadow: 0 10px 26px rgba(0, 0, 0, 0.75), 0 0 18px rgba(250, 204, 21, 0.25);
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 2px;
            padding: 4px;
            color: #f8fafc;
            transition: transform 0.16s ease, box-shadow 0.2s ease, border-color 0.2s ease;
        }
        #btn-succes-flottant:hover {
            transform: translateY(-4px) scale(1.05);
            box-shadow: 0 14px 30px rgba(0, 0, 0, 0.85), 0 0 26px rgba(250, 204, 21, 0.55);
        }
        #btn-succes-flottant.nouveau { animation: pulseTrophee 0.9s ease-in-out 3; }
        @keyframes pulseTrophee {
            0%, 100% { transform: scale(1); box-shadow: 0 0 18px rgba(250, 204, 21, 0.35); }
            50% { transform: scale(1.13); box-shadow: 0 0 34px rgba(250, 204, 21, 0.95); }
        }
        .trophee-icone { font-size: 1.75rem; line-height: 1; filter: drop-shadow(0 2px 6px rgba(250, 204, 21, 0.45)); }
        .trophee-compteur {
            font-size: 0.7rem;
            font-weight: 800;
            color: #fde047;
            background: rgba(15, 23, 42, 0.85);
            padding: 1px 6px;
            border-radius: 999px;
            border: 1px solid rgba(250, 204, 21, 0.4);
        }

        #modal-succes {
            width: min(860px, 95vw);
            max-height: 88vh;
            padding: 20px;
            background: #131822;
            color: #e8ecf3;
            border: 2px solid #facc15;
            border-radius: 18px;
            text-align: left;
        }
        #modal-succes[open] { display: flex; flex-direction: column; gap: 14px; }
        #modal-succes::backdrop { background: rgba(0, 0, 0, 0.8); }
        .succes-entete {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            padding-bottom: 10px;
            border-bottom: 1px solid #2b3342;
        }
        .succes-entete h3 { margin: 0; font-size: 1.3rem; color: #facc15; }
        .succes-barre-globale {
            display: flex;
            flex-direction: column;
            gap: 6px;
            background: #1a2130;
            border: 1px solid #2b3342;
            border-radius: 12px;
            padding: 10px 14px;
        }
        .succes-barre-texte { display: flex; justify-content: space-between; font-size: 0.88rem; font-weight: 700; color: #e2e8f0; }
        .succes-piste { width: 100%; height: 10px; border-radius: 999px; background: #0d131f; overflow: hidden; }
        .succes-rempli { height: 100%; width: 0%; border-radius: 999px; background: linear-gradient(90deg, #f59e0b, #facc15, #4ade80); transition: width 0.3s ease; }
        .succes-filtres { display: flex; gap: 8px; flex-wrap: wrap; }
        .btn-filtre-succes { padding: 6px 14px; border-radius: 8px; background: #1a2130; border: 1px solid #334155; color: #cbd5e1; font-size: 0.84rem; font-weight: 700; }
        .btn-filtre-succes.actif { background: #facc15; border-color: #facc15; color: #090d16; }
        .grille-succes { overflow-y: auto; display: grid; grid-template-columns: repeat(auto-fill, minmax(250px, 1fr)); gap: 10px; padding-right: 4px; }
        .carte-succes { background: #192131; border: 1px solid #2e3a52; border-radius: 12px; padding: 11px 12px; display: flex; flex-direction: column; justify-content: space-between; gap: 8px; opacity: 0.58; }
        .carte-succes.debloque { opacity: 1; background: linear-gradient(160deg, #1d273b 0%, #162226 100%); border-color: #4ade80; }
        .carte-succes-haut { display: flex; align-items: flex-start; gap: 10px; }
        .carte-succes-icone { width: 42px; height: 42px; border-radius: 10px; background: #0f1521; border: 1px solid #334155; display: flex; align-items: center; justify-content: center; font-size: 1.45rem; flex-shrink: 0; }
        .carte-succes.debloque .carte-succes-icone { border-color: #facc15; background: rgba(250, 204, 21, 0.12); }
        .carte-succes-infos { min-width: 0; flex: 1; }
        .carte-succes-titre { font-weight: 800; font-size: 0.94rem; color: #f8fafc; margin-bottom: 2px; }
        .carte-succes.debloque .carte-succes-titre { color: #fde047; }
        .carte-succes-desc { font-size: 0.8rem; color: #94a3b8; line-height: 1.35; }
        .carte-succes-bas { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 0.74rem; }
        .badge-palier { padding: 2px 8px; border-radius: 999px; font-weight: 800; text-transform: uppercase; letter-spacing: 0.4px; }
        .palier-1 { background: rgba(74, 222, 128, 0.16); color: #86efac; border: 1px solid rgba(74, 222, 128, 0.4); }
        .palier-2 { background: rgba(56, 189, 248, 0.16); color: #7dd3fc; border: 1px solid rgba(56, 189, 248, 0.4); }
        .palier-3 { background: rgba(250, 204, 21, 0.16); color: #fde047; border: 1px solid rgba(250, 204, 21, 0.4); }
        .palier-4 { background: rgba(251, 146, 60, 0.18); color: #fdba74; border: 1px solid rgba(251, 146, 60, 0.45); }
        .palier-5 { background: rgba(232, 121, 249, 0.18); color: #f5d0fe; border: 1px solid rgba(232, 121, 249, 0.45); }
        .palier-6 { background: rgba(244, 63, 94, 0.22); color: #fda4af; border: 1px solid rgba(244, 63, 94, 0.55); }
        .succes-etat { font-weight: 700; color: #94a3b8; }
        .carte-succes.debloque .succes-etat { color: #4ade80; }

        /* Orbe surprise & Bannière */
        .orbe-surprise { position: fixed; z-index: 120; width: 96px; height: 96px; border: 0; padding: 0; background: transparent; border-radius: 50%; display: flex; align-items: center; justify-content: center; cursor: pointer; user-select: none; animation: orbeApparition 0.45s cubic-bezier(0.34, 1.56, 0.64, 1), orbeFlottement 2.6s ease-in-out infinite 0.45s; }
        .orbe-rayons { position: absolute; inset: -14px; border-radius: 50%; background: conic-gradient(from 0deg, rgba(250, 204, 21, 0.45), transparent 30deg, rgba(250, 204, 21, 0.45) 60deg, transparent 90deg, rgba(250, 204, 21, 0.45) 120deg, transparent 150deg, rgba(250, 204, 21, 0.45) 180deg, transparent 210deg, rgba(250, 204, 21, 0.45) 240deg, transparent 270deg, rgba(250, 204, 21, 0.45) 300deg, transparent 330deg, rgba(250, 204, 21, 0.45) 360deg); -webkit-mask-image: radial-gradient(circle, rgba(0,0,0,0.95) 32%, transparent 72%); mask-image: radial-gradient(circle, rgba(0,0,0,0.95) 32%, transparent 72%); animation: orbeRotation 9s linear infinite; pointer-events: none; }
        .orbe-ring { position: absolute; inset: 0; width: 100%; height: 100%; transform: rotate(-90deg); pointer-events: none; }
        .orbe-ring-fond { fill: none; stroke: rgba(15, 23, 42, 0.75); stroke-width: 6; }
        .orbe-ring-prog { fill: none; stroke: #facc15; stroke-width: 6; stroke-linecap: round; }
        .orbe-coeur { position: relative; width: 72px; height: 72px; border-radius: 50%; background: radial-gradient(circle at 30% 30%, #fef08a, #ca8a04 75%, #713f12); border: 2px solid #fef9c3; display: flex; align-items: center; justify-content: center; font-size: 2.35rem; overflow: hidden; pointer-events: none; }
        .orbe-coeur img { width: 100%; height: 100%; object-fit: cover; }
        .orbe-badge { position: absolute; bottom: -4px; padding: 1px 8px; border-radius: 999px; font-size: 0.66rem; font-weight: 900; background: #0f172a; border: 1px solid #facc15; color: #fde047; pointer-events: none; }
        .orbe-surprise.cosmique .orbe-coeur { background: radial-gradient(circle at 30% 30%, #f5d0fe, #9333ea 65%, #3b0764); border-color: #f0abfc; }
        .orbe-surprise.cosmique .orbe-badge { border-color: #e879f9; color: #f5d0fe; background: #2e1065; }
        @keyframes orbeApparition { 0% { opacity: 0; transform: scale(0.15) rotate(-35deg); } 100% { opacity: 1; transform: scale(1) rotate(0deg); } }
        @keyframes orbeFlottement { 0%, 100% { transform: translateY(0px) scale(1); } 50% { transform: translateY(-9px) scale(1.04); } }
        @keyframes orbeRotation { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
        .onde-choc-bonus { position: fixed; width: 24px; height: 24px; border-radius: 50%; border: 4px solid var(--c-onde, #facc15); pointer-events: none; z-index: 160; transform: translate(-50%, -50%) scale(0.4); animation: ondeChocAnim 0.55s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
        @keyframes ondeChocAnim { 0% { opacity: 1; transform: translate(-50%, -50%) scale(0.4); } 100% { opacity: 0; transform: translate(-50%, -50%) scale(6.5); } }
        .particule-bonus { position: fixed; width: 9px; height: 9px; border-radius: 50%; background: var(--c-part, #facc15); pointer-events: none; z-index: 161; transform: translate(-50%, -50%); animation: particuleAnim 0.65s cubic-bezier(0.16, 1, 0.3, 1) forwards; }
        @keyframes particuleAnim { 0% { opacity: 1; transform: translate(-50%, -50%) scale(1.1); } 100% { opacity: 0; transform: translate(calc(-50% + var(--tx)), calc(-50% + var(--ty))) scale(0.1); } }
        #banniere-bonus { position: fixed; left: 50%; top: 18px; transform: translate(-50%, -140%); z-index: 210; display: flex; align-items: center; gap: 12px; padding: 12px 20px; border-radius: 14px; background: rgba(15, 23, 42, 0.95); border: 2px solid #facc15; opacity: 0; pointer-events: none; transition: transform 0.38s cubic-bezier(0.22, 1, 0.36, 1), opacity 0.3s ease; text-align: left; max-width: 90vw; }
        #banniere-bonus.visible { opacity: 1; transform: translate(-50%, 0); }
        .ban-icone { font-size: 2rem; line-height: 1; flex-shrink: 0; }
        .ban-texte { display: flex; flex-direction: column; gap: 2px; }
        .ban-titre { font-size: 1rem; font-weight: 800; color: #fef08a; }
        .ban-sous { font-size: 0.85rem; color: #e2e8f0; }

        @media (max-width: 1020px) {
            .cockpit-principal { grid-template-columns: 1fr; }
            .dock-minijeux {
                position: static;
                flex-direction: row;
                flex-wrap: wrap;
                justify-content: center;
            }
            .colonne-clic { position: static; }
        }
        @media (max-width: 620px) {
            #vue-jeu .liste-usines { grid-template-columns: 1fr !important; }
        }
    </style>
</head>
<body>
    <!-- Barre du haut -->
    <header class="entete-top">
        <div class="entete-titre">
            <h1>BTSClickeur</h1>
            <span class="petit">Joueur : <b><?= htmlspecialchars($_SESSION["pseudo"]) ?></b></span>
            <span class="petit">• Prestige : <b><?= $pointsPrestige ?></b></span>
        </div>
        <div class="entete-actions">
            <a href="boutique_vip.php" class="btn-vip-presentoir">🏛️ Présentoirs VIP</a>
            <button type="button" id="ouvrir-arbre">🌳 Compétences</button>
            <button type="button" id="btn-classement">🏆 Classement</button>
            <button type="button" id="ouvrir-options">⚙️ Options</button>
            <a href="deconnexion.php">Déconnexion</a>
        </div>
    </header>

    <!-- Zone principale 3 colonnes : [Mini-jeux Gauche] | [Cercle] | [Boutique & Étagères] -->
    <main class="cockpit-principal">
        <!-- 1. Dock vertical des mini-jeux CRT & Pixel Art à gauche du cercle -->
        <nav class="dock-minijeux" aria-label="Mini-jeux">
            <span class="dock-titre">JEUX</span>
            <?php foreach ($minijeux as $m):
                $page = page_minijeu($m);
                $icone = icone_minijeu($m);
                $debloque = $page && (int) $m["possede"] >= (int) $m["quantite_min"];
                if ($debloque): ?>
                    <a class="mj" href="<?= htmlspecialchars($page) ?>" title="<?= htmlspecialchars($m["nom"]) ?>">
                        <span class="mj-icone" aria-hidden="true"><?= $icone ?></span>
                        <span class="mj-court"><?= htmlspecialchars($m["nom"]) ?></span>
                    </a>
                <?php else: ?>
                    <span class="mj verrou"
                          data-jeu="<?= htmlspecialchars($m["nom"]) ?>"
                          data-usine-req="<?= htmlspecialchars($m["usine_nom"]) ?>"
                          data-qte-req="<?= (int) $m["quantite_min"] ?>"
                          data-possede="<?= (int) $m["possede"] ?>">
                        <span class="mj-icone" aria-hidden="true"><?= svg_pixel_art("lock") ?></span>
                        <span class="mj-court"><?= htmlspecialchars($m["nom"]) ?></span>
                    </span>
                <?php endif; ?>
            <?php endforeach; ?>
        </nav>

        <!-- 2. Colonne du Cercle -->
        <aside class="colonne-clic">
            <div class="compteur-bloc">
                <h2><span id="tokens">0</span> Tokens</h2>
                <p><span id="production">0</span> tokens/s</p>
            </div>

            <button id="clic" title="Clique ou utilise ton raccourci clavier">
                <?php if ($teteClic): ?>
                    <img src="<?= htmlspecialchars($teteClic) ?>" alt="Clique !">
                <?php else: ?>
                    Clique !
                <?php endif; ?>
            </button>

            <div id="effets"></div>

            <button id="reset">Reset (+<span id="points-reset">0</span> points)</button>
            <div class="reset-barre-wrap" title="Progression vers le prochain point de prestige">
                <div id="reset-barre-rempli"></div>
            </div>
            <div id="reset-prochain">Prochain point : 0 %</div>
        </aside>

        <!-- 3. Colonne Boutique & Étagères -->
        <section class="colonne-boutique">
            <div class="barre-onglets">
                <div id="onglets">
                    <button type="button" class="actif" data-vue="jeu">🏪 Boutique & Étagères</button>
                    <button type="button" class="vue-btn" data-vue="carriere">⛏️ Carrière</button>
                    <a href="boutique_vip.php" class="onglet-vip">🏛️ Présentoirs VIP (Cheat)</a>
                </div>
                <span class="usines-sous-titre">Survole un élément pour voir ses détails</span>
            </div>

            <div id="vue-jeu" class="colonne-boutique">
                <!-- Améliorations -->
                <div id="ameliorations">
                    <div class="amelio-entete">
                        <h4>⚡ Améliorations</h4>
                    </div>
                    <div class="grille-amelio" id="amelio-dispo">
                        <?php foreach ($ameliorations as $a) { if (!$a["achetee"]) echo html_amelioration($a); } ?>
                    </div>
                    <details>
                        <summary>Acquises (<span id="nb-acquises">0</span>)</summary>
                        <div class="grille-amelio" id="amelio-acquises">
                            <?php foreach ($ameliorations as $a) { if ($a["achetee"]) echo html_amelioration($a); } ?>
                        </div>
                    </details>
                </div>

                <!-- Usines -->
                <div class="bloc-section">
                    <div class="usines-entete">
                        <h3>🏭 Usines</h3>
                        <div class="selecteur-achat" role="group" aria-label="Quantité d'achat">
                            <span class="petit">Achat :</span>
                            <button type="button" class="btn-qte-achat actif" data-mode="1">×1</button>
                            <button type="button" class="btn-qte-achat" data-mode="10">×10</button>
                            <button type="button" class="btn-qte-achat" data-mode="max">Max</button>
                        </div>
                    </div>
                    <div class="liste-usines">
                        <?php foreach ($usines as $u):
                            $mult = 1 + ($bonus["prod_usine"][$u["id_usine"]] ?? 0);
                            $coutInitial = cout_usine($u["cout_base"], (int) $u["quantite"], $bonus["cout_reduc"]);
                            $emoji = emoji_usine($u["nom"]);
                            $photo = $tetes[$u["id_usine"]] ?? "";
                        ?>
                            <button type="button"
                                    class="usine"
                                    data-id="<?= (int) $u["id_usine"] ?>"
                                    data-nom="<?= htmlspecialchars($u["nom"]) ?>"
                                    data-emoji="<?= htmlspecialchars($emoji) ?>"
                                    data-photo="<?= htmlspecialchars($photo) ?>"
                                    data-base="<?= htmlspecialchars((string) $u["cout_base"]) ?>"
                                    data-prod="<?= htmlspecialchars((string) $u["tokens_sec"]) ?>"
                                    data-mult="<?= htmlspecialchars((string) $mult) ?>"
                                    data-quantite="<?= (int) $u["quantite"] ?>"
                                    data-cout="<?= (float) $coutInitial ?>">
                                <span class="usine-visuel">
                                    <?php if ($photo !== ""): ?>
                                        <img src="<?= htmlspecialchars($photo) ?>" alt="">
                                    <?php else: ?>
                                        <span class="usine-icone" aria-hidden="true"><?= $emoji ?></span>
                                    <?php endif; ?>
                                </span>

                                <span class="usine-infos">
                                    <span class="usine-nom"><?= htmlspecialchars($u["nom"]) ?></span>
                                    <span class="usine-cout">🪙 <span class="c"><?= number_format((float) $coutInitial, 0, ",", " ") ?></span> <span class="usine-lot"></span></span>
                                </span>

                                <span class="usine-qte q"><?= (int) $u["quantite"] ?></span>
                            </button>
                        <?php endforeach; ?>
                    </div>
                </div>

                <!-- Étagères visuelles -->
                <div class="bloc-section">
                    <div class="usines-entete">
                        <h3>📦 Tes étagères</h3>
                        <span class="petit">Aperçu de tes usines possédées</span>
                    </div>
                    <div id="zone-etageres" class="zone-etageres"></div>
                </div>
            </div>

            <!-- Vue Carrière -->
            <div id="vue-carriere" class="bloc-section vue-cachee">
                <div class="usines-entete">
                    <h3>⛏️ La carrière à tokens</h3>
                    <span class="petit">Débloque des mineurs via les améliorations</span>
                </div>
                <p id="vide-carriere" class="petit">Aucun mineur pour l'instant.</p>
                <div id="mineurs">
                <?php foreach ($ameliorations as $a): if ($a["gain_ouvrier"] === null) continue; ?>
                    <div class="mineur cache"
                         data-id="<?= (int) $a["id_amelioration"] ?>"
                         data-gain="<?= (float) $a["gain_ouvrier"] ?>"
                         data-delai="<?= max(1, (int) $a["delai_ouvrier"]) ?>">
                        <div class="photo"><?= icone_amelioration($a) ?></div>
                        <b><?= htmlspecialchars($a["nom"]) ?></b>
                        <div class="scene"><span class="pioche">⛏️</span> 🪨</div>
                        <div class="barre"><div class="rempli"></div></div>
                        <div class="petit">+<?= number_format((float) $a["gain_ouvrier"], 0, ",", " ") ?> tokens / <?= (int) $a["delai_ouvrier"] ?> s</div>
                        <div class="gain"></div>
                    </div>
                <?php endforeach; ?>
                </div>
            </div>
        </section>
    </main>

    <!-- Case trophée en bas à droite -->
    <button type="button" id="btn-succes-flottant" title="Ouvrir les succès">
        <span class="trophee-icone" aria-hidden="true">🏆</span>
        <span class="trophee-compteur" id="trophee-compteur">0/0</span>
    </button>

    <!-- Fenêtre des Succès -->
    <dialog id="modal-succes">
        <div class="succes-entete">
            <h3>🏆 Succès & Trophées</h3>
            <button type="button" id="fermer-succes">✕ Fermer</button>
        </div>
        <div class="succes-barre-globale">
            <div class="succes-barre-texte">
                <span>Progression globale</span>
                <span id="succes-resume">0 / 0 débloqués (0 %)</span>
            </div>
            <div class="succes-piste">
                <div class="succes-rempli" id="succes-barre-rempli"></div>
            </div>
        </div>
        <div class="succes-filtres" role="group" aria-label="Filtrer les succès">
            <button type="button" class="btn-filtre-succes actif" data-filtre="tous">Tous</button>
            <button type="button" class="btn-filtre-succes" data-filtre="debloques">Débloqués</button>
            <button type="button" class="btn-filtre-succes" data-filtre="verrouilles">Verrouillés</button>
        </div>
        <div class="grille-succes" id="grille-succes"></div>
    </dialog>

    <div id="bulle"></div>
    <div id="banniere-bonus" role="status" aria-live="polite">
        <span class="ban-icone" id="ban-icone">🎁</span>
        <div class="ban-texte">
            <span class="ban-titre" id="ban-titre">Bonus !</span>
            <span class="ban-sous" id="ban-sous"></span>
        </div>
    </div>

    <!-- Fenêtre Options -->
    <dialog id="modal-options">
        <div class="opt-entete">
            <h3>⚙️ Options du jeu</h3>
            <button type="button" id="fermer-options">✕ Fermer</button>
        </div>
        <div class="opt-bloc">
            <h4>🔢 Affichage des grands nombres</h4>
            <div class="opt-ligne">
                <label class="opt-switch">
                    <input type="checkbox" id="opt-format-court">
                    <span>Abréger en millions, milliards...</span>
                </label>
                <span id="opt-format-exemple" class="petit">Ex : 100 milliards</span>
            </div>
        </div>
        <div class="opt-bloc">
            <h4>⌨️ Raccourci clavier (Clic)</h4>
            <p class="petit">Appuie sur la touche choisie pendant le jeu pour effectuer un clic.</p>
            <div class="opt-ligne">
                <span>Touche : <kbd id="opt-keybind-label" class="opt-kbd">Espace</kbd></span>
                <div class="opt-key-actions">
                    <button type="button" id="opt-keybind-changer" class="opt-btn-accent">🎯 Changer</button>
                    <button type="button" id="opt-keybind-reset">↺ Espace</button>
                    <button type="button" id="opt-keybind-off" class="opt-btn-danger">Désactiver</button>
                </div>
            </div>
        </div>
        <div class="opt-bloc">
            <h4>🔊 Audio & Bruitages</h4>
            <div class="opt-ligne">
                <label class="opt-switch">
                    <input type="checkbox" id="opt-son-actif">
                    <span>Activer les bruitages</span>
                </label>
                <button type="button" id="opt-test-son">🔔 Tester</button>
            </div>
            <div class="opt-ligne">
                <label for="opt-volume">Volume : <b id="opt-volume-val">45 %</b></label>
                <input type="range" id="opt-volume" min="0" max="100" value="45">
            </div>
        </div>
        <div class="opt-bloc">
            <h4>🖼️ Image du bouton central</h4>
            <p class="petit">Choisis n'importe quelle photo depuis ton appareil ou colle un lien d'image.</p>
            <div class="opt-apercu-zone">
                <div id="opt-apercu" class="opt-apercu">Clique !</div>
                <div class="opt-controles-img">
                    <label class="opt-btn-fichier">
                        📁 Choisir une image sur mon appareil
                        <input type="file" id="opt-fichier-img" accept="image/*" hidden>
                    </label>
                    <div class="opt-url-row">
                        <input type="url" id="opt-url-img" placeholder="https://... (lien d'image)">
                        <button type="button" id="opt-appliquer-url">OK</button>
                    </div>
                    <button type="button" id="opt-reset-img" class="opt-btn-danger">↺ Remettre l'image par défaut</button>
                </div>
            </div>
        </div>
    </dialog>
    <style>
        #modal-options { width: min(500px, 94vw); padding: 20px; background: #131822; color: #e8ecf3; border: 2px solid #4cc9f0; border-radius: 16px; text-align: left; }
        #modal-options::backdrop { background: rgba(0, 0, 0, 0.78); }
        .opt-entete { display: flex; justify-content: space-between; align-items: center; margin-bottom: 14px; padding-bottom: 10px; border-bottom: 1px solid #2b3342; }
        .opt-entete h3 { margin: 0; color: #4cc9f0; }
        .opt-bloc { background: #1a2130; border: 1px solid #2b3342; border-radius: 12px; padding: 14px; margin-bottom: 14px; }
        .opt-bloc h4 { margin: 0 0 8px; font-size: 1rem; }
        .opt-ligne { display: flex; justify-content: space-between; align-items: center; gap: 10px; flex-wrap: wrap; margin-top: 8px; }
        .opt-kbd { display: inline-block; padding: 4px 10px; background: #0d131f; border: 1px solid #4cc9f0; border-radius: 6px; font-family: monospace; font-weight: 700; color: #4cc9f0; }
        .opt-key-actions { display: flex; gap: 6px; flex-wrap: wrap; }
        .opt-btn-accent { background: #4cc9f0; color: #06121a; font-weight: 700; border-color: #4cc9f0; }
        .opt-btn-accent.ecoute { background: #facc15; border-color: #facc15; color: #111; }
        .opt-switch { display: flex; align-items: center; gap: 8px; cursor: pointer; font-weight: 600; }
        .opt-switch input { width: 18px; height: 18px; accent-color: #4cc9f0; }
        #opt-volume { flex: 1; max-width: 240px; accent-color: #4cc9f0; cursor: pointer; }
        .opt-apercu-zone { display: flex; align-items: center; gap: 16px; flex-wrap: wrap; margin-top: 10px; }
        .opt-apercu { width: 110px; height: 110px; border-radius: 50%; border: 3px solid #4cc9f0; overflow: hidden; display: flex; align-items: center; justify-content: center; background: #222a39; font-weight: bold; flex-shrink: 0; box-shadow: 0 0 18px rgba(76, 201, 240, 0.3); }
        .opt-apercu img { width: 100%; height: 100%; object-fit: cover; display: block; }
        .opt-controles-img { flex: 1; min-width: 210px; display: flex; flex-direction: column; gap: 8px; }
        .opt-btn-fichier { display: inline-block; text-align: center; padding: 9px 12px; background: #4cc9f0; color: #06121a; font-weight: bold; border-radius: 10px; cursor: pointer; }
        .opt-url-row { display: flex; gap: 6px; }
        .opt-url-row input { flex: 1; min-width: 0; padding: 7px 10px; font-size: 0.85rem; }
        .opt-btn-danger { border-color: #a04b5c; background: #3a1f28; font-size: 0.85rem; }
    </style>

    <script>
        let tokens = <?= json_encode((float) $partie["tokens"]) ?>;
        let dernierSauve = tokens;
        let dernierTemps = Date.now();
        let achatEnCours = false;
        let resetEnCours = false;
        let sauvegardeEnCours = Promise.resolve();
        let deltaEnVol = 0;
        let modeAchat = "1";
        let usineSurvolee = null;

        const VIP_MULT_GLOBAL = <?= (float) $vip["mult_global"] ?>;
        const VIP_MULT_CLIC = <?= (float) $vip["clics_mult"] ?>;
        const ID_PARTIE = <?= (int) $partie["id_partie"] ?>;
        const VIP_VITESSE_MINEURS = <?= (float) $vip["vitesse_mineurs"] ?>;

        const POINTS_PRESTIGE_ACTUELS = <?= (int) $pointsPrestige ?>;
        const BONUS_CLIC = <?= (float) $bonus["clic_plus"] ?>;
        const BONUS_PROD = <?= (float) $bonus["prod_mult"] ?>;
        const BONUS_COUT_REDUC = <?= (float) $bonus["cout_reduc"] ?>;
        const BONUS_DEPART = <?= (float) $bonus["depart"] ?>;
        const BONUS_PRESTIGE = <?= (float) $bonus["prestige_mult"] ?>;
        const SURPRISE_FREQ = <?= (float) $bonus["surprise_freq"] ?>;
        const SURPRISE_GAIN = <?= (float) $bonus["surprise_gain"] ?>;
        const SURPRISE_DUREE = <?= (float) $bonus["surprise_duree"] ?>;
        const IMAGE_SURPRISE = <?= is_file(__DIR__ . "/images/bonus.jpg") ? '"images/bonus.jpg"' : 'null' ?>;
        const IMAGE_CLIC_DEFAUT = <?= $teteClic ? json_encode($teteClic) : 'null' ?>;
        const CLE_IMAGE_CLIC = "bts_clic_image_" + <?= json_encode($_SESSION["pseudo"]) ?>;
        const CLE_KEYBIND_CLIC = "bts_clic_keybind_" + <?= json_encode($_SESSION["pseudo"]) ?>;
        const CLE_FORMAT_COURT = "bts_format_court_" + <?= json_encode($_SESSION["pseudo"]) ?>;

        let toucheClicCode = localStorage.getItem(CLE_KEYBIND_CLIC) || "Space";
        let formatCourtActif = localStorage.getItem(CLE_FORMAT_COURT) !== "0";
        let ecouteTouche = false;

        let frenesieFin = 0;
        let frenesieTotal = 1;
        let clicFeuFin = 0;
        let clicFeuTotal = 1;
        let mineursBoostFin = 0;
        let mineursBoostTotal = 1;

        const usines = document.querySelectorAll(".usine");
        const ameliorations = document.querySelectorAll(".amelio");
        const mineurs = document.querySelectorAll(".mineur");
        const amelioParId = {};
        ameliorations.forEach(a => amelioParId[a.dataset.id] = a);

        const ECHELLES_NOMBRES = [
            { seuil: 1e30, sing: "quintillion",   plur: "quintillions" },
            { seuil: 1e27, sing: "quadrilliard",  plur: "quadrilliards" },
            { seuil: 1e24, sing: "quadrillion",   plur: "quadrillions" },
            { seuil: 1e21, sing: "trilliard",     plur: "trilliards" },
            { seuil: 1e18, sing: "trillion",      plur: "trillions" },
            { seuil: 1e15, sing: "billiard",      plur: "billiards" },
            { seuil: 1e12, sing: "billion",       plur: "billions" },
            { seuil: 1e9,  sing: "milliard",      plur: "milliards" },
            { seuil: 1e6,  sing: "million",       plur: "millions" }
        ];

        function formaterNombre(n, decimalesSousMillion = 0) {
            const num = Number(n);
            if (!Number.isFinite(num)) return "0";
            const abs = Math.abs(num);

            if (formatCourtActif && abs >= 1e6) {
                for (const echelle of ECHELLES_NOMBRES) {
                    if (abs >= echelle.seuil) {
                        const val = num / echelle.seuil;
                        const mot = Math.abs(val) < 2 ? echelle.sing : echelle.plur;
                        const txt = val.toLocaleString("fr-FR", {
                            minimumFractionDigits: 0,
                            maximumFractionDigits: 2
                        });
                        return txt + " " + mot;
                    }
                }
            }

            if (decimalesSousMillion > 0) {
                return num.toLocaleString("fr-FR", {
                    minimumFractionDigits: decimalesSousMillion,
                    maximumFractionDigits: decimalesSousMillion
                });
            }
            return Math.floor(num).toLocaleString("fr-FR");
        }

        const nombre = n => formaterNombre(n, 0);
        const formaterCout = n => formaterNombre(Math.round(Number(n)), 0);

        function coutUnitaireUsine(u, qte) {
            if (qte === Number(u.dataset.quantite)) {
                return Number(u.dataset.cout);
            }
            const base = Number(u.dataset.base);
            return Math.max(1, Math.ceil(base * Math.pow(1.15, qte) * (1 - BONUS_COUT_REDUC)));
        }

        function calculLotUsine(u) {
            const qteActuelle = Number(u.dataset.quantite);
            if (modeAchat === "1") {
                const cout = coutUnitaireUsine(u, qteActuelle);
                return { nb: 1, cout, achetable: tokens >= cout };
            }
            if (modeAchat === "10") {
                let total = 0;
                for (let i = 0; i < 10; i++) {
                    total += coutUnitaireUsine(u, qteActuelle + i);
                }
                return { nb: 10, cout: total, achetable: tokens >= total };
            }
            let total = 0;
            let nb = 0;
            while (nb < 10000) {
                const c = coutUnitaireUsine(u, qteActuelle + nb);
                if (total + c > tokens) break;
                total += c;
                nb++;
            }
            if (nb === 0) {
                return { nb: 1, cout: coutUnitaireUsine(u, qteActuelle), achetable: false };
            }
            return { nb, cout: total, achetable: true };
        }

        document.querySelectorAll(".btn-qte-achat").forEach(btn => {
            btn.addEventListener("click", () => {
                modeAchat = btn.dataset.mode;
                document.querySelectorAll(".btn-qte-achat").forEach(b => b.classList.toggle("actif", b === btn));
                Son.jouer("bouton");
                afficher();
            });
        });

        function appliquerImageClic() {
            const perso = localStorage.getItem(CLE_IMAGE_CLIC);
            const src = String(perso || IMAGE_CLIC_DEFAUT || "").replace(/"/g, "%22");
            const contenu = src ? `<img src="${src}" alt="Clique !">` : "Clique !";
            document.getElementById("clic").innerHTML = contenu;
            const apercu = document.getElementById("opt-apercu");
            if (apercu) apercu.innerHTML = contenu;
        }
        appliquerImageClic();

        document.querySelectorAll("#onglets button").forEach(b => b.addEventListener("click", () => {
            document.querySelectorAll("#onglets button").forEach(x => x.classList.toggle("actif", x === b));
            document.getElementById("vue-jeu").classList.toggle("vue-cachee", b.dataset.vue !== "jeu");
            document.getElementById("vue-carriere").classList.toggle("vue-cachee", b.dataset.vue !== "carriere");
        }));

        function bonusAmelio() {
            const b = { prod: 0, clic: 0, clicProd: 0, flat: 0, usine: {} };
            ameliorations.forEach(a => {
                if (a.dataset.achetee !== "1") return;
                const v = Number(a.dataset.valeur);
                switch (a.dataset.type) {
                    case "prod_mult": b.prod += v; break;
                    case "clic_plus": b.clic += v; break;
                    case "clic_prod": b.clicProd += v; break;
                    case "prod_flat": b.flat += v; break;
                    case "prod_usine": b.usine[a.dataset.usine] = (b.usine[a.dataset.usine] || 0) + v; break;
                }
            });
            return b;
        }

        function prodUnitaireUsine(u, A = bonusAmelio()) {
            const multGlobal = (1 + BONUS_PROD + A.prod) * (Date.now() < frenesieFin ? 7 : 1) * VIP_MULT_GLOBAL;
            return Number(u.dataset.prod) * (Number(u.dataset.mult) + (A.usine[u.dataset.id] || 0)) * multGlobal;
        }

        function production() {
            const A = bonusAmelio();
            let total = A.flat;
            usines.forEach(u => total += u.dataset.prod * (Number(u.dataset.mult) + (A.usine[u.dataset.id] || 0)) * u.dataset.quantite);
            return total * (1 + BONUS_PROD + A.prod) * (Date.now() < frenesieFin ? 7 : 1) * VIP_MULT_GLOBAL;
        }

        function rendreEtageres() {
            const conteneur = document.getElementById("zone-etageres");
            const MAX_ICONES = 28;
            let html = "";
            let auMoinsUne = false;

            usines.forEach(u => {
                const qte = Number(u.dataset.quantite);
                if (qte <= 0) return;
                auMoinsUne = true;
                const nbAffiches = Math.min(qte, MAX_ICONES);
                const visuel = u.dataset.photo ? `<img src="${u.dataset.photo}" alt="">` : u.dataset.emoji;
                let items = "";
                for (let i = 0; i < nbAffiches; i++) items += `<span class="etagere-item">${visuel}</span>`;
                if (qte > MAX_ICONES) items += `<span class="etagere-surplus">+${qte - MAX_ICONES}</span>`;
                html += `<div class="etagere-ligne"><span class="etagere-titre">${u.dataset.nom} (${qte})</span>${items}</div>`;
            });

            conteneur.innerHTML = auMoinsUne
                ? html
                : `<div class="etagere-vide">Achète ta première usine juste au-dessus pour remplir tes étagères !</div>`;
        }

        function valeurPartie() {
            let valeur = Math.floor(tokens);
            usines.forEach(u => {
                for (let k = 0; k < Number(u.dataset.quantite); k++) {
                    valeur += Math.ceil(Number(u.dataset.base) * Math.pow(1.15, k));
                }
            });
            ameliorations.forEach(a => { if (a.dataset.achetee === "1") valeur += Number(a.dataset.cout); });
            return valeur;
        }

        const SEUIL_RESET = 1e6; // 1 million de valeur pour le 1er point (courbe cubique)

        function infoReset() {
            const val = Math.max(0, valeurPartie() - BONUS_DEPART);
            const mult = 1 + BONUS_PRESTIGE;

            if (val < SEUIL_RESET) {
                return {
                    points: 0,
                    progression: Math.min(100, (val / SEUIL_RESET) * 100)
                };
            }

            const brut = mult * Math.cbrt(val / SEUIL_RESET);
            const points = Math.floor(brut + 1e-9);
            const seuilActuel = SEUIL_RESET * Math.pow(points / mult, 3);
            const seuilSuivant = SEUIL_RESET * Math.pow((points + 1) / mult, 3);
            const progression = Math.max(
                0,
                Math.min(100, ((val - seuilActuel) / (seuilSuivant - seuilActuel)) * 100)
            );

            return { points, progression };
        }

        function pointsReset() {
            return infoReset().points;
        }

        const progression = {};
        function mineursActifsCount() {
            let nb = 0;
            mineurs.forEach(m => { if (amelioParId[m.dataset.id].dataset.achetee === "1") nb++; });
            return nb;
        }

        function tickMineurs(dt) {
            let nb = 0;
            const multVitesse = (Date.now() < mineursBoostFin ? 5 : 1) * VIP_VITESSE_MINEURS;
            mineurs.forEach(m => {
                const actif = amelioParId[m.dataset.id].dataset.achetee === "1";
                m.classList.toggle("cache", !actif);
                if (!actif) return;
                nb++;
                const delai = Number(m.dataset.delai);
                const gain = Number(m.dataset.gain) * VIP_MULT_GLOBAL;
                progression[m.dataset.id] = (progression[m.dataset.id] || 0) + dt * multVitesse;
                if (progression[m.dataset.id] >= delai) {
                    const n = Math.floor(progression[m.dataset.id] / delai);
                    progression[m.dataset.id] -= n * delai;
                    tokens += n * gain;
                    const g = m.querySelector(".gain");
                    g.textContent = "+" + nombre(n * gain);
                    g.classList.remove("flash");
                    void g.offsetWidth;
                    g.classList.add("flash");
                }
                m.querySelector(".rempli").style.width = (100 * progression[m.dataset.id] / delai) + "%";
            });
            document.getElementById("vide-carriere").style.display = nb ? "none" : "block";
        }

        function carteBuffHTML(classe, label, restantMs, totalMs) {
            const sec = Math.ceil(restantMs / 1000);
            const pct = Math.max(0, Math.min(100, (restantMs / Math.max(1, totalMs)) * 100));
            return `
                <div class="buff-carte ${classe}">
                    <div class="buff-ligne"><span>${label}</span><span>${sec} s</span></div>
                    <div class="buff-jauge"><div class="buff-jauge-rempli" style="width:${pct}%"></div></div>
                </div>
            `;
        }

        function afficher() {
            document.getElementById("tokens").textContent = nombre(tokens);
            document.getElementById("production").textContent = formaterNombre(production(), 1);

            usines.forEach(u => {
                const lot = calculLotUsine(u);
                u.disabled = achatEnCours || resetEnCours || !lot.achetable;
                u.querySelector(".c").textContent = formaterCout(lot.cout);
                u.querySelector(".usine-lot").textContent = lot.nb > 1 ? "×" + lot.nb : "";
            });

            if (usineSurvolee && bulle.style.display === "block") ouvrirBulleUsine(usineSurvolee);

            const valeur = valeurPartie();
            const quantites = {};
            usines.forEach(u => quantites[u.dataset.id] = Number(u.dataset.quantite));
            let acquises = 0;
            ameliorations.forEach(a => {
                const achetee = a.dataset.achetee === "1";
                const reqOk = !a.dataset.req || amelioParId[a.dataset.req].dataset.achetee === "1";
                const usineOk = !a.dataset.usine || (quantites[a.dataset.usine] || 0) >= Number(a.dataset.qmin);
                const visible = achetee || (reqOk && usineOk && valeur >= Number(a.dataset.cout) / 4);
                a.classList.toggle("achetee", achetee);
                a.classList.toggle("cache", !visible);
                a.classList.toggle("chere", !achetee && tokens < Number(a.dataset.cout));
                if (achetee) {
                    acquises++;
                    const cible = document.getElementById("amelio-acquises");
                    if (a.parentElement !== cible) cible.appendChild(a);
                }
            });
            document.getElementById("nb-acquises").textContent = acquises;

            const maintenant = Date.now();
            const enFeu = maintenant < clicFeuFin;
            btnClic.classList.toggle("en-feu", enFeu);

            const effetsHtml = [];
            if (maintenant < frenesieFin) effetsHtml.push(carteBuffHTML("feu", "🔥 Frénésie ×7", frenesieFin - maintenant, frenesieTotal));
            if (enFeu) effetsHtml.push(carteBuffHTML("elec", "⚡ Clic Surchargé ×15", clicFeuFin - maintenant, clicFeuTotal));
            if (maintenant < mineursBoostFin) effetsHtml.push(carteBuffHTML("mineur", "⛏️ Ruée vers l'Or ×5", mineursBoostFin - maintenant, mineursBoostTotal));
            document.getElementById("effets").innerHTML = effetsHtml.join("");

            const info = infoReset();
            const points = info.points;
            document.getElementById("points-reset").textContent = nombre(points);
            document.getElementById("reset").disabled = resetEnCours || achatEnCours || points < 1;
            document.getElementById("reset-barre-rempli").style.width = info.progression.toFixed(1) + "%";
            document.getElementById("reset-prochain").textContent = "Prochain point : " + Math.floor(info.progression) + " %";

            verifierSucces();
        }

        const bulle = document.getElementById("bulle");
        function placerBulle(rect) {
            let left = rect.left - bulle.offsetWidth - 10;
            if (left < 8) left = rect.right + 10;
            if (left + bulle.offsetWidth > window.innerWidth - 8) left = window.innerWidth - bulle.offsetWidth - 8;
            let top = rect.top;
            if (top + bulle.offsetHeight > window.innerHeight - 8) top = window.innerHeight - bulle.offsetHeight - 8;
            bulle.style.left = Math.max(8, left) + "px";
            bulle.style.top = Math.max(8, top) + "px";
        }

        function ouvrirBulleUsine(u) {
            const qte = Number(u.dataset.quantite);
            const unitaire = prodUnitaireUsine(u);
            const totaleUsine = unitaire * qte;
            const prodGlobale = production();
            const part = prodGlobale > 0 ? ((totaleUsine / prodGlobale) * 100).toFixed(1) : "0.0";
            const lot = calculLotUsine(u);

            bulle.innerHTML = `
                <div class="bulle-titre"><span>${u.dataset.emoji}</span><span>${u.dataset.nom}</span></div>
                <div class="bulle-stat">Possédées : <strong>${qte}</strong></div>
                <div class="bulle-stat">Unitaire : <strong>+${formaterNombre(unitaire, 1)}/s</strong></div>
                <div class="bulle-stat">Total : <strong>+${formaterNombre(totaleUsine, 1)}/s</strong> (${part}%)</div>
                <div class="prix" style="margin-top:6px;">Coût (×${lot.nb}) : ${formaterCout(lot.cout)} tokens</div>
            `;
            bulle.style.display = "block";
            placerBulle(u.getBoundingClientRect());
        }

        usines.forEach(u => {
            u.addEventListener("mouseenter", () => { usineSurvolee = u; ouvrirBulleUsine(u); });
            u.addEventListener("mouseleave", () => { if (usineSurvolee === u) usineSurvolee = null; bulle.style.display = "none"; });
        });

        ameliorations.forEach(a => {
            a.addEventListener("mouseenter", () => {
                usineSurvolee = null;
                bulle.innerHTML = a.querySelector(".bulle-contenu").innerHTML;
                const prixEl = bulle.querySelector(".prix");
                if (prixEl) prixEl.textContent = "Coût : " + formaterCout(a.dataset.cout) + " tokens";
                bulle.style.display = "block";
                placerBulle(a.getBoundingClientRect());
            });
            a.addEventListener("mouseleave", () => bulle.style.display = "none");
        });

        // ---------- Infobulle des mini-jeux verrouillés ----------
        document.addEventListener("mouseover", (e) => {
            const el = e.target.closest(".dock-minijeux .mj.verrou");
            if (!el) return;

            usineSurvolee = null;
            const nomJeu = el.dataset.jeu || el.querySelector(".mj-court")?.textContent || "Mini-jeu";
            const usineReq = el.dataset.usineReq || "";
            const qteReq = Number(el.dataset.qteReq) || 1;

            if (usineReq) {
                let possede = Number(el.dataset.possede) || 0;
                usines.forEach(u => {
                    if (u.dataset.nom === usineReq) possede = Number(u.dataset.quantite) || 0;
                });

                const etat = possede >= qteReq
                    ? `<div class="effet" style="margin-top:4px;">✅ Condition remplie — recharge la page (F5) !</div>`
                    : `<div class="bulle-stat">Progression : <strong>${possede} / ${qteReq}</strong></div>`;

                bulle.innerHTML = `
                    <div class="bulle-titre"><span>🔒</span><span>${nomJeu}</span></div>
                    <div class="prix">Requiert : ${qteReq} × ${usineReq}</div>
                    ${etat}
                `;
            } else {
                const texteTitle = el.getAttribute("title") || el.dataset.title || "Mini-jeu verrouillé";
                if (el.hasAttribute("title")) {
                    el.dataset.title = texteTitle;
                    el.removeAttribute("title");
                }
                bulle.innerHTML = `
                    <div class="bulle-titre"><span>🔒</span><span>${nomJeu}</span></div>
                    <div class="prix">${texteTitle}</div>
                `;
            }

            bulle.style.display = "block";
            placerBulle(el.getBoundingClientRect());
        });

        document.addEventListener("mouseout", (e) => {
            const el = e.target.closest(".dock-minijeux .mj.verrou");
            if (el && !el.contains(e.relatedTarget)) {
                bulle.style.display = "none";
            }
        });

        const btnClic = document.getElementById("clic");
        let animClavierTimer = null;

        function formaterGainClic(gain) {
            if (gain < 10 && !Number.isInteger(gain)) return "+" + gain.toLocaleString("fr-FR", { maximumFractionDigits: 1 });
            return "+" + nombre(gain);
        }

        function afficherGainClic(gain, eventSouris, enFeu) {
            const el = document.createElement("span");
            el.className = enFeu ? "gain-flottant feu" : "gain-flottant";
            el.textContent = formaterGainClic(gain);
            const rect = btnClic.getBoundingClientRect();
            const parSouris = eventSouris && eventSouris.clientX > 0 && eventSouris.clientY > 0;
            const x = parSouris ? eventSouris.clientX : rect.left + rect.width / 2;
            const y = parSouris ? eventSouris.clientY - 12 : rect.top + 16;
            const dx = Math.round((Math.random() - 0.5) * 44);
            el.style.setProperty("--dx", dx + "px");
            el.style.left = x + "px";
            el.style.top = y + "px";
            document.body.appendChild(el);
            const nettoyer = () => el.remove();
            el.addEventListener("animationend", nettoyer, { once: true });
            setTimeout(nettoyer, 950);
        }

        function effectuerClic(depuisClavier = false, eventSouris = null) {
            if (resetEnCours) return;
            Son.jouer("clic");
            const A = bonusAmelio();
            const enFeu = Date.now() < clicFeuFin;
            const gain = (1 + BONUS_CLIC + A.clic + production() * A.clicProd) * (enFeu ? 15 : 1) * VIP_MULT_CLIC;
            tokens += gain;
            statsSucces.clics = (statsSucces.clics || 0) + 1;
            afficherGainClic(gain, depuisClavier ? null : eventSouris, enFeu);
            if (depuisClavier) {
                btnClic.classList.add("actif-clavier");
                clearTimeout(animClavierTimer);
                animClavierTimer = setTimeout(() => btnClic.classList.remove("actif-clavier"), 85);
            }
            afficher();
        }

        btnClic.addEventListener("click", (e) => effectuerClic(false, e));

        setInterval(() => {
            const maintenant = Date.now();
            const dt = (maintenant - dernierTemps) / 1000;
            tokens += production() * dt;
            dernierTemps = maintenant;
            tickMineurs(dt);
            afficher();
        }, 100);

        // Envoie seulement ce qui a été gagné depuis la dernière sauvegarde,
        // puis reprend le solde de la base (qui inclut les gains des mini-jeux).
        function sauvegarder() {
            sauvegardeEnCours = sauvegardeEnCours.then(async () => {
                if (resetEnCours) return;
                const delta = Math.floor(tokens - dernierSauve);
                deltaEnVol = delta;
                const r = await fetch("sauvegarder.php", {
                    method: "POST",
                    body: new URLSearchParams({ delta: delta, id_partie: ID_PARTIE })
                });
                if (r.status === 409) { resetEnCours = true; location.reload(); return; }
                if (!r.ok) return;
                const data = await r.json();
                synchroniser(Number(data.tokens), dernierSauve + delta);
            }).catch(() => {}).finally(() => { deltaEnVol = 0; });
            return sauvegardeEnCours;
        }

        // soldeServeur = solde en base ; dejaCompte = part du solde local que la base connaît
        function synchroniser(soldeServeur, dejaCompte = dernierSauve) {
            const gainDepuis = tokens - dejaCompte;
            dernierSauve = soldeServeur;
            tokens = soldeServeur + gainDepuis;
        }

        document.getElementById("btn-classement").addEventListener("click", async () => {
            await sauvegarder();
            location.href = "classement.php";
        });

        usines.forEach(u => u.addEventListener("click", async () => {
            if (achatEnCours || resetEnCours) return;
            const lot = calculLotUsine(u);
            if (!lot.achetable) return;

            achatEnCours = true;
            afficher();
            try {
                await sauvegarder();
                const r = await fetch("acheter.php", {
                    method: "POST",
                    body: new URLSearchParams({ id_usine: u.dataset.id, mode: modeAchat })
                });
                const data = await r.json().catch(() => null);
                if (r.ok && data && data.ok !== false && data.quantite !== undefined) {
                    Son.jouer("achat");
                    synchroniser(Number(data.tokens));
                    u.dataset.quantite = data.quantite;
                    u.dataset.cout = data.prochain;
                    u.querySelector(".q").textContent = data.quantite;
                    rendreEtageres();
                } else {
                    Son.jouer("erreur");
                }
            } finally {
                achatEnCours = false;
                afficher();
            }
        }));

        ameliorations.forEach(a => a.addEventListener("click", async () => {
            if (achatEnCours || resetEnCours) return;
            if (a.dataset.achetee === "1" || a.classList.contains("cache") || tokens < Number(a.dataset.cout)) return;
            achatEnCours = true;
            afficher();
            try {
                await sauvegarder();
                const r = await fetch("acheter_amelioration.php", {
                    method: "POST",
                    body: new URLSearchParams({ id_amelioration: a.dataset.id })
                });
                const data = await r.json().catch(() => null);
                if (r.ok && data && data.ok !== false && data.cout !== undefined) {
                    Son.jouer("achat");
                    synchroniser(Number(data.tokens));
                    a.dataset.achetee = "1";
                    bulle.style.display = "none";
                } else {
                    Son.jouer("erreur");
                }
            } finally {
                achatEnCours = false;
                afficher();
            }
        }));

        document.getElementById("reset").addEventListener("click", async () => {
            if (achatEnCours || resetEnCours) return;
            const points = pointsReset();
            if (points < 1) return;
            if (!confirm("Recommencer la partie et gagner " + nombre(points) + " points de prestige ?")) return;

            Son.jouer("reset");
            await sauvegarder();
            resetEnCours = true;
            afficher();
            localStorage.removeItem(CLE_CADEAU_ACTIF);
            localStorage.removeItem(CLE_CADEAU_PROCHAIN);
            const r = await fetch("reset.php", { method: "POST" });
            if (r.ok) location.reload();
            else { resetEnCours = false; afficher(); alert("Reset impossible."); }
        });

        // ---------- Succès ----------
        const CLE_SUCCES = "bts_succes_" + <?= json_encode($_SESSION["pseudo"]) ?>;
        const PALIERS_INFO = {
            1: { nom: "Débutant", classe: "palier-1" },
            2: { nom: "Apprenti", classe: "palier-2" },
            3: { nom: "Confirmé", classe: "palier-3" },
            4: { nom: "Expert", classe: "palier-4" },
            5: { nom: "Légendaire", classe: "palier-5" },
            6: { nom: "Quasi Impossible", classe: "palier-6" }
        };
        const LISTE_SUCCES = [
            { id: "clic_1", palier: 1, icone: "👆", nom: "Premier Pas", desc: "Effectuer ton tout premier clic.", cible: 1, val: s => s.clics },
            { id: "tok_100", palier: 1, icone: "🪙", nom: "Argent de Poche", desc: "Posséder 100 tokens.", cible: 100, val: s => s.maxTokens },
            { id: "usi_1", palier: 1, icone: "🏗️", nom: "Première Pierre", desc: "Acheter ta première usine.", cible: 1, val: s => s.totalUsines },
            { id: "ame_1", palier: 1, icone: "⚡", nom: "Optimisé", desc: "Acheter ta première amélioration.", cible: 1, val: s => s.amelios },
            { id: "clic_100", palier: 1, icone: "🖱️", nom: "Échauffement", desc: "Effectuer 100 clics.", cible: 100, val: s => s.clics },
            { id: "tok_10k", palier: 1, icone: "💰", nom: "Petit Capital", desc: "Atteindre 10 000 tokens.", cible: 1e4, val: s => s.maxTokens },
            { id: "usi_25", palier: 2, icone: "🏭", nom: "Petite PME", desc: "Posséder 25 usines au total.", cible: 25, val: s => s.totalUsines },
            { id: "prod_100", palier: 2, icone: "⚙️", nom: "Automatisation", desc: "Produire 100 tokens par seconde.", cible: 100, val: s => s.prod },
            { id: "surp_1", palier: 2, icone: "🎁", nom: "Coup de Chance", desc: "Attraper ton premier orbe surprise.", cible: 1, val: s => s.surprises },
            { id: "tok_1m", palier: 2, icone: "💎", nom: "Millionnaire", desc: "Atteindre 1 million de tokens.", cible: 1e6, val: s => s.maxTokens },
            { id: "clic_1000", palier: 2, icone: "🔥", nom: "Frénésie du Clic", desc: "Effectuer 1 000 clics.", cible: 1000, val: s => s.clics },
            { id: "ame_15", palier: 2, icone: "📚", nom: "Collectionneur", desc: "Acheter 15 améliorations.", cible: 15, val: s => s.amelios },
            { id: "min_1", palier: 2, icone: "⛏️", nom: "Chef de Chantier", desc: "Débloquer ton premier mineur dans la Carrière.", cible: 1, val: s => s.mineurs },
            { id: "usi_150", palier: 3, icone: "🏢", nom: "Groupe Industriel", desc: "Posséder 150 usines au total.", cible: 150, val: s => s.totalUsines },
            { id: "prod_1m", palier: 3, icone: "🚀", nom: "Flux Continu", desc: "Produire 1 million de tokens/s.", cible: 1e6, val: s => s.prod },
            { id: "tok_1b", palier: 3, icone: "🏦", nom: "Milliardaire", desc: "Atteindre 1 milliard de tokens.", cible: 1e9, val: s => s.maxTokens },
            { id: "surp_10", palier: 3, icone: "🎯", nom: "Chasseur de Bonus", desc: "Attraper 10 orbes surprises.", cible: 10, val: s => s.surprises },
            { id: "pres_1", palier: 3, icone: "✨", nom: "Nouvelle Ère", desc: "Obtenir ton premier point de prestige.", cible: 1, val: s => s.prestige },
            { id: "ame_50", palier: 3, icone: "🧠", nom: "Cerveau Galactique", desc: "Acheter 50 améliorations.", cible: 50, val: s => s.amelios },
            { id: "usi_500", palier: 4, icone: "🌐", nom: "Empire Numérique", desc: "Posséder 500 usines au total.", cible: 500, val: s => s.totalUsines },
            { id: "tok_1t", palier: 4, icone: "👑", nom: "Billionnaire", desc: "Atteindre 1 billion de tokens.", cible: 1e12, val: s => s.maxTokens },
            { id: "prod_1b", palier: 4, icone: "⚡", nom: "Usine à Gaz", desc: "Produire 1 milliard de tokens/s.", cible: 1e9, val: s => s.prod },
            { id: "clic_10k", palier: 4, icone: "⌨️", nom: "Clavier en Feu", desc: "Effectuer 10 000 clics.", cible: 10000, val: s => s.clics },
            { id: "pres_10", palier: 4, icone: "🌟", nom: "Vétéran du Prestige", desc: "Cumuler 10 points de prestige.", cible: 10, val: s => s.prestige },
            { id: "ame_120", palier: 4, icone: "🏅", nom: "Arsenal Complet", desc: "Acheter 120 améliorations.", cible: 120, val: s => s.amelios },
            { id: "tok_1q", palier: 5, icone: "🪐", nom: "Maître du Billiard", desc: "Atteindre 1 billiard de tokens.", cible: 1e15, val: s => s.maxTokens },
            { id: "usi_1500", palier: 5, icone: "🛸", nom: "Mégalopole", desc: "Posséder 1 500 usines au total.", cible: 1500, val: s => s.totalUsines },
            { id: "tok_1qi", palier: 5, icone: "🌌", nom: "Trillionnaire", desc: "Atteindre 1 trillion de tokens.", cible: 1e18, val: s => s.maxTokens },
            { id: "prod_1t", palier: 5, icone: "💥", nom: "Singularité Productive", desc: "Produire 1 billion de tokens/s.", cible: 1e12, val: s => s.prod },
            { id: "surp_50", palier: 5, icone: "🍀", nom: "Béni des Dieux", desc: "Attraper 50 orbes surprises.", cible: 50, val: s => s.surprises },
            { id: "pres_100", palier: 5, icone: "🔮", nom: "Maître du Temps", desc: "Cumuler 100 points de prestige.", cible: 100, val: s => s.prestige },
            { id: "ame_220", palier: 5, icone: "📖", nom: "Encyclopédie Vivante", desc: "Acheter 220 améliorations.", cible: 220, val: s => s.amelios },
            { id: "tok_1sx", palier: 6, icone: "☄️", nom: "Seigneur du Trilliard", desc: "Atteindre 1 trilliard de tokens.", cible: 1e21, val: s => s.maxTokens },
            { id: "usi_3000", palier: 6, icone: "🕳️", nom: "Architecte de l'Infini", desc: "Posséder 3 000 usines au total.", cible: 3000, val: s => s.totalUsines },
            { id: "tok_1sp", palier: 6, icone: "👑", nom: "Empereur Quadrillion", desc: "Atteindre 1 quadrillion de tokens.", cible: 1e24, val: s => s.maxTokens },
            { id: "prod_1qi", palier: 6, icone: "⚡", nom: "Big Bang Numérique", desc: "Produire 1 trillion de tokens/s.", cible: 1e18, val: s => s.prod },
            { id: "clic_100k", palier: 6, icone: "🦾", nom: "Doigts Bioniques", desc: "Effectuer 100 000 clics.", cible: 1e5, val: s => s.clics },
            { id: "pres_10k", palier: 6, icone: "♾️", nom: "Divinité du Prestige", desc: "Cumuler 10 000 points de prestige.", cible: 10000, val: s => s.prestige },
            { id: "tok_1no", palier: 6, icone: "🌌", nom: "Dieu de BTSClickeur", desc: "Atteindre 1 quintillion de tokens (quasi impossible).", cible: 1e30, val: s => s.maxTokens }
        ];

        let statsSucces = (() => {
            try {
                const brut = JSON.parse(localStorage.getItem(CLE_SUCCES) || "{}");
                return {
                    clics: Number(brut.clics) || 0,
                    surprises: Number(brut.surprises) || 0,
                    maxTokens: Math.max(Number(brut.maxTokens) || 0, tokens),
                    debloques: (brut.debloques && typeof brut.debloques === "object") ? brut.debloques : {}
                };
            } catch (e) {
                return { clics: 0, surprises: 0, maxTokens: tokens, debloques: {} };
            }
        })();

        let filtreSuccesActif = "tous";
        let dernierSaveSucces = 0;
        function sauvegarderSuccesLocal(force = false) {
            const maintenant = Date.now();
            if (!force && maintenant - dernierSaveSucces < 1000) return;
            dernierSaveSucces = maintenant;
            try { localStorage.setItem(CLE_SUCCES, JSON.stringify(statsSucces)); } catch (e) {}
        }

        function snapshotJeuSucces() {
            if (tokens > statsSucces.maxTokens) statsSucces.maxTokens = tokens;
            let totalUsines = 0;
            usines.forEach(u => totalUsines += Number(u.dataset.quantite));
            let amelios = 0;
            ameliorations.forEach(a => { if (a.dataset.achetee === "1") amelios++; });
            return { clics: statsSucces.clics, surprises: statsSucces.surprises, maxTokens: statsSucces.maxTokens, totalUsines, amelios, prod: production(), prestige: POINTS_PRESTIGE_ACTUELS, mineurs: mineursActifsCount() };
        }

        function majCompteurTrophee() {
            const total = LISTE_SUCCES.length;
            const nbDebloques = LISTE_SUCCES.filter(s => Boolean(statsSucces.debloques[s.id])).length;
            const pct = total > 0 ? Math.round((nbDebloques / total) * 100) : 0;
            document.getElementById("trophee-compteur").textContent = nbDebloques + "/" + total;
            const resumeEl = document.getElementById("succes-resume");
            if (resumeEl) {
                resumeEl.textContent = `${nbDebloques} / ${total} débloqués (${pct} %)`;
                document.getElementById("succes-barre-rempli").style.width = pct + "%";
            }
        }

        function rendreGrilleSucces() {
            const conteneur = document.getElementById("grille-succes");
            if (!conteneur) return;
            const snap = snapshotJeuSucces();
            majCompteurTrophee();
            const cartes = LISTE_SUCCES.filter(s => {
                const ok = Boolean(statsSucces.debloques[s.id]);
                if (filtreSuccesActif === "debloques") return ok;
                if (filtreSuccesActif === "verrouilles") return !ok;
                return true;
            }).map(s => {
                const ok = Boolean(statsSucces.debloques[s.id]);
                const palier = PALIERS_INFO[s.palier];
                const actuelle = Math.min(s.cible, Math.max(0, Number(s.val(snap)) || 0));
                const etatTxt = ok ? "✅ Débloqué" : `${formaterNombre(actuelle, 0)} / ${formaterNombre(s.cible, 0)}`;
                return `
                    <div class="carte-succes ${ok ? "debloque" : ""}">
                        <div class="carte-succes-haut">
                            <div class="carte-succes-icone">${ok ? s.icone : "🔒"}</div>
                            <div class="carte-succes-infos">
                                <div class="carte-succes-titre">${s.nom}</div>
                                <div class="carte-succes-desc">${s.desc}</div>
                            </div>
                        </div>
                        <div class="carte-succes-bas">
                            <span class="badge-palier ${palier.classe}">${palier.nom}</span>
                            <span class="succes-etat">${etatTxt}</span>
                        </div>
                    </div>
                `;
            });
            conteneur.innerHTML = cartes.length ? cartes.join("") : `<p class="petit">Aucun succès dans cette catégorie.</p>`;
        }

        function verifierSucces() {
            const snap = snapshotJeuSucces();
            const nouveaux = [];
            for (const s of LISTE_SUCCES) {
                if (statsSucces.debloques[s.id]) continue;
                if ((Number(s.val(snap)) || 0) >= s.cible) { statsSucces.debloques[s.id] = Date.now(); nouveaux.push(s); }
            }
            if (nouveaux.length > 0) {
                sauvegarderSuccesLocal(true);
                majCompteurTrophee();
                const btnTrophee = document.getElementById("btn-succes-flottant");
                btnTrophee.classList.remove("nouveau");
                void btnTrophee.offsetWidth;
                btnTrophee.classList.add("nouveau");
                if (nouveaux.length === 1) { Son.jouer("recolter"); annoncer("🏆 Succès : " + nouveaux[0].nom, nouveaux[0].desc); }
                else { Son.jouer("surprise"); annoncer("🏆 " + nouveaux.length + " succès débloqués !"); }
                if (document.getElementById("modal-succes").open) rendreGrilleSucces();
            } else sauvegarderSuccesLocal(false);
        }

        (() => {
            const modalSucces = document.getElementById("modal-succes");
            document.getElementById("btn-succes-flottant").addEventListener("click", () => { Son.jouer("bouton"); rendreGrilleSucces(); modalSucces.showModal(); });
            document.getElementById("fermer-succes").addEventListener("click", () => modalSucces.close());
            modalSucces.addEventListener("click", e => { if (e.target === modalSucces) modalSucces.close(); });
            document.querySelectorAll(".btn-filtre-succes").forEach(btn => {
                btn.addEventListener("click", () => {
                    filtreSuccesActif = btn.dataset.filtre;
                    document.querySelectorAll(".btn-filtre-succes").forEach(b => b.classList.toggle("actif", b === btn));
                    Son.jouer("bouton");
                    rendreGrilleSucces();
                });
            });
        })();

        // ---------- Orbe surprise ----------
        const CLE_CADEAU_ACTIF = "bts_cadeau_actif_" + <?= json_encode($_SESSION["pseudo"]) ?>;
        const CLE_CADEAU_PROCHAIN = "bts_cadeau_prochain_" + <?= json_encode($_SESSION["pseudo"]) ?>;
        let cadeauActifState = null;
        let banniereTimer = null;

        function annoncer(titre, sousTitre = "") {
            const ban = document.getElementById("banniere-bonus");
            document.getElementById("ban-titre").textContent = titre;
            document.getElementById("ban-sous").textContent = sousTitre;
            ban.classList.add("visible");
            clearTimeout(banniereTimer);
            banniereTimer = setTimeout(() => ban.classList.remove("visible"), 4200);
        }

        function planifierSurprise(premiere) {
            const secondes = premiere ? 25 + Math.random() * 25 : (85 + Math.random() * 140) * Math.max(0.15, 1 - SURPRISE_FREQ);
            const delaiMs = secondes * 1000;
            localStorage.setItem(CLE_CADEAU_PROCHAIN, String(Date.now() + delaiMs));
            setTimeout(() => apparitionSurprise(null), delaiMs);
        }

        function apparitionSurprise(etatSauve = null) {
            if (!etatSauve && (document.hidden || resetEnCours)) { planifierSurprise(true); return; }
            const estCosmique = etatSauve ? Boolean(etatSauve.estCosmique) : (Math.random() < 0.25);
            const dureeVie = etatSauve ? Number(etatSauve.dureeVie) : (estCosmique ? 11000 : 14000) * (1 + SURPRISE_DUREE);
            const restantInitial = etatSauve ? Math.min(dureeVie, Number(etatSauve.restant)) : dureeVie;
            const left = etatSauve ? etatSauve.left : ((12 + Math.random() * 72).toFixed(2) + "vw");
            const top = etatSauve ? etatSauve.top : ((16 + Math.random() * 64).toFixed(2) + "vh");
            const circonference = 2 * Math.PI * 44;

            cadeauActifState = { estCosmique, dureeVie, restant: restantInitial, left, top };
            localStorage.setItem(CLE_CADEAU_ACTIF, JSON.stringify(cadeauActifState));
            localStorage.removeItem(CLE_CADEAU_PROCHAIN);

            const bouton = document.createElement("button");
            bouton.type = "button";
            bouton.className = estCosmique ? "orbe-surprise cosmique" : "orbe-surprise";
            const visuelCoeur = IMAGE_SURPRISE ? `<img src="${IMAGE_SURPRISE}" alt="">` : (estCosmique ? "🌌" : "🎁");
            bouton.innerHTML = `
                <span class="orbe-rayons"></span>
                <svg class="orbe-ring" viewBox="0 0 100 100"><circle class="orbe-ring-fond" cx="50" cy="50" r="44"></circle><circle class="orbe-ring-prog" cx="50" cy="50" r="44" stroke-dasharray="${circonference.toFixed(2)}" stroke-dashoffset="0"></circle></svg>
                <span class="orbe-coeur">${visuelCoeur}</span>
                <span class="orbe-badge">${estCosmique ? "COSMIQUE" : "BONUS"}</span>
            `;
            bouton.style.left = left;
            bouton.style.top = top;
            document.body.appendChild(bouton);

            const cercleProg = bouton.querySelector(".orbe-ring-prog");
            const debut = performance.now();
            let actif = true;
            function animer(maintenant) {
                if (!actif) return;
                const restant = restantInitial - (maintenant - debut);
                if (cadeauActifState) cadeauActifState.restant = restant;
                if (restant <= 0) {
                    actif = false;
                    cadeauActifState = null;
                    localStorage.removeItem(CLE_CADEAU_ACTIF);
                    bouton.remove();
                    planifierSurprise(false);
                    return;
                }
                cercleProg.style.strokeDashoffset = (circonference * (1 - restant / dureeVie)).toFixed(2);
                requestAnimationFrame(animer);
            }
            requestAnimationFrame(animer);

            bouton.addEventListener("click", () => {
                if (!actif) return;
                actif = false;
                statsSucces.surprises = (statsSucces.surprises || 0) + 1;
                cadeauActifState = null;
                localStorage.removeItem(CLE_CADEAU_ACTIF);
                bouton.remove();
                Son.jouer("surprise");
                const gain = Math.max(250, production() * 450) * (1 + SURPRISE_GAIN);
                tokens += gain;
                let effet = "";
                if (estCosmique) {
                    // L'orbe cosmique donne en plus un bonus temporaire au hasard
                    const choix = Math.floor(Math.random() * (mineursActifsCount() > 0 ? 3 : 2));
                    if (choix === 0) { frenesieTotal = 20000; frenesieFin = Date.now() + frenesieTotal; effet = " + Frénésie ×7"; }
                    else if (choix === 1) { clicFeuTotal = 15000; clicFeuFin = Date.now() + clicFeuTotal; effet = " + Clic Surchargé ×15"; }
                    else { mineursBoostTotal = 30000; mineursBoostFin = Date.now() + mineursBoostTotal; effet = " + Ruée vers l'Or ×5"; }
                }
                annoncer("🎁 Coffre Bonus !", "+" + nombre(gain) + " tokens récoltés" + effet);
                afficher();
                planifierSurprise(false);
            });
        }

        (() => {
            const prochain = Number(localStorage.getItem(CLE_CADEAU_PROCHAIN) || 0);
            let sauve = null;
            try { sauve = JSON.parse(localStorage.getItem(CLE_CADEAU_ACTIF)); } catch (e) {}
            if (sauve && sauve.restant > 0) apparitionSurprise(sauve);
            else if (prochain > 0) setTimeout(() => apparitionSurprise(null), Math.max(500, prochain - Date.now()));
            else planifierSurprise(true);
        })();

        // ---------- Fenêtre Options ----------
        (() => {
            const modal = document.getElementById("modal-options");
            const checkFormat = document.getElementById("opt-format-court");
            const labelFormatEx = document.getElementById("opt-format-exemple");
            const checkSon = document.getElementById("opt-son-actif");
            const sliderVol = document.getElementById("opt-volume");
            const labelVol = document.getElementById("opt-volume-val");
            const inputFichier = document.getElementById("opt-fichier-img");
            const inputUrl = document.getElementById("opt-url-img");
            const labelKeybind = document.getElementById("opt-keybind-label");
            const btnChangerKey = document.getElementById("opt-keybind-changer");

            function formaterTouche(code) {
                if (!code || code === "NONE") return "Désactivé";
                if (code === "Space") return "Espace";
                if (code.startsWith("Key")) return code.slice(3);
                if (code.startsWith("Digit")) return code.slice(5);
                return code;
            }
            function syncKeybindUI() {
                ecouteTouche = false;
                btnChangerKey.classList.remove("ecoute");
                btnChangerKey.textContent = "🎯 Changer";
                labelKeybind.textContent = formaterTouche(toucheClicCode);
            }
            function syncFormatUI() {
                checkFormat.checked = formatCourtActif;
                labelFormatEx.textContent = "Ex : " + formaterNombre(100000000000, 0);
            }
            function syncAudioUI() {
                checkSon.checked = !Son.estMuet();
                const pct = Math.round(Son.getVolume() * 100);
                sliderVol.value = pct;
                sliderVol.disabled = Son.estMuet();
                labelVol.textContent = pct + " %";
            }

            document.getElementById("ouvrir-options").addEventListener("click", () => { syncFormatUI(); syncAudioUI(); syncKeybindUI(); appliquerImageClic(); modal.showModal(); });
            document.getElementById("fermer-options").addEventListener("click", () => { syncKeybindUI(); modal.close(); });
            modal.addEventListener("close", syncKeybindUI);
            modal.addEventListener("click", e => { if (e.target === modal) modal.close(); });

            checkFormat.addEventListener("change", () => {
                formatCourtActif = checkFormat.checked;
                localStorage.setItem(CLE_FORMAT_COURT, formatCourtActif ? "1" : "0");
                syncFormatUI();
                afficher();
                if (document.getElementById("modal-succes").open) rendreGrilleSucces();
                Son.jouer("bouton");
            });

            btnChangerKey.addEventListener("click", () => { ecouteTouche = true; btnChangerKey.classList.add("ecoute"); btnChangerKey.textContent = "⌨️ Appuie..."; labelKeybind.textContent = "..."; });
            document.getElementById("opt-keybind-reset").addEventListener("click", () => { toucheClicCode = "Space"; localStorage.setItem(CLE_KEYBIND_CLIC, toucheClicCode); syncKeybindUI(); Son.jouer("bouton"); });
            document.getElementById("opt-keybind-off").addEventListener("click", () => { toucheClicCode = "NONE"; localStorage.setItem(CLE_KEYBIND_CLIC, toucheClicCode); syncKeybindUI(); Son.jouer("bouton"); });

            window.addEventListener("keydown", (e) => {
                if (ecouteTouche) {
                    e.preventDefault();
                    if (e.code !== "Escape") { toucheClicCode = e.code; localStorage.setItem(CLE_KEYBIND_CLIC, toucheClicCode); }
                    syncKeybindUI();
                    return;
                }
                if (toucheClicCode === "NONE" || e.code !== toucheClicCode) return;
                if (modal.open || document.getElementById("arbre").open || document.getElementById("modal-succes").open) return;
                const tag = document.activeElement ? document.activeElement.tagName : "";
                if (tag === "INPUT" || tag === "TEXTAREA" || tag === "SELECT") return;
                e.preventDefault();
                if (!e.repeat) effectuerClic(true);
            });

            checkSon.addEventListener("change", () => { Son.setMuet(!checkSon.checked); syncAudioUI(); });
            sliderVol.addEventListener("input", () => { Son.setVolume(Number(sliderVol.value) / 100); labelVol.textContent = sliderVol.value + " %"; });
            document.getElementById("opt-test-son").addEventListener("click", () => Son.jouer("recolter"));

            inputFichier.addEventListener("change", () => {
                const fichier = inputFichier.files && inputFichier.files[0];
                if (!fichier) return;
                const lecteur = new FileReader();
                lecteur.onload = () => {
                    const img = new Image();
                    img.onload = () => {
                        const canvas = document.createElement("canvas");
                        canvas.width = 400; canvas.height = 400;
                        const ctx = canvas.getContext("2d");
                        const m = Math.min(img.width, img.height);
                        ctx.drawImage(img, (img.width - m) / 2, (img.height - m) / 2, m, m, 0, 0, 400, 400);
                        localStorage.setItem(CLE_IMAGE_CLIC, canvas.toDataURL("image/jpeg", 0.85));
                        appliquerImageClic();
                        Son.jouer("achat");
                    };
                    img.src = lecteur.result;
                };
                lecteur.readAsDataURL(fichier);
                inputFichier.value = "";
            });

            document.getElementById("opt-appliquer-url").addEventListener("click", () => {
                const url = inputUrl.value.trim();
                if (!url) return;
                localStorage.setItem(CLE_IMAGE_CLIC, url);
                appliquerImageClic();
                inputUrl.value = "";
            });
            document.getElementById("opt-reset-img").addEventListener("click", () => { localStorage.removeItem(CLE_IMAGE_CLIC); appliquerImageClic(); });
        })();

        setInterval(() => { if (!achatEnCours && !resetEnCours) sauvegarder(); }, 1000);
        window.addEventListener("pageshow", e => { if (e.persisted) location.reload(); });
        window.addEventListener("pagehide", () => {
            if (resetEnCours) return;
            sauvegarderSuccesLocal(true);
            if (cadeauActifState) localStorage.setItem(CLE_CADEAU_ACTIF, JSON.stringify(cadeauActifState));
            const delta = Math.floor(tokens - dernierSauve - deltaEnVol);
            navigator.sendBeacon("sauvegarder.php", new URLSearchParams({ delta: delta, id_partie: ID_PARTIE }));
            dernierSauve += delta;
        });
        document.querySelectorAll("a").forEach(lien => lien.addEventListener("click", async (e) => {
            if (e.ctrlKey || e.metaKey || e.shiftKey) return;
            e.preventDefault();
            sauvegarderSuccesLocal(true);
            await sauvegarder();
            location.href = lien.href;
        }));

        majCompteurTrophee();
        rendreEtageres();
        afficher();
    </script>

    <dialog id="arbre">
        <button type="button" id="fermer-arbre">✕ Fermer</button>
        <iframe id="cadre-arbre" title="Arbre de compétences"></iframe>
    </dialog>
    <style>
        #arbre { width: min(1100px, 95vw); height: 90vh; padding: 10px; background: #0d1017; border: 2px solid #4cc9f0; border-radius: 16px; }
        #arbre[open] { display: flex; flex-direction: column; gap: 8px; }
        #arbre::backdrop { background: rgba(0,0,0,0.75); }
        #fermer-arbre { align-self: flex-end; }
        #cadre-arbre { flex: 1; width: 100%; border: 0; }
    </style>
    <script>
        (() => {
            const fenetre = document.getElementById("arbre");
            const cadre = document.getElementById("cadre-arbre");
            let achat = false;
            document.getElementById("ouvrir-arbre").addEventListener("click", () => { cadre.src = "competences.php"; fenetre.showModal(); });
            cadre.addEventListener("load", () => { if (cadre.contentWindow.location.search.includes("ok=1")) achat = true; });
            document.getElementById("fermer-arbre").addEventListener("click", () => fenetre.close());
            fenetre.addEventListener("close", () => { if (achat) location.reload(); });
        })();
    </script>
</body>
</html>