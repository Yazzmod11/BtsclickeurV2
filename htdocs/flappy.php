<?php
ob_start();
session_start();
if (!isset($_SESSION["id_joueur"])) {
    header("Location: connexion.php");
    exit;
}
require "db.php";
require "vip_helper.php";
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$id_joueur = (int) $_SESSION["id_joueur"];

// Création / mise à jour automatique de la table SQL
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
    shop_json TEXT NULL,
    shop_reroll_cout INT NOT NULL DEFAULT 2
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

foreach (["inventaire_json" => "TEXT NULL", "shop_json" => "TEXT NULL", "shop_reroll_cout" => "INT NOT NULL DEFAULT 2"] as $colCheck => $colDef) {
    $existe = $pdo->query("SHOW COLUMNS FROM flappy_profil LIKE '$colCheck'")->fetch();
    if (!$existe) {
        $pdo->exec("ALTER TABLE flappy_profil ADD COLUMN $colCheck $colDef");
    }
}

$req = $pdo->prepare("INSERT IGNORE INTO flappy_profil (id_joueur) VALUES (?)");
$req->execute([$id_joueur]);

$req = $pdo->prepare("SELECT id_partie FROM partie WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1");
$req->execute([$id_joueur]);
$id_partie = (int) $req->fetchColumn();
$vip = $id_partie ? vip_bonus($pdo, $id_partie) : ["flappy_mult" => 1.0, "flappy_boucliers" => 0, "flappy_aimant" => 0];

const FLAPPY_UPGRADES = [
    "aimant" => [
        "col" => "upg_aimant",
        "nom" => "Aimant à Pièces",
        "desc" => "Attire automatiquement les pièces pixelisées proches de l'oiseau.",
        "max" => 5,
        "prix" => [15, 45, 120, 300, 750]
    ],
    "bouclier" => [
        "col" => "upg_bouclier",
        "nom" => "Pare-Feu Avancé",
        "desc" => "Ajoute +1 bouclier absorbant un crash contre un rack serveur.",
        "max" => 3,
        "prix" => [30, 100, 280]
    ],
    "taille" => [
        "col" => "upg_taille",
        "nom" => "Compression .ZIP",
        "desc" => "Réduit la taille de l'oiseau pour faufiler tes ailes entre les baies.",
        "max" => 5,
        "prix" => [20, 60, 150, 350, 800]
    ],
    "multi" => [
        "col" => "upg_multi",
        "nom" => "Overclocking Doré",
        "desc" => "Augmente la valeur de chaque pièce récoltée (+50 % par niveau).",
        "max" => 5,
        "prix" => [25, 75, 190, 450, 1000]
    ],
    "aero" => [
        "col" => "upg_aero",
        "nom" => "Stabilisateur CPU",
        "desc" => "Contrôle aérien plus doux et gravité réduite pour un vol précis.",
        "max" => 5,
        "prix" => [15, 50, 130, 320, 700]
    ]
];

function catalogue_items_flappy(): array {
    return [
        "ghost_walk" => ["nom" => "Mode Fantôme", "prix" => 6, "rarete" => "Rare", "couleur" => "#38bdf8", "desc" => "Traverse tous les tuyaux sans collision pendant 6 secondes."],
        "god_dash" => ["nom" => "Hyper-Boost Divin", "prix" => 12, "rarete" => "Légendaire", "couleur" => "#f59e0b", "desc" => "Vitesse x2.6, invincible et explose les tuyaux (+1 score, +2 pièces) pendant 4.5 s."],
        "ddos_ram" => ["nom" => "Bulldozer DDoS", "prix" => 8, "rarete" => "Épique", "couleur" => "#ef4444", "desc" => "Pulvérise instantanément tous les tuyaux à l'écran et les change en pièces !"],
        "bullet_time" => ["nom" => "Overclock Temporel", "prix" => 5, "rarete" => "Commun", "couleur" => "#a855f7", "desc" => "Ralentit le temps de 50 % pendant 8 s pour esquiver au millimètre."],
        "quantum_magnet" => ["nom" => "Aimant Quantique", "prix" => 6, "rarete" => "Rare", "couleur" => "#ec4899", "desc" => "Aspire toutes les pièces de tout l'écran vers toi pendant 10 s."],
        "coin_rain" => ["nom" => "Pluie de Bitcoins", "prix" => 5, "rarete" => "Commun", "couleur" => "#facc15", "desc" => "Fait apparaître immédiatement une vague de 15 pièces devant toi."],
        "wifi_noclip" => ["nom" => "Noclip Wi-Fi", "prix" => 7, "rarete" => "Rare", "couleur" => "#22d3ee", "desc" => "Traverse les tuyaux ET attire les pièces proches pendant 4.5 s."],
        "laser_beam" => ["nom" => "Laser Désintégrateur", "prix" => 10, "rarete" => "Épique", "couleur" => "#f43f5e", "desc" => "Tire un rayon laser pendant 5 s qui vaporise les racks devant toi."],
        "micro_bird" => ["nom" => "Nano-Oiseau", "prix" => 5, "rarete" => "Commun", "couleur" => "#4ade80", "desc" => "Réduit la taille de ton oiseau de 60 % pendant 10 s (hitbox minuscule)."],
        "auto_pilot" => ["nom" => "Pilote IA ChatGPT", "prix" => 11, "rarete" => "Légendaire", "couleur" => "#10b981", "desc" => "Une IA prend les commandes et franchit les tuyaux automatiquement pendant 7 s."],
        "triple_shield" => ["nom" => "Pare-Feu Triple", "prix" => 8, "rarete" => "Épique", "couleur" => "#3b82f6", "desc" => "Ajoute immédiatement +3 boucliers cumulables pour cette partie."],
        "gold_frenzy" => ["nom" => "Lingots ×3", "prix" => 7, "rarete" => "Rare", "couleur" => "#eab308", "desc" => "Triple la valeur de toutes les pièces récoltées pendant 10 s."],
        "black_hole" => ["nom" => "Trou Noir à Racks", "prix" => 7, "rarete" => "Rare", "couleur" => "#8b5cf6", "desc" => "Élargit massivement l'ouverture des tuyaux pendant 9 s."],
        "ssh_blink" => ["nom" => "Téléportation SSH", "prix" => 6, "rarete" => "Rare", "couleur" => "#06b6d4", "desc" => "Téléporte en sécurité au centre du prochain passage et détruit le rack (+1 score)."],
        "exam_double" => ["nom" => "Double Score BTS", "prix" => 6, "rarete" => "Rare", "couleur" => "#6366f1", "desc" => "Chaque tuyau franchi rapporte +2 points au lieu de +1 pendant 12 s."],
        "rgb_frenzy" => ["nom" => "Clavier RGB", "prix" => 9, "rarete" => "Épique", "couleur" => "#f472b6", "desc" => "Aura RGB : détruit les tuyaux au contact et génère +1 pièce/sec pendant 6 s."],
        "triple_espresso" => ["nom" => "Triple Expresso", "prix" => 8, "rarete" => "Épique", "couleur" => "#d97706", "desc" => "Vitesse x1.85, invincible et aimant puissant pendant 5.5 s."],
        "cryo_freeze" => ["nom" => "Gel Cryogénique", "prix" => 5, "rarete" => "Commun", "couleur" => "#7dd3fc", "desc" => "Fige les tuyaux sur place pendant 3.5 s pour ajuster ta hauteur."],
        "midas_touch" => ["nom" => "Midas Touch", "prix" => 11, "rarete" => "Légendaire", "couleur" => "#fde047", "desc" => "Change les tuyaux en or : les toucher les détruit et donne +5 pièces chacun (7 s)."],
        "moon_gravity" => ["nom" => "Gravité Lunaire", "prix" => 4, "rarete" => "Commun", "couleur" => "#cbd5e1", "desc" => "Réduit la gravité de 65 % pendant 10 s pour planer en douceur."],
        "scout_drone" => ["nom" => "Drone Éclaireur", "prix" => 8, "rarete" => "Épique", "couleur" => "#34d399", "desc" => "Un drone vole devant toi pendant 9 s, ramasse les pièces et détruit 1 tuyau."],
        "zero_day" => ["nom" => "Faille Zero-Day", "prix" => 9, "rarete" => "Épique", "couleur" => "#fb7185", "desc" => "Supprime tous les tuyaux du haut pendant 8 s (ciel grand ouvert !)."],
        "python_bot" => ["nom" => "Script Python", "prix" => 6, "rarete" => "Rare", "couleur" => "#4ade80", "desc" => "Génère une vague sinusoïdale de 20 pièces alignées devant toi."],
        "kevlar_armor" => ["nom" => "Armure Kevlar", "prix" => 7, "rarete" => "Rare", "couleur" => "#94a3b8", "desc" => "Invincibilité totale pendant 5 s + 1 bouclier bonus."],
        "quantum_leap" => ["nom" => "Saut Quantique", "prix" => 5, "rarete" => "Commun", "couleur" => "#c084fc", "desc" => "Te replace au centre de l'écran et transforme le tuyau le plus proche en 6 pièces."],
        "bde_jackpot" => ["nom" => "Jackpot du BDE", "prix" => 7, "rarete" => "Rare", "couleur" => "#facc15", "desc" => "Gagne instantanément entre +12 et +35 pièces bonus dans ta partie !"],
        "winrar_pack" => ["nom" => "Archive WinRAR", "prix" => 7, "rarete" => "Rare", "couleur" => "#a855f7", "desc" => "Réduit ta taille de 45 % ET double tes gains de pièces pendant 8 s."],
        "emp_blast" => ["nom" => "Bombe IEM", "prix" => 9, "rarete" => "Épique", "couleur" => "#38bdf8", "desc" => "Détruit tous les tuyaux visibles ET ralentit les suivants de 40 % pendant 5 s."],
        "matrix_mode" => ["nom" => "Code Matrix 0/1", "prix" => 10, "rarete" => "Épique", "couleur" => "#22c55e", "desc" => "Traverse les tuyaux, ralentit le temps et double le score pendant 6.5 s."],
        "ariane_rocket" => ["nom" => "Fusée Ariane BTS", "prix" => 13, "rarete" => "Légendaire", "couleur" => "#f97316", "desc" => "Vol horizontal stabilisé à vitesse x3 : explose tout sur son passage pendant 4 s !"],
        "mirror_shield" => ["nom" => "Bouclier Miroir", "prix" => 8, "rarete" => "Épique", "couleur" => "#e2e8f0", "desc" => "Pendant 9 s, toucher un tuyau le fait exploser (+4 pièces) sans te blesser."],
        "orbital_magnet" => ["nom" => "Aimant Orbital", "prix" => 8, "rarete" => "Épique", "couleur" => "#fbbf24", "desc" => "Attire toutes les pièces de l'écran ET augmente leur valeur de +50 % (9 s)."],
        "hotfix_patch" => ["nom" => "Patch Correctif", "prix" => 9, "rarete" => "Épique", "couleur" => "#60a5fa", "desc" => "Supprime tous les tuyaux du bas pendant 8 s (passage bas grand ouvert)."],
        "fiber_boost" => ["nom" => "Turbo Fibre 10G", "prix" => 9, "rarete" => "Épique", "couleur" => "#2dd4bf", "desc" => "Vitesse x2.2, traverse tout et fait apparaître 10 pièces devant toi (4.5 s)."],
        "vip_pass" => ["nom" => "Pass VIP Recteur", "prix" => 11, "rarete" => "Légendaire", "couleur" => "#fde047", "desc" => "Gagne instantanément +5 points de score, +10 pièces et détruit les tuyaux."],
        "sudo_rm" => ["nom" => "sudo rm -rf /", "prix" => 15, "rarete" => "CHEAT", "couleur" => "#f43f5e", "desc" => "Supprime TOUS les tuyaux du niveau pendant 7 s et fait pleuvoir 18 pièces !"]
    ];
}

function tirer_shop_aleatoire(array $catalogue, int $nb = 9): array {
    $cles = array_keys($catalogue);
    shuffle($cles);
    $selection = array_slice($cles, 0, $nb);
    $res = [];
    foreach ($selection as $c) {
        $res[] = ["code" => $c, "vendu" => false];
    }
    return $res;
}

function lire_profil_flappy(PDO $pdo, int $id_joueur): array {
    $catalogue = catalogue_items_flappy();
    $req = $pdo->prepare("SELECT * FROM flappy_profil WHERE id_joueur = ?");
    $req->execute([$id_joueur]);
    $p = $req->fetch(PDO::FETCH_ASSOC) ?: [];

    $inventaire = json_decode((string) ($p["inventaire_json"] ?? "[]"), true);
    if (!is_array($inventaire)) $inventaire = [];
    $inventaire = array_values(array_filter($inventaire, fn($c) => isset($catalogue[$c])));
    $inventaire = array_slice($inventaire, 0, 4);

    $shop = json_decode((string) ($p["shop_json"] ?? "null"), true);
    if (!is_array($shop) || count($shop) !== 9) {
        $shop = tirer_shop_aleatoire($catalogue, 9);
        $upd = $pdo->prepare("UPDATE flappy_profil SET shop_json = ? WHERE id_joueur = ?");
        $upd->execute([json_encode($shop), $id_joueur]);
    }

    return [
        "pieces" => (int) ($p["pieces"] ?? 0),
        "meilleur_score" => (int) ($p["meilleur_score"] ?? 0),
        "reroll_cout" => max(2, (int) ($p["shop_reroll_cout"] ?? 2)),
        "upgrades" => [
            "aimant" => (int) ($p["upg_aimant"] ?? 0),
            "bouclier" => (int) ($p["upg_bouclier"] ?? 0),
            "taille" => (int) ($p["upg_taille"] ?? 0),
            "multi" => (int) ($p["upg_multi"] ?? 0),
            "aero" => (int) ($p["upg_aero"] ?? 0)
        ],
        "inventaire" => $inventaire,
        "shop" => $shop
    ];
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $action = $_POST["action"] ?? "";
    $catalogue = catalogue_items_flappy();

    try {
        if ($action === "debut_partie") {
            $req = $pdo->prepare("UPDATE flappy_profil SET shop_reroll_cout = 2 WHERE id_joueur = ?");
            $req->execute([$id_joueur]);

            if (ob_get_length()) ob_clean();
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(["ok" => true, "profil" => lire_profil_flappy($pdo, $id_joueur)]);
            exit;
        }

        if ($action === "sync_pitstop") {
            $score = max(0, min(99999, (int) ($_POST["score"] ?? 0)));
            $piecesBrutes = max(0, min(999999999, (int) ($_POST["pieces"] ?? 0)));

            $req = $pdo->prepare("INSERT INTO flappy_profil (id_joueur, pieces, meilleur_score, shop_reroll_cout)
                                  VALUES (?, ?, ?, 2)
                                  ON DUPLICATE KEY UPDATE
                                      pieces = pieces + VALUES(pieces),
                                      meilleur_score = GREATEST(meilleur_score, VALUES(meilleur_score)),
                                      shop_reroll_cout = 2");
            $req->execute([$id_joueur, $piecesBrutes, $score]);

            if (ob_get_length()) ob_clean();
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(["ok" => true, "profil" => lire_profil_flappy($pdo, $id_joueur)]);
            exit;
        }

        if ($action === "fin_partie") {
            $score = max(0, min(99999, (int) ($_POST["score"] ?? 0)));
            $piecesBrutes = max(0, min(999999999, (int) ($_POST["pieces"] ?? 0)));

            $req = $pdo->prepare("INSERT INTO flappy_profil (id_joueur, pieces, meilleur_score, shop_reroll_cout)
                                  VALUES (?, ?, ?, 2)
                                  ON DUPLICATE KEY UPDATE
                                      pieces = pieces + VALUES(pieces),
                                      meilleur_score = GREATEST(meilleur_score, VALUES(meilleur_score)),
                                      shop_reroll_cout = 2");
            $req->execute([$id_joueur, $piecesBrutes, $score]);

            if ($id_partie && $score > 0) {
                try {
                    $chk = $pdo->query("SELECT 1 FROM minijeu WHERE id_minijeu = 6")->fetchColumn();
                    if ($chk) {
                        $req = $pdo->prepare("INSERT INTO jouer (id_partie, id_minijeu, meilleur_score, dernier_jeu)
                                              VALUES (?, 6, ?, NOW())
                                              ON DUPLICATE KEY UPDATE meilleur_score = GREATEST(meilleur_score, VALUES(meilleur_score)),
                                                                      dernier_jeu = NOW()");
                        $req->execute([$id_partie, $score]);
                    }
                } catch (Throwable $ignored) {}
            }

            if (ob_get_length()) ob_clean();
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(["ok" => true, "profil" => lire_profil_flappy($pdo, $id_joueur)]);
            exit;
        }

        if ($action === "acheter_upgrade") {
            $cle = $_POST["upgrade"] ?? "";
            if (!isset(FLAPPY_UPGRADES[$cle])) {
                throw new RuntimeException("Amélioration inconnue.", 400);
            }
            $def = FLAPPY_UPGRADES[$cle];
            $col = $def["col"];

            $pdo->beginTransaction();
            $req = $pdo->prepare("SELECT pieces, $col AS niv FROM flappy_profil WHERE id_joueur = ? FOR UPDATE");
            $req->execute([$id_joueur]);
            $row = $req->fetch();
            $niv = (int) $row["niv"];
            $pieces = (int) $row["pieces"];

            if ($niv >= $def["max"]) {
                throw new RuntimeException("Niveau maximum déjà atteint !", 400);
            }
            $cout = $def["prix"][$niv];
            if ($pieces < $cout) {
                throw new RuntimeException("Pas assez de pièces Flappy !", 400);
            }

            $req = $pdo->prepare("UPDATE flappy_profil SET pieces = pieces - ?, $col = $col + 1 WHERE id_joueur = ?");
            $req->execute([$cout, $id_joueur]);
            $pdo->commit();

            if (ob_get_length()) ob_clean();
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(["ok" => true, "profil" => lire_profil_flappy($pdo, $id_joueur)]);
            exit;
        }

        if ($action === "acheter_item") {
            $indexShop = (int) ($_POST["index_shop"] ?? -1);
            $pdo->beginTransaction();
            $req = $pdo->prepare("SELECT pieces, inventaire_json, shop_json FROM flappy_profil WHERE id_joueur = ? FOR UPDATE");
            $req->execute([$id_joueur]);
            $row = $req->fetch();

            $pieces = (int) $row["pieces"];
            $inv = json_decode((string) ($row["inventaire_json"] ?? "[]"), true) ?: [];
            $shop = json_decode((string) ($row["shop_json"] ?? "[]"), true) ?: [];

            if (!isset($shop[$indexShop]) || !empty($shop[$indexShop]["vendu"])) {
                throw new RuntimeException("Objet indisponible ou déjà acheté.", 400);
            }
            $code = $shop[$indexShop]["code"] ?? "";
            if (!isset($catalogue[$code])) {
                throw new RuntimeException("Objet invalide.", 400);
            }
            if (count($inv) >= 4) {
                throw new RuntimeException("Tes 4 emplacements d'objets sont pleins !", 400);
            }
            $prix = (int) $catalogue[$code]["prix"];
            if ($pieces < $prix) {
                throw new RuntimeException("Pas assez de pièces (" . $prix . " requises).", 400);
            }

            $pieces -= $prix;
            $inv[] = $code;
            $shop[$indexShop]["vendu"] = true;

            $upd = $pdo->prepare("UPDATE flappy_profil SET pieces = ?, inventaire_json = ?, shop_json = ? WHERE id_joueur = ?");
            $upd->execute([$pieces, json_encode(array_values($inv)), json_encode($shop), $id_joueur]);
            $pdo->commit();

            if (ob_get_length()) ob_clean();
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(["ok" => true, "profil" => lire_profil_flappy($pdo, $id_joueur)]);
            exit;
        }

        if ($action === "reroll_shop") {
            $pdo->beginTransaction();
            $req = $pdo->prepare("SELECT pieces, shop_reroll_cout FROM flappy_profil WHERE id_joueur = ? FOR UPDATE");
            $req->execute([$id_joueur]);
            $row = $req->fetch();
            $pieces = (int) $row["pieces"];
            $cout = max(2, (int) ($row["shop_reroll_cout"] ?? 2));

            if ($pieces < $cout) {
                throw new RuntimeException("Il faut " . $cout . " pièces pour reroll le shop !", 400);
            }
            $nouveauShop = tirer_shop_aleatoire($catalogue, 9);
            $prochainCout = min(1000000000, $cout * 2);
            $upd = $pdo->prepare("UPDATE flappy_profil SET pieces = pieces - ?, shop_json = ?, shop_reroll_cout = ? WHERE id_joueur = ?");
            $upd->execute([$cout, json_encode($nouveauShop), $prochainCout, $id_joueur]);
            $pdo->commit();

            if (ob_get_length()) ob_clean();
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(["ok" => true, "profil" => lire_profil_flappy($pdo, $id_joueur)]);
            exit;
        }

        if ($action === "utiliser_item") {
            $slot = (int) ($_POST["slot"] ?? -1);
            $pdo->beginTransaction();
            $req = $pdo->prepare("SELECT inventaire_json FROM flappy_profil WHERE id_joueur = ? FOR UPDATE");
            $req->execute([$id_joueur]);
            $inv = json_decode((string) ($req->fetchColumn() ?: "[]"), true) ?: [];

            if (!isset($inv[$slot])) {
                throw new RuntimeException("Emplacement vide.", 400);
            }
            array_splice($inv, $slot, 1);
            $upd = $pdo->prepare("UPDATE flappy_profil SET inventaire_json = ? WHERE id_joueur = ?");
            $upd->execute([json_encode(array_values($inv)), $id_joueur]);
            $pdo->commit();

            if (ob_get_length()) ob_clean();
            header("Content-Type: application/json; charset=utf-8");
            echo json_encode(["ok" => true, "profil" => lire_profil_flappy($pdo, $id_joueur)]);
            exit;
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (ob_get_length()) ob_clean();
        http_response_code(400);
        header("Content-Type: application/json; charset=utf-8");
        echo json_encode(["ok" => false, "erreur" => $e->getMessage()]);
        exit;
    }
}

$catalogueItems = catalogue_items_flappy();
$profil = lire_profil_flappy($pdo, $id_joueur);
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Flappy BTS - Édition CRT</title>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Press+Start+2P&display=swap');

        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 12px 14px 28px;
            background: #08090e;
            color: #e2e8f0;
            font-family: 'Press Start 2P', monospace;
            text-align: center;
        }

        .px-ico {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            vertical-align: middle;
            line-height: 1;
            flex-shrink: 0;
        }
        .px-ico svg {
            display: block;
            image-rendering: pixelated;
            image-rendering: crisp-edges;
        }

        /* Barre supérieure */
        .header-crt {
            max-width: 1040px;
            margin: 0 auto 10px;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
        }
        .header-crt a, .btn-crt {
            color: #38bdf8;
            text-decoration: none;
            background: #121724;
            border: 2px solid #2d3748;
            padding: 8px 12px;
            border-radius: 8px;
            font-family: inherit;
            font-size: 0.62rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            transition: border-color 0.15s ease, transform 0.1s ease;
        }
        .header-crt a:hover:not(:disabled), .btn-crt:hover:not(:disabled) {
            border-color: #38bdf8;
            transform: translateY(-1px);
        }
        .btn-crt:disabled { opacity: 0.4; cursor: default; }
        .btn-params { color: #facc15 !important; border-color: #b45309 !important; }
        .btn-shop-hdr { color: #4ade80 !important; border-color: #15803d !important; }
        .titre-flappy {
            color: #4ade80;
            text-shadow: 2px 0 #ef4444, -2px 0 #38bdf8;
            font-size: 0.96rem;
            margin: 0;
            display: inline-flex;
            align-items: center;
            gap: 10px;
        }

        /* Layout centré */
        .layout-arcade {
            max-width: 1040px;
            margin: 0 auto;
            display: flex;
            flex-direction: column;
            gap: 10px;
        }

        /* 4 emplacements d'effets actifs en haut */
        .barre-buffs-haut {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 8px;
            min-height: 44px;
        }
        .buff-case {
            background: #111622;
            border: 2px solid #252f44;
            border-radius: 8px;
            padding: 5px 8px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 4px;
            font-size: 0.54rem;
            color: #475569;
        }
        .buff-case.actif {
            border-color: var(--c-buff, #4ade80);
            color: #f8fafc;
            background: #182236;
            box-shadow: 0 0 12px rgba(74, 222, 128, 0.22);
        }
        .buff-case-bar {
            width: 100%;
            height: 4px;
            background: #090d16;
            border-radius: 3px;
            overflow: hidden;
        }
        .buff-case-fill {
            height: 100%;
            background: var(--c-buff, #4ade80);
            width: 0%;
        }

        /* Boîtier Télévision CRT */
        .tv-boitier {
            background: linear-gradient(155deg, #2a2d3a, #171922);
            padding: 14px 14px 15px;
            border-radius: 26px;
            border: 4px solid #3c4254;
            box-shadow: 0 22px 50px rgba(0, 0, 0, 0.9), inset 0 2px 5px rgba(255,255,255,0.1);
        }
        .tv-ecran-cadre {
            position: relative;
            border-radius: 18px;
            overflow: hidden;
            border: 6px solid #07090e;
            box-shadow: inset 0 0 32px rgba(0, 0, 0, 0.95);
            background: #0b1120;
        }

        /* HUD supérieur du CRT */
        .hud-crt-barre {
            position: relative;
            z-index: 5;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            padding: 8px 14px;
            background: #090e1a;
            border-bottom: 2px solid #1e293b;
            font-size: 0.56rem;
        }
        .palier-bloc {
            display: flex;
            align-items: center;
            gap: 8px;
            color: #94a3b8;
        }
        .jauge-palier {
            width: 130px;
            height: 9px;
            background: #131c31;
            border: 2px solid #334155;
            border-radius: 4px;
            overflow: hidden;
        }
        #jauge-palier-fill {
            height: 100%;
            width: 0%;
            background: linear-gradient(90deg, #38bdf8, #4ade80);
            transition: width 0.2s ease;
        }
        .hud-stats-droite {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .badge-hud {
            background: #121a2e;
            border: 2px solid #334155;
            padding: 4px 10px;
            border-radius: 6px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .badge-hud.or { border-color: #ca8a04; color: #facc15; }
        .badge-hud.cyan { border-color: #0284c7; color: #38bdf8; }

        canvas#ecran-flappy {
            display: block;
            width: 100%;
            height: auto;
            aspect-ratio: 760 / 440;
            image-rendering: pixelated;
            image-rendering: crisp-edges;
            cursor: pointer;
            touch-action: none;
            user-select: none;
        }

        /* =========================================================
           BOUTIQUE CRT INTÉGRÉE (À DROITE DU PIT-STOP PIXEL ART)
           ========================================================= */
        .shop-crt-panel {
            position: absolute;
            top: 44px;
            right: 10px;
            bottom: 10px;
            width: 57%;
            background: rgba(10, 15, 28, 0.96);
            border: 3px solid #facc15;
            border-radius: 12px;
            padding: 9px 11px;
            display: flex;
            flex-direction: column;
            gap: 7px;
            text-align: left;
            z-index: 6;
            box-shadow: -8px 0 28px rgba(0, 0, 0, 0.88);
            opacity: 0;
            transform: translateX(26px);
            pointer-events: none;
            transition: opacity 0.26s ease, transform 0.26s cubic-bezier(0.22, 1, 0.36, 1);
        }
        .shop-crt-panel.ouvert {
            opacity: 1;
            transform: translateX(0);
            pointer-events: auto;
        }

        .shop-crt-head {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 6px;
            padding-bottom: 6px;
            border-bottom: 2px solid #1e293b;
        }
        .shop-onglets {
            display: flex;
            gap: 5px;
        }
        .btn-onglet-shop {
            font-family: inherit;
            font-size: 0.5rem;
            padding: 6px 9px;
            border-radius: 6px;
            background: #141c2e;
            border: 2px solid #2d3a54;
            color: #94a3b8;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .btn-onglet-shop.actif {
            background: #1c2842;
            border-color: #38bdf8;
            color: #38bdf8;
        }
        .shop-btns-droite {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .btn-reroll-crt {
            background: linear-gradient(180deg, #9333ea, #6b21a8);
            border: 2px solid #d8b4fe;
            color: #fff;
            padding: 6px 8px;
            border-radius: 6px;
            font-family: inherit;
            font-size: 0.48rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .btn-reroll-crt:disabled {
            background: #182032;
            border-color: #2d3a54;
            color: #64748b;
            cursor: default;
        }
        .btn-reprendre-crt {
            background: linear-gradient(180deg, #22c55e, #15803d);
            border: 2px solid #86efac;
            color: #052e16;
            padding: 6px 10px;
            border-radius: 6px;
            font-family: inherit;
            font-size: 0.52rem;
            cursor: pointer;
            box-shadow: 0 0 12px rgba(74, 222, 128, 0.35);
        }
        .btn-reprendre-crt:hover {
            filter: brightness(1.1);
        }

        /* Grille 3x3 épurée et aérée */
        .grille-shop-items {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            grid-template-rows: repeat(3, minmax(0, 1fr));
            gap: 6px;
            flex: 1;
            min-height: 0;
        }
        .grille-shop-items.cache {
            display: none;
        }
        .carte-item-shop {
            background: #141c2e;
            border: 2px solid #2b3750;
            border-radius: 8px;
            padding: 6px 7px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: center;
            gap: 4px;
            cursor: pointer;
            transition: border-color 0.12s ease, background 0.12s ease, transform 0.1s ease;
        }
        .carte-item-shop:hover:not(.vendu),
        .carte-item-shop.selectionne:not(.vendu) {
            border-color: var(--c-item, #38bdf8);
            background: #1a253d;
            transform: translateY(-1px);
        }
        .carte-item-shop.vendu {
            opacity: 0.36;
            cursor: default;
        }
        .item-top-row {
            width: 100%;
            display: flex;
            justify-content: space-between;
            align-items: center;
        }
        .item-rarete {
            font-size: 0.4rem;
            padding: 2px 5px;
            border-radius: 4px;
            background: #090e1a;
            color: var(--c-item, #38bdf8);
            border: 1px solid var(--c-item, #38bdf8);
        }
        .item-titre {
            font-size: 0.48rem;
            color: #f8fafc;
            line-height: 1.25;
            text-align: center;
            width: 100%;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .btn-acheter-item {
            width: 100%;
            padding: 5px 4px;
            background: #facc15;
            color: #090d16;
            border: 1px solid #fef08a;
            border-radius: 5px;
            font-family: inherit;
            font-size: 0.48rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 4px;
        }
        .btn-acheter-item:disabled {
            background: #1e293b;
            color: #64748b;
            border-color: #334155;
            cursor: default;
        }

        /* Bandeau Terminal Descriptif en bas du Shop */
        .shop-terminal-info {
            background: #070b14;
            border: 2px solid #26334d;
            border-radius: 7px;
            padding: 7px 9px;
            min-height: 44px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 3px;
        }
        #shop-info-titre {
            font-size: 0.48rem;
            color: #38bdf8;
        }
        #shop-info-desc {
            font-family: system-ui, -apple-system, sans-serif;
            font-size: 0.76rem;
            color: #cbd5e1;
            line-height: 1.25;
        }

        /* Onglet Upgrades (5 lignes propres sans scrollbar) */
        .liste-upg-crt {
            display: none;
            flex-direction: column;
            justify-content: space-between;
            gap: 5px;
            flex: 1;
            min-height: 0;
        }
        .liste-upg-crt.actif {
            display: flex;
        }
        .upg-carte {
            background: #141c2e;
            border: 2px solid #2b3750;
            border-radius: 8px;
            padding: 5px 8px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
        }
        .upg-gauche {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 0;
        }
        .upg-sprite-box {
            width: 30px;
            height: 30px;
            border-radius: 6px;
            background: #090e1a;
            border: 2px solid #26334d;
            display: flex;
            align-items: center;
            justify-content: center;
            flex-shrink: 0;
        }
        .upg-infos h3 {
            margin: 0 0 4px;
            font-size: 0.5rem;
            color: #f8fafc;
        }
        .pips { display: flex; gap: 4px; }
        .pip {
            width: 14px;
            height: 5px;
            background: #090e1a;
            border: 1px solid #475569;
        }
        .pip.actif {
            background: #4ade80;
            border-color: #86efac;
            box-shadow: 0 0 5px #4ade80;
        }
        .btn-buy-upg {
            flex-shrink: 0;
            padding: 6px 9px;
            background: #4ade80;
            color: #052e16;
            border: 2px solid #86efac;
            border-radius: 6px;
            font-family: inherit;
            font-size: 0.5rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 4px;
        }
        .btn-buy-upg:disabled {
            background: #1e293b;
            color: #64748b;
            border-color: #334155;
            cursor: default;
        }

        /* Scanlines CRT sur le canvas uniquement */
        .crt-overlay {
            position: absolute;
            inset: 0;
            pointer-events: none;
            background:
                linear-gradient(rgba(18, 16, 16, 0) 50%, rgba(0, 0, 0, 0.28) 50%),
                radial-gradient(circle at center, transparent 64%, rgba(0, 0, 0, 0.52) 100%);
            background-size: 100% 4px, 100% 100%;
            box-shadow: inset 0 0 22px rgba(56, 189, 248, 0.14);
            z-index: 4;
        }
        .crt-overlay.off { display: none; }

        .tv-bas {
            margin-top: 10px;
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
            padding: 0 8px;
            font-size: 0.54rem;
            color: #94a3b8;
        }
        .led-tv {
            display: inline-block;
            width: 9px;
            height: 9px;
            border-radius: 50%;
            background: #22c55e;
            box-shadow: 0 0 10px #22c55e;
            margin-right: 6px;
        }

        /* 4 emplacements d'objets sous la télé */
        .dock-items-bas {
            display: grid;
            grid-template-columns: repeat(4, 1fr);
            gap: 10px;
        }
        .slot-item {
            position: relative;
            background: #121724;
            border: 3px solid #2d3748;
            border-radius: 12px;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            padding: 11px 10px;
            min-height: 58px;
            cursor: pointer;
            color: #f8fafc;
            font-family: inherit;
            transition: transform 0.12s ease, border-color 0.15s ease, box-shadow 0.15s ease;
        }
        .slot-item:hover:not(.vide) {
            transform: translateY(-2px);
            border-color: var(--c-slot, #facc15);
            box-shadow: 0 0 16px rgba(250, 204, 21, 0.3);
        }
        .slot-item.vide {
            opacity: 0.45;
            cursor: default;
            border-style: dashed;
        }
        .slot-touche {
            position: absolute;
            top: 4px;
            left: 5px;
            background: #090d16;
            border: 1px solid #475569;
            color: #38bdf8;
            font-size: 0.5rem;
            padding: 2px 5px;
            border-radius: 4px;
        }
        .slot-nom {
            font-size: 0.52rem;
            line-height: 1.3;
            text-align: left;
        }

        /* Fenêtre Paramètres & Touches */
        dialog#modal-params {
            width: min(520px, 94vw);
            background: #121724;
            color: #f8fafc;
            border: 3px solid #38bdf8;
            border-radius: 16px;
            padding: 18px;
            font-family: 'Press Start 2P', monospace;
            text-align: left;
        }
        dialog#modal-params::backdrop { background: rgba(0, 0, 0, 0.82); }
        .param-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding-bottom: 12px;
            margin-bottom: 14px;
            border-bottom: 2px solid #2e3a52;
            font-size: 0.74rem;
            color: #38bdf8;
        }
        .param-ligne {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            background: #192133;
            border: 1px solid #334155;
            padding: 10px 12px;
            border-radius: 10px;
            margin-bottom: 10px;
            font-size: 0.6rem;
        }
        .kbd-badge {
            background: #090d16;
            border: 1px solid #facc15;
            color: #facc15;
            padding: 5px 9px;
            border-radius: 6px;
            font-size: 0.6rem;
        }
        .btn-bind {
            background: #38bdf8;
            color: #082f49;
            border: none;
            padding: 7px 10px;
            border-radius: 6px;
            font-family: inherit;
            font-size: 0.56rem;
            cursor: pointer;
        }
        .btn-bind.ecoute {
            background: #facc15;
            color: #090d16;
        }

        @media (max-width: 820px) {
            .shop-crt-panel {
                position: static;
                width: 100%;
                border-radius: 0;
                border-left: none;
                border-right: none;
                transform: none;
            }
            .shop-crt-panel:not(.ouvert) { display: none; }
            .dock-items-bas, .barre-buffs-haut { grid-template-columns: repeat(2, 1fr); }
        }
    </style>
</head>
<body>
    <div class="header-crt">
        <a href="index.php">← RETOUR BTS</a>
        <h1 class="titre-flappy"><span data-px="bird" data-px-size="26"></span> FLAPPY BTS · CRT EDITION</h1>
        <div style="display:flex; gap:8px; flex-wrap:wrap;">
            <button type="button" class="btn-crt btn-shop-hdr" id="btn-ouvrir-shop">🛒 SHOP</button>
            <button type="button" class="btn-crt btn-params" id="ouvrir-params"><span data-px="gear" data-px-size="15"></span> TOUCHES</button>
            <button type="button" class="btn-crt" id="toggle-crt"><span data-px="tv" data-px-size="15"></span> <span id="lbl-crt-btn">CRT : ON</span></button>
        </div>
    </div>

    <div class="layout-arcade">
        <!-- 4 emplacements de buffs actifs au-dessus de l'écran -->
        <div class="barre-buffs-haut" id="barre-buffs-haut">
            <div class="buff-case"><span>-</span></div>
            <div class="buff-case"><span>-</span></div>
            <div class="buff-case"><span>-</span></div>
            <div class="buff-case"><span>-</span></div>
        </div>

        <!-- Téléviseur CRT centré -->
        <div class="tv-boitier">
            <div class="tv-ecran-cadre">
                <div class="hud-crt-barre">
                    <div class="palier-bloc">
                        <span>PROCHAIN SHOP : <strong id="hud-palier" style="color:#38bdf8;">30 PTS</strong></span>
                        <div class="jauge-palier"><div id="jauge-palier-fill"></div></div>
                    </div>
                    <div class="hud-stats-droite">
                        <span class="badge-hud or"><span data-px="coin" data-px-size="15"></span> <span id="nb-pieces">0</span></span>
                        <span class="badge-hud cyan">RECORD : <span id="best-score">0</span></span>
                    </div>
                </div>

                <canvas id="ecran-flappy" width="760" height="440"></canvas>

                <!-- Boutique intégrée à droite de l'écran pendant le Pit-Stop -->
                <div class="shop-crt-panel" id="shop-crt-panel">
                    <div class="shop-crt-head">
                        <div class="shop-onglets">
                            <button type="button" class="btn-onglet-shop actif" id="tab-objets">🎁 OBJETS (9)</button>
                            <button type="button" class="btn-onglet-shop" id="tab-upgrades"><span data-px="gear" data-px-size="13"></span> UPGRADES (5)</button>
                        </div>
                        <div class="shop-btns-droite">
                            <button type="button" class="btn-reroll-crt" id="btn-reroll">
                                <span data-px="dice" data-px-size="14"></span> (<span data-px="coin" data-px-size="12"></span><span id="prix-reroll"><?= (int) $profil["reroll_cout"] ?></span>)
                            </button>
                            <button type="button" class="btn-reprendre-crt" id="btn-reprendre">▶ JOUER</button>
                        </div>
                    </div>

                    <div class="grille-shop-items" id="grille-shop-items"></div>

                    <div class="liste-upg-crt" id="liste-upg-crt">
                        <?php foreach (FLAPPY_UPGRADES as $cle => $u): ?>
                        <div class="upg-carte" data-cle="<?= htmlspecialchars($cle) ?>" data-nom="<?= htmlspecialchars($u["nom"]) ?>" data-desc="<?= htmlspecialchars($u["desc"]) ?>">
                            <div class="upg-gauche">
                                <div class="upg-sprite-box" data-px="upg_<?= htmlspecialchars($cle) ?>" data-px-size="22"></div>
                                <div class="upg-infos">
                                    <h3><?= htmlspecialchars($u["nom"]) ?></h3>
                                    <div class="pips">
                                        <?php for ($i = 0; $i < $u["max"]; $i++): ?>
                                            <span class="pip"></span>
                                        <?php endfor; ?>
                                    </div>
                                </div>
                            </div>
                            <button type="button" class="btn-buy-upg">...</button>
                        </div>
                        <?php endforeach; ?>
                    </div>

                    <div class="shop-terminal-info">
                        <div id="shop-info-titre">&gt; PIT-STOP BTS</div>
                        <div id="shop-info-desc">Survole un objet ou une amélioration pour voir son effet détaillé.</div>
                    </div>
                </div>

                <div class="crt-overlay" id="crt-overlay"></div>
            </div>
            <div class="tv-bas">
                <span><span class="led-tv"></span>TRINITRON BTS-98</span>
                <span>SAUT : ESPACE / CLIC · PAUSE TRANSAT AVANT VOL &amp; TOUS LES 30 PTS</span>
            </div>
        </div>

        <!-- 4 emplacements d'objets sous la télé -->
        <div class="dock-items-bas" id="dock-items-bas"></div>
    </div>

    <!-- Modal Paramètres & Attribution des touches -->
    <dialog id="modal-params">
        <div class="param-head">
            <span style="display:inline-flex; align-items:center; gap:8px;"><span data-px="gear" data-px-size="18"></span> PARAMÈTRES &amp; TOUCHES</span>
            <button type="button" class="btn-crt" id="fermer-params">✕</button>
        </div>
        <p style="font-family:sans-serif; font-size:0.85rem; color:#94a3b8; margin-top:0;">
            Configure les 4 touches pour activer tes objets pendant le vol (ou clique sur les cases sous l'écran).
        </p>
        <div id="liste-binds"></div>
        <div class="param-ligne" style="margin-top:14px;">
            <span style="display:inline-flex; align-items:center; gap:8px;"><span data-px="tv" data-px-size="18"></span> Filtre Télé CRT</span>
            <button type="button" class="btn-bind" id="param-toggle-crt">ACTIF</button>
        </div>
        <div style="text-align:right; margin-top:12px;">
            <button type="button" class="btn-crt" id="reset-binds">↺ Touches par défaut (1, 2, 3, 4)</button>
        </div>
    </dialog>

    <script>
        const CONFIG_UPG = <?= json_encode(FLAPPY_UPGRADES, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const CATALOGUE_ITEMS = <?= json_encode($catalogueItems, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const VIP_BONUS = <?= json_encode($vip, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        let profil = <?= json_encode($profil, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

        // =========================================================
        // MOTEUR DE SPRITES PIXEL ART 12x12 (46 ICÔNES UNIQUES)
        // =========================================================
        const PX_PALETTE = {
            '.': null, 'k': '#090d16', 'w': '#f8fafc', 's': '#cbd5e1',
            'g': '#64748b', 'd': '#334155', 'y': '#facc15', 'n': '#fef08a',
            'o': '#f97316', 'r': '#ef4444', 'p': '#f472b6', 'v': '#a855f7',
            'b': '#3b82f6', 'c': '#38bdf8', 't': '#2dd4bf', 'e': '#22c55e',
            'l': '#86efac', 'm': '#b45309'
        };

        const PX_SPRITES = {
            coin: "....kkkk..../..kkyyyykk../.kyynnnnyyk./.kynnyyynyk./kynyyyyyynyk/kynyyyyyynyk/kynyyyyyynyk/kynyyyyyynyk/.kynnyyynyk./.kyynnnnyyk./..kkyyyykk../....kkkk....",
            dice: "..kkkkkkkk../.kwwwwwwwwk./kwkkwwwwkkwk/kwkkwwwwkkwk/kwwwwkkwwwwk/kwwwwkkwwwwk/kwkkwwwwkkwk/kwkkwwwwkkwk/.kwwwwwwwwk./..kkkkkkkk../............/............",
            gear: "....k..k..../..kkkkkkkk../.kssssssssk./ksskkkkkkssk/.ksk....ksk./kssk....kssk/.ksk....ksk./ksskkkkkkssk/.kssssssssk./..kkkkkkkk../....k..k..../............",
            tv: "..k......k../...k....k.../.kkkkkkkkkk./kddddddddddk/kdccccccccdk/kdcwwwwcccdk/kdccccccccdk/kdccccccccdk/kddddddddddk/.kkkkkkkkkk./..kk....kk../............",
            bird: ".....kk...../....krrk..../..kkkkkkkk../.kcccccccck./kcccckkcccyk/kwwwcccccyyk/kcccccccckk./.kbbbbbbbbk./..kkkkkkkk../...k....k.../............/............",
            upg_aimant: ".kkk....kkk./.ksk....ksk./.ksk....ksk./.krk....krk./.krk....krk./.krk....krk./.krkk..kkrk./.krrkkkkrrk./..krrrrrrk../...kkkkkk.../............/............",
            upg_bouclier: "..kkkkkkkk../.kbbbbbbbbk./kbccccccccbk/kbcwwwwwwcbk/kbcwbbbbwcbk/kbcwbbbbwcbk/kbcwbbbbwcbk/.kbcwwwwcbk./..kbccccbk../...kbbbbk.../....kbbk..../.....kk.....",
            upg_taille: ".kk......kk./kcck....kcck/.kcck..kcck./..kkkkkkkk../..kggggggk../..kgyyyygk../..kggggggk../..kkkkkkkk../.kcck..kcck./kcck....kcck/.kk......kk./............",
            upg_multi: "....kkkk..../..kkyyyykk../.kyynnnnyyk./kynyyccyynyk/kynyccccynyk/kynyccccynyk/kynyyccyynyk/.kyynnnnyyk./..kkyyyykk../....kkkk..../............/............",
            upg_aero: "..kkkkkkkk../.kddddddddk./kddceeeecddk/kddceeeecddk/kddceeeecddk/kddceeeecddk/.kddddddddk./..kkkkkkkk../...kc..ck.../..kc....kc../............/............",
            ghost_walk: "....kkkk..../..kkwwwwkk../.kwwwwwwwwk./.kwwkkwwkkw./kwwwkkwwkkwk/kwwwwwwwwwwk/kwwwwccwwwwk/kwwwwwwwwwwk/kwwwwwwwwwwk/kwwkwwwwkwwk/kwk.kwwk.kwk/k....kk....k",
            god_dash: "........kk../......kkoyk./....kkoynyyk/...koyynnyyk/..koyynnyyk./.koyynnyyk../koyynnyyk.../koyynyyk..../koyyyyk...../.kooyk....../..kkk......./............",
            ddos_ram: "..k......k../.kok.kk.kok./..koyyyyok../.koynnnnoyk./koynnwwnnoyk/.koynwwnyok./koynnwwnnoyk/.koynnnnoyk./..koyyyyok../.kok.kk.kok./..k......k../............",
            bullet_time: "..kkkkkkkk../..kssssssk../...kcccck.../....kcck..../.....kk...../.....kk...../....kcck..../...kyyyyk.../.kyyyyyyk../..kssssssk../..kkkkkkkk../............",
            quantum_magnet: ".kkk....kkk./.ksk....ksk./.kpk....kpk./.kpk....kpk./.kpk....kpk./.kpkk..kkpk./.kppkkkkppk./..kppppppk../...kkkkkk.../....c..c..../...c....c.../............",
            coin_rain: "..kkkk....../.kyyyyk.kkkk/.kynnykkyyyk/..kkkk.kynnk/....kkkkkkk./...kyyyyk.../...kynnyk.../.kkkkkkk..../kyyyyk.kkkk./kynnykkyyyyk/.kkkk.kynnyk/.......kkkk.",
            wifi_noclip: "............/..kkkkkkkk../.kcccccccck./kcckkkkkkcck/kk.kcccck.kk/..kcckkcck../..kk.kk.kk../....kcck..../....kcck..../.....kk...../............/............",
            laser_beam: "............/..kkkkkk..../.ksssssskk../kssrrrrsskk./ksssssssskkk/.kkkkddkk.../...kddk...../..kddk....../..kkk......./............/............/............",
            micro_bird: ".....kkk..../....ksssk.../....ksssk.../.....ksk..../...kkssskk../..kss...ksk./..ksk...ksk./..ksskkkksk./...ksssssk../..kdddddk.../.kdddddddk../.kkkkkkkkk..",
            auto_pilot: ".....kk...../.....kk...../..kkkkkkkk../.kssssssssk./.ksllssllsk./.ksllssllsk./.kssssssssk./.kssddddssk./.kssssssssk./..kkkkkkkk../....kddk..../...kkkkkk...",
            triple_shield: "..kkkkkkkk../.kbbbbbbbbk./kbccccccccbk/kbcwwwwwwcbk/kbcwbbbbwcbk/kbcwbbbbwcbk/kbcwbbbbwcbk/.kbcwwwwcbk./..kbccccbk../...kbbbbk.../....kbbk..../.....kk.....",
            gold_frenzy: "............/....kkkk..../...knyyyk.../.knyyyyyk../..kkkkkkkk../..kkkk.kkkk./.knyyyknyyyk/knyyyyyyyyyk/kkkkkkkkkkkk/............/............/............",
            black_hole: "...kkkkkk.../..kvvvvvvk../.kvppkkppvk./kvpkkkkkkpvk/kvpkkkkkkpvk/kvpkkkkkkpvk/kvpkkkkkkpvk/.kvppkkppvk./..kvvvvvvk../...kkkkkk.../............/............",
            ssh_blink: ".....kkkk.../....kccck.../....kccck.../.kcccck..../.kcccccck.../.kkkkkkkk.../....kccck.../....kccck.../..kccck...../.kccck....../.kkkk......./............",
            exam_double: ".....kk...../...kkddkk.../.kkddddddkk./kddddddddddk/.kkddddddkk./...kddddk..y/...kddddk..y/...kkkkkk.yy/............/............/............/............",
            rgb_frenzy: "............/.kkkkkkkkkk./kddddddddddk/kdrkgykcbkpk/kddddddddddk/kdvktkoykewk/kddddddddddk/kddwwwwwwddk/.kkkkkkkkkk./............/............/............",
            triple_espresso: "...k....k.../.k......k../...k....k.../.kkkkkkkkk../.kmmmmmmmk../.kmmmmmmmkkk/.kwwwwwwwk.k/.kwwwwwwwkkk/.kwwwwwwwk../..kwwwwwk.../...kkkkk..../............",
            cryo_freeze: ".....kk...../..k..kk..k../.kckkkkkkck./..kcccccck../kkkkcccckkkk/..kcccccck../.kckkkkkkck./..k..kk..k../.....kk...../............/............/............",
            midas_touch: "............/.k...kk...k./kyk.kyyk.kyk/kyykkyyykyyk/kyyyyyyyyyyk/kyyryyyyryyk/kyyyyyyyyyyk/kyyyyyyyyyyk/.kkkkkkkkkk./............/............/............",
            moon_gravity: "...kkkkk..../..knyyyyk.../.knyyykk..../.knyyk....../knyyk......./knyyk......./knyyk......./.knyyk....../.knyyykk..../..knyyyyk.../...kkkkk..../............",
            scout_drone: "....kkkk..../...kcccck.../..kcccccck../.kkkkkkkkkk./kssssssssssk/kssyssyssysk/.kkkkkkkkkk./..k..kk..k../............/............/............/............",
            zero_day: "..k......k../...k....k.../..kkkkkkkk../.kkvvkkvvkk./kvvvvvvvvvvk/kvkvvvvvvkvk/kvk.kkkk.kvk/...kk..kk.../............/............/............/............",
            python_bot: "...kkkkkk.../..keeeeeek../..kewkeeek../..keeeeeek../...kkkkk..../.....keeeek./....keeeeeek/....keeek.../.....keeeek./....keeeeeek/.....kkkkkk./............",
            kevlar_armor: ".kkk....kkk./ksssk..ksssk/ksssskkssssk/kssssssssssk/kssccccccssk/kssccccccssk/.kssssssssk./.kssssssssk./..kssssssk../...kkkkkk.../............/............",
            quantum_leap: "..kkkkkkkk../.kvvvvvvvvk./kvkkkkkkkkvk/kvkvvvvvvkvk/kvkvkkkkvkvk/kvkvkvvkvkvk/kvkvkkkkvkvk/kvkvvvvvvkvk/kvkkkkkkkkvk/.kvvvvvvvvk./..kkkkkkkk../............",
            bde_jackpot: "..kkkkkkkk../.krrrrrrrrk./krrrrrrrrrrk/krwwwwwwwwrk/krwryryrywrk/krwwwwwwwwrk/krrrrrrrrrrk/krrkyyyykrrk/krrrrrrrrrrk/.kkkkkkkkkk./............/............",
            winrar_pack: "..kkkkkkkk../.kvvvvvvvvk./.kkkkkkkkkk./.kbbbbbbbbk./.kkkkkkkkkk./.keeeeeeeeek/.kkkkkkkkkk./....kyyk..../....kyyk..../....kkkk..../............/............",
            emp_blast: "....kkkk..../...kddddk.../..kkkkkkkk../..kcccccck../..kcccccck../..kcnnncck../..kccnncck../..kcccccck../..kcccccck../..kkkkkkkk../............/............",
            matrix_mode: ".kkkkkkkkkk./kddddddddddk/kdlekeleleek/kdkekdkekdek/kdlekeleleek/kdkekdkekdek/kdlekeleleek/kddddddddddk/.kkkkkkkkkk./....kddk..../...kkkkkk.../............",
            ariane_rocket: ".....kk...../....krrk..../...krrrrk.../...kwwwwk.../..kwwccwwk../..kwwwwwwk../.kkwwwwwwkk./krrkwwwwkrrk/krrkkkkkkrrk/....koook.../.....ook..../......o.....",
            mirror_shield: ".....kk...../....kcck..../...kcwwck.../..kcwwwwck../.kcwwccwwck./kcwwccccwwck/.kcwwccwwck./..kcwwwwck../...kcwwck.../....kcck..../.....kk...../............",
            orbital_magnet: "....kkkk..../...kyyyyk.../..kyyyyyyk../.kccyyyycck./kcckyyyykkcc/kcckyyyykkcc/.kccyyyycck./..kyyyyyyk../...kyyyyk.../....kkkk..../............/............",
            hotfix_patch: "............/..kkkkkkkk../.kbbbbbbbbk./kbbwwwwwwbbk/kbbwddddwbbk/kbbwwwwwwbbk/.kbbbbbbbbk./..kkkkkkkk../............/............/............/............",
            fiber_boost: ".....kkkk.../....kttttk../...kttttk.../..ktttttk.../.ktttttttk../.kkkkkkkk.../....kyyyk.../...kyyyk..../..kyyyk...../.kyyyk....../.kkkk......./............",
            vip_pass: "............/.kkkkkkkkkk./kyyyyyyyyyyk/kynnyyyynnyk/kyyynyynyyyk/kynnyyyynnyk/kyyyyyyyyyyk/.kkkkkkkkkk./............/............/............/............",
            sudo_rm: "...kkkkkk.../..kwwwwwwk../.kwwwwwwwwk./.kwkkwwkkwk./.kwkkwwkkwk./.kwwwwwwwwk./..kwwkkwwk../...kwwwwk.../...kwkwkwk.../...kkkkkkk.../............/............"
        };

        const cacheSvgPixel = {};
        function pixelIcon(code, taille = 24) {
            const cleCache = code + "_" + taille;
            if (cacheSvgPixel[cleCache]) return cacheSvgPixel[cleCache];
            const lignes = (PX_SPRITES[code] || PX_SPRITES.coin).split("/");
            let rects = "";
            for (let y = 0; y < 12; y++) {
                const ligne = lignes[y] || "";
                let x = 0;
                while (x < 12) {
                    const ch = ligne[x] || ".";
                    const couleur = PX_PALETTE[ch];
                    if (!couleur) { x++; continue; }
                    let w = 1;
                    while (x + w < 12 && (ligne[x + w] || ".") === ch) w++;
                    rects += `<rect x="${x}" y="${y}" width="${w}" height="1" fill="${couleur}"/>`;
                    x += w;
                }
            }
            const html = `<span class="px-ico" style="width:${taille}px;height:${taille}px;"><svg viewBox="0 0 12 12" width="${taille}" height="${taille}" shape-rendering="crispEdges">${rects}</svg></span>`;
            cacheSvgPixel[cleCache] = html;
            return html;
        }

        function hydraterIconesStatiques() {
            document.querySelectorAll("[data-px]").forEach(el => {
                el.innerHTML = pixelIcon(el.dataset.px, Number(el.dataset.pxSize) || 20);
            });
        }
        hydraterIconesStatiques();

        // ---------- Gestion des touches personnalisables ----------
        const CLE_BINDS = "bts_flappy_binds_" + <?= json_encode($_SESSION["pseudo"] ?? "", JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
        const BINDS_DEFAUT = ["Digit1", "Digit2", "Digit3", "Digit4"];
        let touchesSlots = (() => {
            try {
                const s = JSON.parse(localStorage.getItem(CLE_BINDS) || "null");
                if (Array.isArray(s) && s.length === 4) return s;
            } catch (e) {}
            return [...BINDS_DEFAUT];
        })();
        let slotEnEcoute = -1;

        function nomToucheCourt(code) {
            if (!code) return "-";
            if (code.startsWith("Digit")) return code.slice(5);
            if (code.startsWith("Numpad")) return "Num" + code.slice(6);
            if (code.startsWith("Key")) return code.slice(3);
            if (code === "ShiftLeft" || code === "ShiftRight") return "Shift";
            if (code === "ControlLeft" || code === "ControlRight") return "Ctrl";
            return code;
        }

        // ---------- Synthétiseur audio 8-bit ----------
        const Audio8Bit = (() => {
            let ctx = null;
            function beep(freq, duree, type = "square", gliss = 0) {
                try {
                    if (!ctx) ctx = new (window.AudioContext || window.webkitAudioContext)();
                    if (ctx.state === "suspended") ctx.resume();
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = type;
                    osc.frequency.setValueAtTime(freq, ctx.currentTime);
                    if (gliss !== 0) {
                        osc.frequency.exponentialRampToValueAtTime(Math.max(40, freq + gliss), ctx.currentTime + duree);
                    }
                    gain.gain.setValueAtTime(0.075, ctx.currentTime);
                    gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + duree);
                    osc.connect(gain);
                    gain.connect(ctx.destination);
                    osc.start();
                    osc.stop(ctx.currentTime + duree);
                } catch (e) {}
            }
            return {
                saut: () => beep(340, 0.11, "square", 220),
                piece: () => { beep(987, 0.06, "square"); setTimeout(() => beep(1318, 0.11, "square"), 60); },
                point: () => beep(523, 0.08, "triangle", 150),
                bouclier: () => beep(220, 0.24, "sawtooth", -120),
                crash: () => beep(150, 0.36, "sawtooth", -110),
                item: () => { beep(523, 0.06, "square"); setTimeout(() => beep(784, 0.08, "square"), 55); setTimeout(() => beep(1046, 0.13, "square"), 110); },
                boom: () => beep(110, 0.2, "sawtooth", -70),
                achat: () => { beep(440, 0.07, "square"); setTimeout(() => beep(660, 0.07, "square"), 75); setTimeout(() => beep(880, 0.13, "square"), 150); },
                pitstop: () => { beep(523, 0.07, "square"); setTimeout(() => beep(659, 0.07, "square"), 75); setTimeout(() => beep(784, 0.07, "square"), 150); setTimeout(() => beep(1046, 0.18, "square"), 225); }
            };
        })();

        // =========================================================
        // ÉTAT DU JEU, TRANSITIONS PIT-STOP & SCÈNE PIXEL ART 16-BIT
        // =========================================================
        const canvas = document.getElementById("ecran-flappy");
        const ctx = canvas.getContext("2d");
        ctx.imageSmoothingEnabled = false;

        const W = 760;
        const H = 440;
        const SOL_H = 52;

        const shopPanel = document.getElementById("shop-crt-panel");
        const btnOuvrirShopHdr = document.getElementById("btn-ouvrir-shop");
        const btnReprendreCrt = document.getElementById("btn-reprendre");
        const infoTitre = document.getElementById("shop-info-titre");
        const infoDesc = document.getElementById("shop-info-desc");

        // États possibles : "ATTENTE" | "APPROCHE_SHOP" | "SHOP" | "DECOLLAGE" | "JEU" | "PERDU"
        let etatJeu = "ATTENTE";
        let shopDepuisVol = false;
        let shopIndexSelectionne = 0;
        let rerollEnCours = false;

        let oiseau = { x: 165, y: 195, vy: 0, angle: 0 };
        let tuyaux = [];
        let piecesJeu = [];
        let particules = [];
        let annoncesFlottantes = [];
        let score = 0;
        let prochainPalierShop = 30;
        let piecesRun = 0;
        let piecesDejaSync = 0;
        let boucliersRestants = 0;
        let invulnTimer = 0;
        let scrollX = 0;
        let spawnTimer = 0;
        let dernierFrame = performance.now();

        let buffsActifs = {};
        let rgbTickTimer = 0;
        let droneActif = false;

        let transPitstop = {
            timer: 0,
            duree: 1.55,
            terrasseOffsetX: 0,
            startBirdX: 165,
            startBirdY: 195,
            repriseVal: 3,
            repriseTick: 0.65
        };

        let pitstopAnim = {
            bulle: "BIENVENUE !",
            bulleTimer: 160,
            vendeurWave: 55,
            hearts: []
        };

        let boutonsCanvas = [];
        let curseurCanvas = { x: W / 2, y: H / 2, actif: false };

        function setTerminalInfo(titre, desc, couleur = "#38bdf8") {
            infoTitre.style.color = couleur;
            infoTitre.textContent = "> " + titre;
            infoDesc.textContent = desc;
        }

        function majHudPalier() {
            const piecesRestantesRun = Math.max(0, Math.floor(piecesRun) - piecesDejaSync);
            document.getElementById("nb-pieces").textContent = (profil.pieces + piecesRestantesRun).toLocaleString("fr-FR");
            document.getElementById("best-score").textContent = Math.max(profil.meilleur_score, score);
            document.getElementById("hud-palier").textContent = prochainPalierShop + " PTS";
            const reste = score % 30;
            document.getElementById("jauge-palier-fill").style.width = Math.round((reste / 30) * 100) + "%";
            btnOuvrirShopHdr.disabled = (etatJeu !== "ATTENTE" && etatJeu !== "PERDU");
        }

        // ---------- Rendu de la boutique & des 4 slots ----------
        function majInterfaceComplete() {
            majHudPalier();
            const coutReroll = Math.max(2, Number(profil.reroll_cout || 2));
            const lblPrixReroll = document.getElementById("prix-reroll");
            if (lblPrixReroll) {
                lblPrixReroll.textContent = coutReroll.toLocaleString("fr-FR");
            }
            document.getElementById("btn-reroll").disabled = rerollEnCours || profil.pieces < coutReroll;

            // 1. Les 4 slots sous la télé
            const dock = document.getElementById("dock-items-bas");
            let dockHtml = "";
            for (let i = 0; i < 4; i++) {
                const code = profil.inventaire[i];
                const touche = nomToucheCourt(touchesSlots[i]);
                if (code && CATALOGUE_ITEMS[code]) {
                    const it = CATALOGUE_ITEMS[code];
                    dockHtml += `
                        <button type="button" class="slot-item" data-slot="${i}" style="--c-slot:${it.couleur};" title="${it.nom} : ${it.desc}">
                            <span class="slot-touche">${touche}</span>
                            ${pixelIcon(code, 28)}
                            <span class="slot-nom">${it.nom}</span>
                        </button>
                    `;
                } else {
                    dockHtml += `
                        <div class="slot-item vide" title="Emplacement libre (Touche ${touche})">
                            <span class="slot-touche">${touche}</span>
                            <span style="font-size:0.95rem; color:#64748b;">+</span>
                            <span class="slot-nom">VIDE</span>
                        </div>
                    `;
                }
            }
            dock.innerHTML = dockHtml;
            dock.querySelectorAll("button.slot-item").forEach(btn => {
                btn.addEventListener("click", () => utiliserItemSlot(Number(btn.dataset.slot)));
            });

            // 2. Grille 3x3 du shop aléatoire
            const grilleShop = document.getElementById("grille-shop-items");
            const invPlein = profil.inventaire.length >= 4;
            grilleShop.innerHTML = profil.shop.map((entry, idx) => {
                const it = CATALOGUE_ITEMS[entry.code];
                if (!it) return "";
                const vendu = Boolean(entry.vendu);
                const tropCher = profil.pieces < it.prix;
                const disabled = vendu || tropCher || invPlein;
                const contenuBtn = vendu
                    ? "ACHETÉ"
                    : (invPlein ? "SAC PLEIN" : `${pixelIcon("coin", 12)} ${it.prix}`);
                return `
                    <div class="carte-item-shop ${vendu ? "vendu" : ""} ${idx === shopIndexSelectionne ? "selectionne" : ""}" data-idx="${idx}" style="--c-item:${it.couleur};">
                        <div class="item-top-row">
                            <span class="item-rarete">${it.rarete}</span>
                        </div>
                        <div>${pixelIcon(entry.code, 26)}</div>
                        <div class="item-titre">${it.nom}</div>
                        <button type="button" class="btn-acheter-item" data-idx="${idx}" ${disabled ? "disabled" : ""}>${contenuBtn}</button>
                    </div>
                `;
            }).join("");

            const entrySel = profil.shop[shopIndexSelectionne] || profil.shop[0];
            if (entrySel && CATALOGUE_ITEMS[entrySel.code]) {
                const itSel = CATALOGUE_ITEMS[entrySel.code];
                setTerminalInfo(`${itSel.nom} (${itSel.rarete})`, itSel.desc, itSel.couleur);
            }

            grilleShop.querySelectorAll(".carte-item-shop").forEach(carte => {
                carte.addEventListener("mouseenter", () => {
                    const idx = Number(carte.dataset.idx);
                    shopIndexSelectionne = idx;
                    grilleShop.querySelectorAll(".carte-item-shop").forEach(c => c.classList.toggle("selectionne", Number(c.dataset.idx) === idx));
                    const entry = profil.shop[idx];
                    if (entry && CATALOGUE_ITEMS[entry.code]) {
                        const it = CATALOGUE_ITEMS[entry.code];
                        setTerminalInfo(`${it.nom} (${it.rarete})`, it.desc, it.couleur);
                    }
                });
            });

            grilleShop.querySelectorAll(".btn-acheter-item").forEach(btn => {
                btn.addEventListener("click", async (e) => {
                    e.stopPropagation();
                    const idx = btn.dataset.idx;
                    const r = await fetch("flappy.php", {
                        method: "POST",
                        body: new URLSearchParams({ action: "acheter_item", index_shop: idx })
                    });
                    const data = await r.json().catch(() => ({}));
                    if (r.ok && data.ok) {
                        Audio8Bit.achat();
                        profil = data.profil;
                        pitstopAnim.bulle = "EXCELLENT CHOIX !";
                        pitstopAnim.bulleTimer = 110;
                        pitstopAnim.vendeurWave = 40;
                        majInterfaceComplete();
                    } else {
                        pitstopAnim.bulle = "IMPOSSIBLE !";
                        pitstopAnim.bulleTimer = 80;
                        setTerminalInfo("ERREUR", data.erreur || "Achat impossible.", "#fb7185");
                    }
                });
            });

            // 3. Onglet Upgrades (5 améliorations permanentes)
            document.querySelectorAll(".upg-carte").forEach(carte => {
                const cle = carte.dataset.cle;
                const def = CONFIG_UPG[cle];
                const niv = profil.upgrades[cle] || 0;
                carte.querySelectorAll(".pip").forEach((p, idx) => p.classList.toggle("actif", idx < niv));
                const btn = carte.querySelector(".btn-buy-upg");
                if (niv >= def.max) {
                    btn.disabled = true;
                    btn.textContent = "MAX";
                } else {
                    const cout = def.prix[niv];
                    btn.disabled = profil.pieces < cout;
                    btn.innerHTML = `${pixelIcon("coin", 12)} ${cout}`;
                }
            });
        }

        document.querySelectorAll(".upg-carte").forEach(carte => {
            carte.addEventListener("mouseenter", () => {
                setTerminalInfo(carte.dataset.nom, carte.dataset.desc, "#4ade80");
            });
            carte.querySelector(".btn-buy-upg").addEventListener("click", async () => {
                const cle = carte.dataset.cle;
                const r = await fetch("flappy.php", {
                    method: "POST",
                    body: new URLSearchParams({ action: "acheter_upgrade", upgrade: cle })
                });
                const data = await r.json().catch(() => ({}));
                if (r.ok && data.ok) {
                    Audio8Bit.achat();
                    profil = data.profil;
                    pitstopAnim.bulle = "UPGRADE INSTALLÉ !";
                    pitstopAnim.bulleTimer = 110;
                    pitstopAnim.vendeurWave = 40;
                    majInterfaceComplete();
                    setTerminalInfo(carte.dataset.nom + " (Amélioré !)", carte.dataset.desc, "#4ade80");
                } else {
                    setTerminalInfo("ERREUR", data.erreur || "Achat impossible.", "#fb7185");
                }
            });
        });

        document.getElementById("btn-reroll").addEventListener("click", async () => {
            if (rerollEnCours) return;
            rerollEnCours = true;
            majInterfaceComplete();
            try {
                const r = await fetch("flappy.php", {
                    method: "POST",
                    body: new URLSearchParams({ action: "reroll_shop" })
                });
                const data = await r.json().catch(() => ({}));
                if (r.ok && data.ok) {
                    Audio8Bit.achat();
                    profil = data.profil;
                    shopIndexSelectionne = 0;
                    pitstopAnim.bulle = "NOUVEAU ARRIVAGE !";
                    pitstopAnim.bulleTimer = 110;
                } else {
                    setTerminalInfo("ERREUR", data.erreur || "Reroll impossible.", "#fb7185");
                }
            } finally {
                rerollEnCours = false;
                majInterfaceComplete();
            }
        });

        // Onglets Objets vs Upgrades
        document.getElementById("tab-objets").addEventListener("click", () => {
            document.getElementById("tab-objets").classList.add("actif");
            document.getElementById("tab-upgrades").classList.remove("actif");
            document.getElementById("grille-shop-items").classList.remove("cache");
            document.getElementById("liste-upg-crt").classList.remove("actif");
            majInterfaceComplete();
        });
        document.getElementById("tab-upgrades").addEventListener("click", () => {
            document.getElementById("tab-upgrades").classList.add("actif");
            document.getElementById("tab-objets").classList.remove("actif");
            document.getElementById("grille-shop-items").classList.add("cache");
            document.getElementById("liste-upg-crt").classList.add("actif");
            setTerminalInfo("AMÉLIORATIONS PERMANENTES", "Ces bonus restent actifs définitivement sur toutes tes parties.", "#4ade80");
        });

        // =========================================================
        // TRANSITIONS ANIMÉES VERS ET DEPUIS LE PIT-STOP
        // =========================================================
        function notifierDebutPartie() {
            profil.reroll_cout = 2;
            majInterfaceComplete();
            fetch("flappy.php", {
                method: "POST",
                body: new URLSearchParams({ action: "debut_partie" })
            })
            .then(r => r.json())
            .then(data => {
                if (data && data.ok && data.profil && etatJeu !== "SHOP") {
                    profil = data.profil;
                    majInterfaceComplete();
                }
            })
            .catch(() => {});
        }

        async function synchroniserPiecesPitstop() {
            const aSync = Math.max(0, Math.floor(piecesRun) - piecesDejaSync);
            piecesDejaSync += aSync;
            profil.reroll_cout = 2;
            try {
                const r = await fetch("flappy.php", {
                    method: "POST",
                    body: new URLSearchParams({
                        action: "sync_pitstop",
                        score: score,
                        pieces: aSync
                    })
                });
                const data = await r.json().catch(() => ({}));
                if (r.ok && data.profil) {
                    profil = data.profil;
                    majInterfaceComplete();
                }
            } catch (e) {}
        }

        function lancerApprochePitStop() {
            etatJeu = "APPROCHE_SHOP";
            shopDepuisVol = true;
            profil.reroll_cout = 2;
            transPitstop.timer = 0;
            transPitstop.duree = 1.5;
            transPitstop.terrasseOffsetX = W;
            transPitstop.startBirdX = oiseau.x;
            transPitstop.startBirdY = oiseau.y;

            tuyaux.forEach(t => {
                if (!t.detruit) exploserTuyau(t, 1, false);
            });
            tuyaux = [];
            piecesJeu = [];
            Audio8Bit.pitstop();
            annoncerEnJeu("PIT-STOP " + score + " PTS !", "#4ade80");
            synchroniserPiecesPitstop();
        }

        function ouvrirShopIntegre(depuisVol = false) {
            etatJeu = "SHOP";
            shopDepuisVol = depuisVol;
            if (depuisVol) {
                profil.reroll_cout = 2;
            }
            transPitstop.terrasseOffsetX = 0;
            pitstopAnim.bulle = depuisVol ? `BRAVO (${score} PTS) !` : "BIENVENUE !";
            pitstopAnim.bulleTimer = 160;
            pitstopAnim.vendeurWave = 60;

            btnReprendreCrt.textContent = depuisVol ? "▶ REPRENDRE" : "▶ JOUER";
            majInterfaceComplete();
            shopPanel.classList.add("ouvert");
            majHudPalier();
            if (!depuisVol) Audio8Bit.pitstop();
        }

        function quitterShopEtDecoller() {
            shopPanel.classList.remove("ouvert");

            if (!shopDepuisVol) {
                const st = statsOiseau();
                score = 0;
                prochainPalierShop = 30;
                piecesRun = 0;
                piecesDejaSync = 0;
                boucliersRestants = st.boucliersInit;
                buffsActifs = {};
                droneActif = false;
                notifierDebutPartie();
            }

            tuyaux = [];
            piecesJeu = [];
            particules = [];
            annoncesFlottantes = [];
            spawnTimer = 0.75;
            invulnTimer = 1.4;

            etatJeu = "DECOLLAGE";
            transPitstop.timer = 0;
            transPitstop.duree = 1.65;
            transPitstop.terrasseOffsetX = 0;
            transPitstop.startBirdX = 236;
            transPitstop.startBirdY = 326;
            transPitstop.repriseVal = 3;
            transPitstop.repriseTick = 0.55;

            pitstopAnim.bulle = "BON VOL !";
            pitstopAnim.bulleTimer = 90;
            pitstopAnim.vendeurWave = 50;
            Audio8Bit.point();
            majHudPalier();
        }

        btnReprendreCrt.addEventListener("click", quitterShopEtDecoller);
        btnOuvrirShopHdr.addEventListener("click", () => {
            if (etatJeu === "ATTENTE" || etatJeu === "PERDU") {
                ouvrirShopIntegre(false);
            }
        });

        // ---------- Fenêtre Paramètres & Touches ----------
        const modalParams = document.getElementById("modal-params");
        const overlayCRT = document.getElementById("crt-overlay");

        function syncCRTButtons() {
            const on = !overlayCRT.classList.contains("off");
            document.getElementById("lbl-crt-btn").textContent = "CRT : " + (on ? "ON" : "OFF");
            document.getElementById("param-toggle-crt").textContent = on ? "ACTIF (ON)" : "DÉSACTIVÉ (OFF)";
        }

        function rendreListeBinds() {
            const cont = document.getElementById("liste-binds");
            cont.innerHTML = [0, 1, 2, 3].map(i => `
                <div class="param-ligne">
                    <span>Emplacement Objet #${i + 1}</span>
                    <div style="display:flex; align-items:center; gap:8px;">
                        <span class="kbd-badge">${slotEnEcoute === i ? "..." : nomToucheCourt(touchesSlots[i])}</span>
                        <button type="button" class="btn-bind ${slotEnEcoute === i ? "ecoute" : ""}" data-bind="${i}">
                            ${slotEnEcoute === i ? "APPUYER" : "CHANGER"}
                        </button>
                    </div>
                </div>
            `).join("");
            cont.querySelectorAll("button[data-bind]").forEach(b => {
                b.addEventListener("click", () => {
                    slotEnEcoute = Number(b.dataset.bind);
                    rendreListeBinds();
                });
            });
        }

        document.getElementById("ouvrir-params").addEventListener("click", () => {
            slotEnEcoute = -1;
            rendreListeBinds();
            syncCRTButtons();
            modalParams.showModal();
        });
        document.getElementById("fermer-params").addEventListener("click", () => { slotEnEcoute = -1; modalParams.close(); });
        document.getElementById("toggle-crt").addEventListener("click", () => { overlayCRT.classList.toggle("off"); syncCRTButtons(); });
        document.getElementById("param-toggle-crt").addEventListener("click", () => { overlayCRT.classList.toggle("off"); syncCRTButtons(); });
        document.getElementById("reset-binds").addEventListener("click", () => {
            touchesSlots = [...BINDS_DEFAUT];
            localStorage.setItem(CLE_BINDS, JSON.stringify(touchesSlots));
            slotEnEcoute = -1;
            rendreListeBinds();
            majInterfaceComplete();
        });

        // =========================================================
        // MOTEUR PIXEL ART FLAPPY BTS + 36 OBJETS ACTIVABLES
        // =========================================================
        function ajouterBuff(cle, duree, codeItem) {
            const it = CATALOGUE_ITEMS[codeItem] || { nom: cle, couleur: "#4ade80" };
            const existant = buffsActifs[cle];
            buffsActifs[cle] = {
                restant: existant ? Math.max(existant.restant, duree) : duree,
                total: existant ? Math.max(existant.total, duree) : duree,
                code: codeItem,
                nom: it.nom,
                couleur: it.couleur
            };
        }

        function aBuff(cle) {
            return Boolean(buffsActifs[cle] && buffsActifs[cle].restant > 0);
        }

        function annoncerEnJeu(texte, couleur = "#facc15") {
            annoncesFlottantes.push({ texte, couleur, y: 120, vie: 1.5 });
        }

        function verifierPalierShop() {
            if (score >= prochainPalierShop && etatJeu === "JEU") {
                while (score >= prochainPalierShop) {
                    prochainPalierShop += 30;
                }
                piecesRun += 5;
                majHudPalier();
                lancerApprochePitStop();
            }
        }

        function exploserTuyau(t, piecesBonus = 2, avecPoint = true) {
            if (t.detruit) return;
            t.detruit = true;
            if (avecPoint && !t.passe) {
                t.passe = true;
                score += aBuff("double_score") ? 2 : 1;
                majHudPalier();
            }
            if (piecesBonus > 0) {
                piecesRun += piecesBonus;
                majHudPalier();
            }
            Audio8Bit.boom();
            for (let i = 0; i < 14; i++) {
                particules.push({
                    x: t.x + t.largeur / 2,
                    y: t.trouY + Math.min(t.ouverture, 140) / 2 + (Math.random() - 0.5) * 90,
                    vx: (Math.random() - 0.5) * 230,
                    vy: (Math.random() - 0.5) * 230,
                    vie: 0.5,
                    c: i % 2 === 0 ? "#f97316" : "#facc15"
                });
            }
            if (avecPoint) verifierPalierShop();
        }

        function spawnVaguePieces(nb, motif = "ligne") {
            for (let i = 0; i < nb; i++) {
                const px = oiseau.x + 65 + i * 26;
                const py = motif === "sinus"
                    ? Math.max(55, Math.min(H - SOL_H - 55, 195 + Math.sin(i * 0.55) * 90))
                    : Math.max(55, Math.min(H - SOL_H - 55, oiseau.y + (Math.random() - 0.5) * 55));
                piecesJeu.push({ x: px, y: py, prise: false, phase: i * 0.5 });
            }
        }

        function utiliserItemSlot(slot) {
            if (etatJeu !== "JEU") {
                setTerminalInfo("INFO", "Les objets s'activent pendant le vol !", "#facc15");
                return;
            }
            const code = profil.inventaire[slot];
            if (!code || !CATALOGUE_ITEMS[code]) return;

            const it = CATALOGUE_ITEMS[code];
            profil.inventaire.splice(slot, 1);
            majInterfaceComplete();
            fetch("flappy.php", {
                method: "POST",
                body: new URLSearchParams({ action: "utiliser_item", slot: slot })
            }).catch(() => {});

            Audio8Bit.item();
            annoncerEnJeu(it.nom.toUpperCase(), it.couleur);

            switch (code) {
                case "ghost_walk": ajouterBuff("ghost", 6.0, code); break;
                case "god_dash": ajouterBuff("god_dash", 4.5, code); break;
                case "ddos_ram":
                    tuyaux.forEach(t => {
                        piecesJeu.push({ x: t.x + 24, y: t.trouY + t.ouverture / 2, prise: false, phase: 0 });
                        piecesJeu.push({ x: t.x + 48, y: t.trouY + t.ouverture / 2, prise: false, phase: 1.5 });
                        exploserTuyau(t, 0, true);
                    });
                    break;
                case "bullet_time": ajouterBuff("slow_time", 8.0, code); break;
                case "quantum_magnet": ajouterBuff("mega_magnet", 10.0, code); break;
                case "coin_rain": spawnVaguePieces(15, "ligne"); break;
                case "wifi_noclip":
                    ajouterBuff("ghost", 4.5, code);
                    ajouterBuff("mega_magnet", 4.5, code);
                    break;
                case "laser_beam": ajouterBuff("laser", 5.0, code); break;
                case "micro_bird": ajouterBuff("tiny", 10.0, code); break;
                case "auto_pilot": ajouterBuff("autopilot", 7.0, code); break;
                case "triple_shield": boucliersRestants += 3; break;
                case "gold_frenzy": ajouterBuff("coin_x3", 10.0, code); break;
                case "black_hole":
                    ajouterBuff("wide_gap", 9.0, code);
                    tuyaux.forEach(t => { t.trouY = Math.max(25, t.trouY - 35); t.ouverture += 70; });
                    break;
                case "ssh_blink": {
                    const prochain = tuyaux.find(t => !t.detruit && t.x + t.largeur > oiseau.x);
                    if (prochain) {
                        oiseau.y = prochain.trouY + prochain.ouverture / 2;
                        oiseau.vy = 0;
                        exploserTuyau(prochain, 3, true);
                    } else {
                        score++;
                        piecesRun += 3;
                        majHudPalier();
                        verifierPalierShop();
                    }
                    break;
                }
                case "exam_double": ajouterBuff("double_score", 12.0, code); break;
                case "rgb_frenzy":
                    ajouterBuff("rgb_smash", 6.0, code);
                    rgbTickTimer = 1.0;
                    break;
                case "triple_espresso":
                    ajouterBuff("espresso", 5.5, code);
                    ajouterBuff("mega_magnet", 5.5, code);
                    break;
                case "cryo_freeze": ajouterBuff("freeze_pipes", 3.5, code); break;
                case "midas_touch": ajouterBuff("midas", 7.0, code); break;
                case "moon_gravity": ajouterBuff("low_grav", 10.0, code); break;
                case "scout_drone":
                    ajouterBuff("drone", 9.0, code);
                    droneActif = true;
                    break;
                case "zero_day":
                    ajouterBuff("no_top", 8.0, code);
                    tuyaux.forEach(t => { t.ouverture += t.trouY; t.trouY = 0; });
                    break;
                case "python_bot": spawnVaguePieces(20, "sinus"); break;
                case "kevlar_armor":
                    ajouterBuff("ghost", 5.0, code);
                    boucliersRestants += 1;
                    break;
                case "quantum_leap": {
                    oiseau.y = (H - SOL_H) / 2;
                    oiseau.vy = 0;
                    const cible = tuyaux.find(t => !t.detruit && t.x + t.largeur > oiseau.x - 20);
                    if (cible) exploserTuyau(cible, 6, true);
                    break;
                }
                case "bde_jackpot": {
                    const gain = 12 + Math.floor(Math.random() * 24);
                    piecesRun += gain;
                    majHudPalier();
                    annoncerEnJeu("JACKPOT +" + gain + " PIECES !", "#facc15");
                    break;
                }
                case "winrar_pack":
                    ajouterBuff("tiny", 8.0, code);
                    ajouterBuff("coin_x2", 8.0, code);
                    break;
                case "emp_blast":
                    tuyaux.forEach(t => exploserTuyau(t, 1, true));
                    ajouterBuff("slow_time", 5.0, code);
                    break;
                case "matrix_mode":
                    ajouterBuff("ghost", 6.5, code);
                    ajouterBuff("slow_time", 6.5, code);
                    ajouterBuff("double_score", 6.5, code);
                    break;
                case "ariane_rocket": ajouterBuff("rocket", 4.0, code); break;
                case "mirror_shield": ajouterBuff("mirror", 9.0, code); break;
                case "orbital_magnet":
                    ajouterBuff("mega_magnet", 9.0, code);
                    ajouterBuff("coin_x15", 9.0, code);
                    break;
                case "hotfix_patch":
                    ajouterBuff("no_bottom", 8.0, code);
                    tuyaux.forEach(t => { t.ouverture = H; });
                    break;
                case "fiber_boost":
                    ajouterBuff("fiber", 4.5, code);
                    spawnVaguePieces(10, "ligne");
                    break;
                case "vip_pass":
                    score += 5;
                    piecesRun += 10;
                    tuyaux.forEach(t => exploserTuyau(t, 0, false));
                    majHudPalier();
                    verifierPalierShop();
                    break;
                case "sudo_rm":
                    ajouterBuff("sudo_clear", 7.0, code);
                    tuyaux = [];
                    spawnVaguePieces(18, "sinus");
                    break;
            }
        }

        function statsOiseau() {
            const u = profil.upgrades;
            let tailleMult = aBuff("tiny") ? 0.45 : 1.0;
            let vitesseMult = 1.0;
            if (aBuff("god_dash")) vitesseMult = 2.6;
            else if (aBuff("rocket")) vitesseMult = 3.0;
            else if (aBuff("fiber")) vitesseMult = 2.2;
            else if (aBuff("espresso")) vitesseMult = 1.85;
            if (aBuff("slow_time")) vitesseMult *= 0.55;
            if (aBuff("freeze_pipes")) vitesseMult = 0;

            let graviteMult = aBuff("low_grav") ? 0.38 : 1.0;
            if (aBuff("slow_time")) graviteMult *= 0.6;

            let coinMult = (1 + u.multi * 0.5) * Number(VIP_BONUS.flappy_mult || 1);
            if (aBuff("coin_x3")) coinMult *= 3;
            else if (aBuff("coin_x2")) coinMult *= 2;
            else if (aBuff("coin_x15")) coinMult *= 1.5;

            return {
                rayon: Math.max(6, (14 - u.taille * 1.0) * tailleMult),
                gravite: Math.max(540, 760 - u.aero * 40) * graviteMult,
                impulsion: (-275 + u.aero * 5) * (aBuff("low_grav") ? 0.72 : 1),
                vitesse: Math.max(155, 195 - u.aero * 5) * vitesseMult,
                aimantRayon: aBuff("mega_magnet") ? 999 : ((u.aimant > 0 ? 40 + u.aimant * 28 : 0) + Number(VIP_BONUS.flappy_aimant || 0)),
                boucliersInit: u.bouclier + Number(VIP_BONUS.flappy_boucliers || 0),
                multPieces: coinMult
            };
        }

        function lancerPartieDirecte() {
            shopPanel.classList.remove("ouvert");
            const st = statsOiseau();
            etatJeu = "JEU";
            oiseau = { x: 165, y: 195, vy: st.impulsion, angle: -0.3 };
            tuyaux = [];
            piecesJeu = [];
            particules = [];
            annoncesFlottantes = [];
            buffsActifs = {};
            droneActif = false;
            score = 0;
            prochainPalierShop = 30;
            piecesRun = 0;
            piecesDejaSync = 0;
            boucliersRestants = st.boucliersInit;
            invulnTimer = 0;
            spawnTimer = 0.85;
            Audio8Bit.saut();
            notifierDebutPartie();
        }

        function sauter() {
            if (etatJeu === "ATTENTE" || etatJeu === "PERDU") {
                lancerPartieDirecte();
                return;
            }
            if (etatJeu !== "JEU") return;
            if (aBuff("rocket") || aBuff("autopilot")) return;
            const st = statsOiseau();
            oiseau.vy = st.impulsion;
            Audio8Bit.saut();
            for (let i = 0; i < 4; i++) {
                particules.push({
                    x: oiseau.x - 10,
                    y: oiseau.y + 4,
                    vx: -40 - Math.random() * 40,
                    vy: (Math.random() - 0.5) * 60,
                    vie: 0.25,
                    c: "#38bdf8"
                });
            }
        }

        function getCanvasCoords(e) {
            const rect = canvas.getBoundingClientRect();
            return {
                cx: ((e.clientX - rect.left) / rect.width) * W,
                cy: ((e.clientY - rect.top) / rect.height) * H
            };
        }

        canvas.addEventListener("pointermove", (e) => {
            const { cx, cy } = getCanvasCoords(e);
            curseurCanvas.x = cx;
            curseurCanvas.y = cy;
            curseurCanvas.actif = true;
        });
        canvas.addEventListener("pointerleave", () => { curseurCanvas.actif = false; });

        canvas.addEventListener("pointerdown", (e) => {
            e.preventDefault();
            const { cx, cy } = getCanvasCoords(e);
            curseurCanvas.x = cx;
            curseurCanvas.y = cy;
            curseurCanvas.actif = true;

            if (etatJeu === "SHOP") {
                if (Math.hypot(cx - 236, cy - 326) < 42) {
                    pitstopAnim.hearts.push({ x: 236 + (Math.random() - 0.5) * 20, y: 292, vie: 1.0 });
                    Audio8Bit.piece();
                } else if (Math.hypot(cx - 72, cy - 290) < 48) {
                    pitstopAnim.bulle = "PRÊT POUR LE VOL ?";
                    pitstopAnim.bulleTimer = 110;
                    pitstopAnim.vendeurWave = 45;
                    Audio8Bit.pitstop();
                }
                return;
            }

            for (const b of boutonsCanvas) {
                if (cx >= b.x && cx <= b.x + b.w && cy >= b.y && cy <= b.y + b.h) {
                    if (b.id === "play") lancerPartieDirecte();
                    else if (b.id === "shop") ouvrirShopIntegre(false);
                    return;
                }
            }

            sauter();
        });

        window.addEventListener("keydown", (e) => {
            if (slotEnEcoute >= 0) {
                e.preventDefault();
                if (e.code !== "Escape") {
                    touchesSlots[slotEnEcoute] = e.code;
                    localStorage.setItem(CLE_BINDS, JSON.stringify(touchesSlots));
                }
                slotEnEcoute = -1;
                rendreListeBinds();
                majInterfaceComplete();
                return;
            }
            if (modalParams.open) return;

            if (etatJeu === "SHOP") {
                if (e.code === "Enter") {
                    e.preventDefault();
                    quitterShopEtDecoller();
                }
                return;
            }

            const idxSlot = touchesSlots.indexOf(e.code);
            if (idxSlot !== -1) {
                e.preventDefault();
                if (!e.repeat) utiliserItemSlot(idxSlot);
                return;
            }

            if (e.code === "Space" || e.code === "ArrowUp") {
                e.preventDefault();
                if (!e.repeat) sauter();
            }
        });

        async function terminerPartie() {
            if (etatJeu === "PERDU") return;
            etatJeu = "PERDU";
            buffsActifs = {};
            profil.reroll_cout = 2;
            Audio8Bit.crash();

            const gainFinal = Math.max(0, Math.floor(piecesRun) - piecesDejaSync);
            piecesDejaSync += gainFinal;
            majInterfaceComplete();

            try {
                const r = await fetch("flappy.php", {
                    method: "POST",
                    keepalive: true,
                    body: new URLSearchParams({
                        action: "fin_partie",
                        score: score,
                        pieces: gainFinal
                    })
                });
                const data = await r.json().catch(() => ({}));
                if (r.ok && data.profil) {
                    profil = data.profil;
                    majInterfaceComplete();
                }
            } catch (e) {}
        }

        function majBarreBuffsHaut() {
            const cont = document.getElementById("barre-buffs-haut");
            const parItem = new Map();
            for (const b of Object.values(buffsActifs)) {
                if (b.restant <= 0) continue;
                const deja = parItem.get(b.code);
                if (!deja || b.restant > deja.restant) parItem.set(b.code, b);
            }
            const actifs = Array.from(parItem.values()).slice(0, 4);
            let html = "";
            for (let i = 0; i < 4; i++) {
                const b = actifs[i];
                if (b) {
                    const pct = Math.max(0, Math.min(100, (b.restant / b.total) * 100));
                    html += `
                        <div class="buff-case actif" style="--c-buff:${b.couleur};" title="${b.nom}">
                            ${pixelIcon(b.code, 18)}
                            <span>${b.restant.toFixed(1)}s</span>
                            <div class="buff-case-bar"><div class="buff-case-fill" style="width:${pct}%"></div></div>
                        </div>
                    `;
                } else {
                    html += `<div class="buff-case"><span>-</span></div>`;
                }
            }
            cont.innerHTML = html;
        }

        function update(dt) {
            const st = statsOiseau();
            scrollX += (etatJeu === "JEU" ? st.vitesse : 55) * dt;

            for (const cle of Object.keys(buffsActifs)) {
                buffsActifs[cle].restant -= dt;
                if (buffsActifs[cle].restant <= 0) {
                    delete buffsActifs[cle];
                    if (cle === "drone") droneActif = false;
                }
            }
            majBarreBuffsHaut();

            for (const pt of particules) {
                pt.x += pt.vx * dt;
                pt.y += pt.vy * dt;
                pt.vie -= dt;
            }
            particules = particules.filter(pt => pt.vie > 0);

            for (const an of annoncesFlottantes) {
                an.y -= 22 * dt;
                an.vie -= dt;
            }
            annoncesFlottantes = annoncesFlottantes.filter(an => an.vie > 0);

            if (etatJeu === "APPROCHE_SHOP") {
                transPitstop.timer += dt;
                const p = Math.min(1, transPitstop.timer / transPitstop.duree);
                const ease = 1 - Math.pow(1 - p, 3);

                transPitstop.terrasseOffsetX = Math.round((1 - ease) * 420);
                oiseau.x = transPitstop.startBirdX + (236 - transPitstop.startBirdX) * ease;
                const arc = Math.sin(p * Math.PI) * -32;
                oiseau.y = transPitstop.startBirdY + (326 - transPitstop.startBirdY) * ease + arc;
                oiseau.angle = (1 - ease) * 0.25 - ease * 0.35;

                if (p >= 1) {
                    ouvrirShopIntegre(true);
                }
                return;
            }

            if (etatJeu === "DECOLLAGE") {
                transPitstop.timer += dt;
                const p = Math.min(1, transPitstop.timer / transPitstop.duree);
                const ease = 1 - Math.pow(1 - p, 3);

                transPitstop.terrasseOffsetX = Math.round(-ease * 440);
                oiseau.x = transPitstop.startBirdX + (165 - transPitstop.startBirdX) * ease;
                oiseau.y = transPitstop.startBirdY + (195 - transPitstop.startBirdY) * ease - Math.sin(p * Math.PI) * 28;
                oiseau.angle = (1 - p) * -0.45;

                transPitstop.repriseTick -= dt;
                if (transPitstop.repriseTick <= 0 && transPitstop.repriseVal > 1) {
                    transPitstop.repriseVal--;
                    transPitstop.repriseTick = 0.55;
                    Audio8Bit.point();
                }

                if (p >= 1) {
                    etatJeu = "JEU";
                    oiseau.x = 165;
                    oiseau.y = 195;
                    oiseau.vy = st.impulsion * 0.65;
                    oiseau.angle = -0.25;
                    Audio8Bit.saut();
                }
                return;
            }

            if (etatJeu !== "JEU") {
                oiseau.y = 195 + Math.sin(performance.now() / 240) * 8;
                return;
            }

            if (invulnTimer > 0) invulnTimer -= dt;

            if (aBuff("rgb_smash")) {
                rgbTickTimer -= dt;
                if (rgbTickTimer <= 0) {
                    rgbTickTimer += 1.0;
                    piecesRun += 1;
                    majHudPalier();
                }
            }

            if (aBuff("rocket")) {
                oiseau.vy = 0;
                oiseau.y += (195 - oiseau.y) * 5 * dt;
                oiseau.angle = 0;
            } else if (aBuff("autopilot")) {
                const cible = tuyaux.find(t => !t.detruit && t.x + t.largeur > oiseau.x - 10);
                const targetY = cible ? (cible.trouY + cible.ouverture / 2) : 195;
                oiseau.y += (targetY - oiseau.y) * 6.5 * dt;
                oiseau.vy = 0;
                oiseau.angle = (targetY - oiseau.y) * 0.01;
            } else {
                oiseau.vy += st.gravite * dt;
                oiseau.y += oiseau.vy * dt;
                oiseau.angle = Math.max(-0.45, Math.min(1.1, oiseau.vy / 420));
            }

            if (oiseau.y - st.rayon < 0) {
                oiseau.y = st.rayon;
                oiseau.vy = 0;
            }
            if (oiseau.y + st.rayon >= H - SOL_H) {
                oiseau.y = H - SOL_H - st.rayon;
                if (aBuff("god_dash") || aBuff("rocket") || aBuff("ghost") || aBuff("autopilot")) {
                    oiseau.vy = st.impulsion * 0.8;
                } else {
                    terminerPartie();
                    return;
                }
            }

            if (!aBuff("freeze_pipes") && !aBuff("sudo_clear")) {
                const facteurSpawn = (aBuff("god_dash") || aBuff("rocket") || aBuff("fiber")) ? 0.55 : 1.0;
                spawnTimer -= dt;
                if (spawnTimer <= 0) {
                    spawnTimer = 1.48 * facteurSpawn;
                    const ouverture = aBuff("wide_gap") ? 185 : 116;
                    const minY = 46;
                    const maxY = Math.max(minY + 10, H - SOL_H - ouverture - 46);
                    let trouY = Math.floor(minY + Math.random() * (maxY - minY));
                    let ouvFinale = ouverture;
                    if (aBuff("no_top")) { ouvFinale += trouY; trouY = 0; }
                    if (aBuff("no_bottom")) { ouvFinale = H; }

                    tuyaux.push({ x: W + 24, largeur: 52, trouY, ouverture: ouvFinale, passe: false, detruit: false });

                    piecesJeu.push({
                        x: W + 50,
                        y: Math.min(H - SOL_H - 34, trouY + Math.min(ouvFinale, 140) / 2),
                        prise: false,
                        phase: Math.random() * Math.PI * 2
                    });
                    if (Math.random() < 0.65) {
                        piecesJeu.push({
                            x: W + 165,
                            y: Math.max(50, Math.min(H - SOL_H - 50, 195 + (Math.random() - 0.5) * 140)),
                            prise: false,
                            phase: Math.random() * Math.PI * 2
                        });
                    }
                }
            }

            if (aBuff("laser")) {
                for (const t of tuyaux) {
                    if (!t.detruit && t.x > oiseau.x && t.x < oiseau.x + 320) {
                        exploserTuyau(t, 1, true);
                    }
                }
            }
            if (droneActif) {
                const dx = oiseau.x + 75;
                const dy = oiseau.y - 10;
                for (const t of tuyaux) {
                    if (!t.detruit && dx + 12 > t.x && dx - 12 < t.x + t.largeur && (dy < t.trouY || dy > t.trouY + t.ouverture)) {
                        exploserTuyau(t, 2, true);
                        droneActif = false;
                        delete buffsActifs["drone"];
                        break;
                    }
                }
            }

            const estDestructeur = aBuff("god_dash") || aBuff("rocket") || aBuff("rgb_smash") || aBuff("midas") || aBuff("mirror");
            const estFantome = aBuff("ghost") || aBuff("fiber") || aBuff("espresso") || aBuff("autopilot");

            for (const t of tuyaux) {
                t.x -= st.vitesse * dt;
                if (t.detruit) continue;

                if (!t.passe && t.x + t.largeur < oiseau.x) {
                    t.passe = true;
                    score += aBuff("double_score") ? 2 : 1;
                    Audio8Bit.point();
                    majHudPalier();
                    verifierPalierShop();
                    if (etatJeu !== "JEU") return;
                }

                const hitX = oiseau.x + st.rayon > t.x && oiseau.x - st.rayon < t.x + t.largeur;
                const hitY = oiseau.y - st.rayon < t.trouY || oiseau.y + st.rayon > t.trouY + t.ouverture;

                if (hitX && hitY) {
                    if (estDestructeur) {
                        const bonusMidas = aBuff("midas") ? 5 : (aBuff("mirror") ? 4 : 2);
                        exploserTuyau(t, bonusMidas, true);
                    } else if (estFantome || invulnTimer > 0) {
                        // Traverse sans collision
                    } else if (boucliersRestants > 0) {
                        boucliersRestants--;
                        invulnTimer = 1.2;
                        oiseau.vy = st.impulsion * 0.85;
                        Audio8Bit.bouclier();
                    } else {
                        terminerPartie();
                        return;
                    }
                }
            }
            tuyaux = tuyaux.filter(t => !t.detruit && t.x + t.largeur > -24);

            for (const p of piecesJeu) {
                if (p.prise) continue;
                p.x -= Math.max(95, st.vitesse) * dt;

                const dx = oiseau.x - p.x;
                const dy = oiseau.y - p.y;
                const dist = Math.hypot(dx, dy);

                if (st.aimantRayon > 0 && dist < st.aimantRayon && dist > 1) {
                    const vitesseAimant = aBuff("mega_magnet") ? 460 : 280;
                    p.x += (dx / dist) * vitesseAimant * dt;
                    p.y += (dy / dist) * vitesseAimant * dt;
                }

                if (dist < st.rayon + 13 || (droneActif && Math.hypot(oiseau.x + 75 - p.x, oiseau.y - 10 - p.y) < 22)) {
                    p.prise = true;
                    piecesRun += st.multPieces;
                    majHudPalier();
                    Audio8Bit.piece();
                    for (let i = 0; i < 5; i++) {
                        particules.push({
                            x: p.x,
                            y: p.y,
                            vx: (Math.random() - 0.5) * 110,
                            vy: (Math.random() - 0.5) * 110,
                            vie: 0.3,
                            c: "#facc15"
                        });
                    }
                }
            }
            piecesJeu = piecesJeu.filter(p => !p.prise && p.x > -24);
        }

        // =========================================================
        // RENDU PIXEL ART 16-BIT (DÉCOR, RACKS, OISEAU & PIT-STOP)
        // =========================================================
        function dessinerFondCyber(now) {
            ctx.fillStyle = aBuff("slow_time") ? "#110d24" : "#0b1120";
            ctx.fillRect(0, 0, W, H);

            ctx.fillStyle = "#10192e";
            ctx.fillRect(0, 170, W, 90);
            ctx.fillStyle = "#15223d";
            ctx.fillRect(0, 260, W, H - 260 - SOL_H);

            for (let i = 0; i < 42; i++) {
                const sx = (i * 83 - Math.floor(scrollX * 0.12)) % W;
                const sy = 16 + ((i * 47) % 190);
                ctx.fillStyle = (Math.floor(now / 450) + i) % 5 === 0 ? "#38bdf8" : "#cbd5e1";
                ctx.fillRect((sx + W) % W, sy, 2, 2);
            }

            for (let i = -1; i < 14; i++) {
                const bx = i * 68 - (Math.floor(scrollX * 0.32) % 68);
                const bh = 70 + ((i * 41) % 65);
                ctx.fillStyle = "#111a2e";
                ctx.fillRect(bx, H - SOL_H - bh, 58, bh);
                ctx.fillStyle = "#1e293b";
                ctx.fillRect(bx, H - SOL_H - bh, 58, 3);
                ctx.fillStyle = "#24324d";
                for (let wy = H - SOL_H - bh + 12; wy < H - SOL_H - 12; wy += 16) {
                    ctx.fillRect(bx + 10, wy, 8, 6);
                    ctx.fillRect(bx + 34, wy, 8, 6);
                }
            }
        }

        function dessinerSolCyber() {
            ctx.fillStyle = "#064e3b";
            ctx.fillRect(0, H - SOL_H, W, SOL_H);
            ctx.fillStyle = "#10b981";
            ctx.fillRect(0, H - SOL_H, W, 4);
            ctx.fillStyle = "#34d399";
            ctx.fillRect(0, H - SOL_H + 4, W, 2);
            ctx.fillStyle = "#047857";
            for (let gx = -(Math.floor(scrollX) % 36); gx < W; gx += 36) {
                ctx.fillRect(gx + 6, H - SOL_H + 14, 18, 3);
                ctx.fillRect(gx + 21, H - SOL_H + 14, 3, 14);
                ctx.fillRect(gx + 6, H - SOL_H + 30, 12, 3);
            }
        }

        function dessinerRackServeur(x, y, w, h, inverse) {
            if (h <= 0) return;
            const estOr = aBuff("midas");
            ctx.fillStyle = estOr ? "#ca8a04" : (aBuff("freeze_pipes") ? "#0369a1" : "#1e293b");
            ctx.fillRect(Math.floor(x), Math.floor(y), w, Math.floor(h));
            ctx.fillStyle = estOr ? "#fde047" : "#334155";
            ctx.fillRect(Math.floor(x) + 3, Math.floor(y), 4, Math.floor(h));

            for (let sy = Math.floor(y) + 6; sy < y + h - 10; sy += 14) {
                ctx.fillStyle = estOr ? "#854d0e" : "#0f172a";
                ctx.fillRect(Math.floor(x) + 6, sy, w - 12, 9);
                ctx.fillStyle = ((sy + Math.floor(scrollX / 20)) % 28 === 0) ? "#ef4444" : "#22c55e";
                ctx.fillRect(Math.floor(x) + 9, sy + 3, 4, 3);
                ctx.fillStyle = estOr ? "#fef08a" : "#38bdf8";
                ctx.fillRect(Math.floor(x) + 16, sy + 3, 16, 3);
            }

            const capY = inverse ? y + h - 10 : y;
            ctx.fillStyle = estOr ? "#facc15" : "#475569";
            ctx.fillRect(Math.floor(x) - 3, Math.floor(capY), w + 6, 10);
        }

        function dessinerPiecePixel(p, now) {
            const bobY = Math.round(Math.sin(now / 260 + (p.phase || 0)) * 2);
            const px = Math.floor(p.x);
            const py = Math.floor(p.y) + bobY;

            ctx.fillStyle = "#090d16";
            ctx.fillRect(px - 6, py - 8, 12, 16);
            ctx.fillRect(px - 8, py - 6, 16, 12);

            ctx.fillStyle = "#eab308";
            ctx.fillRect(px - 6, py - 6, 12, 12);
            ctx.fillStyle = "#facc15";
            ctx.fillRect(px - 5, py - 7, 10, 14);

            ctx.fillStyle = "#fef08a";
            ctx.fillRect(px - 4, py - 5, 3, 9);
            ctx.fillStyle = "#ca8a04";
            ctx.fillRect(px + 1, py - 4, 2, 8);
        }

        function dessinerOiseau(st, customX = null, customY = null, customAngle = null, enTransat = false) {
            const ox = customX !== null ? customX : oiseau.x;
            const oy = customY !== null ? customY : oiseau.y;
            const oa = customAngle !== null ? customAngle : oiseau.angle;

            ctx.save();
            ctx.translate(Math.floor(ox), Math.floor(oy));
            ctx.rotate(oa);

            const s = enTransat ? 1.45 : ((st ? st.rayon : 14) / 13);
            ctx.scale(s, s);

            if (!enTransat) {
                if (aBuff("ghost") || aBuff("fiber") || aBuff("espresso")) {
                    ctx.globalAlpha = 0.55;
                } else if (invulnTimer > 0 && Math.floor(invulnTimer * 16) % 2 === 0) {
                    ctx.globalAlpha = 0.45;
                }
            }

            ctx.fillStyle = "#090d16";
            ctx.fillRect(-13, -11, 26, 22);

            ctx.fillStyle = (!enTransat && (aBuff("god_dash") || aBuff("rocket")))
                ? "#f97316"
                : (!enTransat && aBuff("rgb_smash") ? `hsl(${(performance.now() / 4) % 360}, 90%, 60%)` : "#38bdf8");
            ctx.fillRect(-11, -9, 22, 18);
            ctx.fillStyle = "#0284c7";
            ctx.fillRect(-11, 3, 22, 6);
            ctx.fillStyle = "#7dd3fc";
            ctx.fillRect(-9, -8, 16, 3);

            const aileY = enTransat ? 1 : (Math.sin(performance.now() / 75) > 0 ? -2 : 3);
            ctx.fillStyle = "#090d16";
            ctx.fillRect(-9, aileY - 1, 13, 8);
            ctx.fillStyle = "#f8fafc";
            ctx.fillRect(-8, aileY, 11, 6);

            ctx.fillStyle = "#090d16";
            ctx.fillRect(2, -7, 10, 6);
            if (enTransat) {
                ctx.fillStyle = "#f8fafc";
                ctx.fillRect(3, -6, 2, 2);
                ctx.fillRect(8, -6, 2, 2);
            } else {
                ctx.fillStyle = "#4ade80";
                ctx.fillRect(4, -5, 3, 2);
                ctx.fillRect(8, -5, 3, 2);
            }

            ctx.fillStyle = "#090d16";
            ctx.fillRect(11, -3, 8, 8);
            ctx.fillStyle = "#facc15";
            ctx.fillRect(12, -2, 6, 6);

            ctx.fillStyle = "#f43f5e";
            ctx.fillRect(-2, -15, 3, 4);
            ctx.fillRect(-4, -17, 7, 2);

            ctx.restore();

            if (enTransat || !st) return;

            if (aBuff("laser")) {
                ctx.fillStyle = "rgba(244, 63, 94, 0.85)";
                ctx.fillRect(Math.floor(oiseau.x + st.rayon), Math.floor(oiseau.y - 4), 320, 8);
                ctx.fillStyle = "#fff";
                ctx.fillRect(Math.floor(oiseau.x + st.rayon), Math.floor(oiseau.y - 1), 320, 2);
            }

            if (droneActif) {
                const dx = Math.floor(oiseau.x + 75);
                const dy = Math.floor(oiseau.y - 10 + Math.sin(performance.now() / 90) * 4);
                ctx.fillStyle = "#34d399";
                ctx.fillRect(dx - 8, dy - 5, 16, 10);
                ctx.fillStyle = "#facc15";
                ctx.fillRect(dx - 11, dy - 8, 22, 2);
            }

            if (boucliersRestants > 0 || aBuff("mirror")) {
                ctx.strokeStyle = aBuff("mirror") ? "#e2e8f0" : "#4ade80";
                ctx.lineWidth = 2;
                ctx.beginPath();
                ctx.arc(Math.floor(oiseau.x), Math.floor(oiseau.y), st.rayon + 6, 0, Math.PI * 2);
                ctx.stroke();
            }
        }

        // =========================================================
        // SCÈNE PIT-STOP PIXEL ART 16-BIT (STAND + TRANSAT + PARASOL)
        // =========================================================
        function dessinerDecorPitStop(now, dt, offsetX = 0, avecOiseauPose = true) {
            ctx.save();
            ctx.translate(Math.floor(offsetX), 0);

            const solY = H - SOL_H;

            ctx.fillStyle = "#451a03";
            ctx.fillRect(8, solY - 8, 310, 12);
            ctx.fillStyle = "#92400e";
            ctx.fillRect(8, solY - 10, 310, 4);
            ctx.fillStyle = "#facc15";
            ctx.fillRect(8, solY - 10, 310, 2);

            ctx.fillStyle = "#090d16";
            ctx.fillRect(22, 186, 10, 134);
            ctx.fillRect(122, 186, 10, 134);
            ctx.fillStyle = "#92400e";
            ctx.fillRect(24, 186, 6, 134);
            ctx.fillRect(124, 186, 6, 134);

            ctx.fillStyle = "#1e1b4b";
            ctx.fillRect(30, 196, 92, 124);
            ctx.fillStyle = "#78350f";
            ctx.fillRect(32, 224, 88, 4);
            ctx.fillStyle = "#38bdf8"; ctx.fillRect(38, 212, 8, 12);
            ctx.fillStyle = "#facc15"; ctx.fillRect(52, 214, 10, 10);
            ctx.fillStyle = "#f43f5e"; ctx.fillRect(98, 212, 8, 12);

            const bobV = Math.round(Math.sin(now / 220) * 2);
            const vx = 58;
            const vy = 242 + bobV;
            const cligne = (Math.floor(now / 150) % 24) === 0;

            ctx.fillStyle = "#090d16";
            ctx.fillRect(vx + 4, vy - 2, 28, 12);
            ctx.fillStyle = "#22c55e";
            ctx.fillRect(vx + 6, vy, 24, 8);
            ctx.fillStyle = "#38bdf8";
            ctx.fillRect(vx + 22, vy + 6, 14, 4);

            ctx.fillStyle = "#090d16";
            ctx.fillRect(vx + 6, vy + 8, 24, 22);
            ctx.fillStyle = "#fde68a";
            ctx.fillRect(vx + 8, vy + 10, 20, 18);
            ctx.fillStyle = "#090d16";
            if (cligne) {
                ctx.fillRect(vx + 12, vy + 17, 4, 2);
                ctx.fillRect(vx + 21, vy + 17, 4, 2);
            } else {
                ctx.fillRect(vx + 13, vy + 15, 3, 4);
                ctx.fillRect(vx + 22, vy + 15, 3, 4);
            }
            ctx.fillStyle = "#ef4444";
            ctx.fillRect(vx + 15, vy + 23, 8, 2);

            ctx.fillStyle = "#090d16";
            ctx.fillRect(vx + 4, vy + 28, 28, 42);
            ctx.fillStyle = "#0284c7";
            ctx.fillRect(vx + 6, vy + 30, 24, 38);
            ctx.fillStyle = "#facc15";
            ctx.fillRect(vx + 14, vy + 38, 8, 8);

            if (pitstopAnim.vendeurWave > 0) {
                pitstopAnim.vendeurWave--;
                const waveY = Math.round(Math.sin(now / 70) * 4);
                ctx.fillStyle = "#090d16";
                ctx.fillRect(vx + 31, vy + 28 + waveY, 10, 10);
                ctx.fillStyle = "#fde68a";
                ctx.fillRect(vx + 33, vy + 30 + waveY, 6, 6);
            }

            ctx.fillStyle = "#090d16";
            ctx.fillRect(14, 316, 126, 62);
            ctx.fillStyle = "#78350f";
            ctx.fillRect(16, 318, 122, 58);
            ctx.fillStyle = "#b45309";
            ctx.fillRect(16, 318, 122, 6);
            ctx.strokeStyle = "#facc15";
            ctx.lineWidth = 2;
            ctx.strokeRect(18, 320, 118, 54);

            ctx.font = "9px 'Press Start 2P', monospace";
            ctx.textAlign = "center";
            ctx.fillStyle = "#facc15";
            ctx.fillText("SHOP BTS", 77, 353);

            for (let i = 0; i < 10; i++) {
                ctx.fillStyle = i % 2 === 0 ? "#ef4444" : "#f8fafc";
                ctx.fillRect(12 + i * 13, 168, 13, 20);
            }
            ctx.strokeStyle = "#090d16";
            ctx.lineWidth = 2;
            ctx.strokeRect(12, 168, 130, 20);
            for (let b = 0; b < 5; b++) {
                ctx.fillStyle = ((Math.floor(now / 300) + b) % 2 === 0) ? "#facc15" : "#38bdf8";
                ctx.fillRect(22 + b * 25, 190, 4, 4);
            }

            if (pitstopAnim.bulleTimer > 0) {
                pitstopAnim.bulleTimer--;
                ctx.fillStyle = "#090d16";
                ctx.fillRect(14, 118, 152, 32);
                ctx.fillStyle = "#f8fafc";
                ctx.fillRect(16, 120, 148, 28);
                ctx.fillRect(58, 148, 8, 8);

                ctx.font = "7px 'Press Start 2P', monospace";
                ctx.textAlign = "center";
                ctx.fillStyle = "#090d16";
                ctx.fillText(pitstopAnim.bulle, 90, 138);
            }

            ctx.fillStyle = "#090d16";
            ctx.fillRect(284, 196, 8, 182);
            ctx.fillStyle = "#e2e8f0";
            ctx.fillRect(286, 196, 4, 182);

            const parasCouleurs = ["#f97316", "#fef08a", "#ef4444", "#fef08a", "#f97316"];
            for (let row = 0; row < 6; row++) {
                const demiLarg = 12 + row * 9;
                const py = 180 + row * 5;
                ctx.fillStyle = "#090d16";
                ctx.fillRect(288 - demiLarg - 2, py, (demiLarg + 2) * 2, 6);
                for (let seg = 0; seg < 5; seg++) {
                    const segW = Math.floor((demiLarg * 2) / 5);
                    ctx.fillStyle = parasCouleurs[seg];
                    ctx.fillRect(288 - demiLarg + seg * segW, py + 1, segW, 4);
                }
            }

            ctx.fillStyle = "#090d16";
            ctx.fillRect(184, 328, 8, 50);
            ctx.fillRect(262, 344, 8, 34);
            ctx.fillStyle = "#92400e";
            ctx.fillRect(186, 328, 4, 50);
            ctx.fillRect(264, 344, 4, 34);

            for (let step = 0; step < 8; step++) {
                const sx = 178 + step * 6;
                const sy = 298 + step * 6;
                ctx.fillStyle = "#090d16";
                ctx.fillRect(sx - 2, sy - 2, 12, 10);
                ctx.fillStyle = step % 2 === 0 ? "#ef4444" : "#fef08a";
                ctx.fillRect(sx, sy, 8, 6);
            }
            for (let seat = 0; seat < 7; seat++) {
                const sx = 224 + seat * 8;
                const sy = 342;
                ctx.fillStyle = "#090d16";
                ctx.fillRect(sx - 2, sy - 2, 10, 10);
                ctx.fillStyle = seat % 2 === 0 ? "#ef4444" : "#fef08a";
                ctx.fillRect(sx, sy, 8, 6);
            }

            ctx.fillStyle = "#090d16";
            ctx.fillRect(286, 352, 26, 26);
            ctx.fillStyle = "#92400e";
            ctx.fillRect(288, 354, 22, 22);
            ctx.fillStyle = "#f472b6";
            ctx.fillRect(292, 340, 8, 12);
            ctx.fillStyle = "#4ade80";
            ctx.fillRect(298, 333, 3, 8);
            ctx.fillStyle = "#334155";
            ctx.fillRect(302, 342, 10, 10);
            ctx.fillStyle = "#38bdf8";
            ctx.fillRect(304, 345, 2, 4);
            ctx.fillRect(308, 345, 2, 4);

            if (avecOiseauPose) {
                const respire = Math.round(Math.sin(now / 260) * 1.5);
                dessinerOiseau(null, 236, 326 + respire, -0.34, true);

                const notePhase = Math.round((now / 38) % 24);
                ctx.font = "10px 'Press Start 2P', monospace";
                ctx.fillStyle = "#4ade80";
                ctx.fillText("♪", 248, 286 - notePhase);
            }

            for (let i = pitstopAnim.hearts.length - 1; i >= 0; i--) {
                const h = pitstopAnim.hearts[i];
                h.y -= 28 * dt;
                h.vie -= dt;
                ctx.fillStyle = "#f43f5e";
                ctx.font = "10px 'Press Start 2P', monospace";
                ctx.fillText("♥", Math.floor(h.x), Math.floor(h.y));
                if (h.vie <= 0) pitstopAnim.hearts.splice(i, 1);
            }

            ctx.restore();
        }

        function dessinerBoutonCanvas(id, x, y, w, h, texte, fond, bord, texteCol = "#ffffff") {
            const hover = curseurCanvas.actif &&
                curseurCanvas.x >= x && curseurCanvas.x <= x + w &&
                curseurCanvas.y >= y && curseurCanvas.y <= y + h;
            ctx.fillStyle = "#060911";
            ctx.fillRect(x + 3, y + 3, w, h);
            ctx.fillStyle = hover ? bord : fond;
            ctx.fillRect(x, y, w, h);
            ctx.strokeStyle = hover ? "#ffffff" : bord;
            ctx.lineWidth = 2;
            ctx.strokeRect(x, y, w, h);

            ctx.font = "10px 'Press Start 2P', monospace";
            ctx.textAlign = "center";
            ctx.fillStyle = hover ? "#090a0f" : texteCol;
            ctx.fillText(texte, Math.round(x + w / 2), Math.round(y + h / 2 + 4));
            boutonsCanvas.push({ id, x, y, w, h });
        }

        function render(now, dt) {
            boutonsCanvas = [];
            const st = statsOiseau();

            dessinerFondCyber(now);
            dessinerSolCyber();

            if (etatJeu === "SHOP") {
                dessinerDecorPitStop(now, dt, 0, true);
                return;
            }
            if (etatJeu === "APPROCHE_SHOP") {
                dessinerDecorPitStop(now, dt, transPitstop.terrasseOffsetX, false);
                for (const pt of particules) {
                    ctx.fillStyle = pt.c;
                    ctx.fillRect(Math.floor(pt.x), Math.floor(pt.y), 4, 4);
                }
                dessinerOiseau(st, oiseau.x, oiseau.y, oiseau.angle, false);

                ctx.textAlign = "center";
                ctx.font = "14px 'Press Start 2P', monospace";
                ctx.fillStyle = "#4ade80";
                ctx.fillText("ARRIVÉE PIT-STOP (" + score + " PTS) !", W / 2, 74);
                return;
            }
            if (etatJeu === "DECOLLAGE") {
                dessinerDecorPitStop(now, dt, transPitstop.terrasseOffsetX, false);
                dessinerOiseau(st, oiseau.x, oiseau.y, oiseau.angle, false);

                ctx.textAlign = "center";
                ctx.font = "32px 'Press Start 2P', monospace";
                ctx.fillStyle = "#facc15";
                ctx.fillText(String(transPitstop.repriseVal), W / 2, 175);
                ctx.font = "10px 'Press Start 2P', monospace";
                ctx.fillStyle = "#4ade80";
                ctx.fillText("DÉCOLLAGE !", W / 2, 212);
                return;
            }

            for (const t of tuyaux) {
                if (t.detruit) continue;
                dessinerRackServeur(t.x, 0, t.largeur, t.trouY, true);
                const basY = t.trouY + t.ouverture;
                dessinerRackServeur(t.x, basY, t.largeur, H - SOL_H - basY, false);
            }

            for (const p of piecesJeu) {
                if (!p.prise) dessinerPiecePixel(p, now);
            }

            for (const pt of particules) {
                ctx.fillStyle = pt.c;
                ctx.fillRect(Math.floor(pt.x), Math.floor(pt.y), 4, 4);
            }

            dessinerOiseau(st);

            ctx.fillStyle = "#fff";
            ctx.font = "20px 'Press Start 2P', monospace";
            ctx.textAlign = "center";
            ctx.fillText(String(score), W / 2, 38);

            ctx.fillStyle = "#facc15";
            ctx.fillRect(16, 16, 12, 12);
            ctx.fillStyle = "#fef08a";
            ctx.fillRect(18, 18, 4, 8);
            ctx.font = "10px 'Press Start 2P', monospace";
            ctx.textAlign = "left";
            ctx.fillStyle = "#facc15";
            ctx.fillText("+" + Math.floor(piecesRun), 34, 27);

            if (boucliersRestants > 0) {
                ctx.fillStyle = "#38bdf8";
                ctx.fillRect(16, 36, 12, 12);
                ctx.fillStyle = "#4ade80";
                ctx.fillText("x" + boucliersRestants, 34, 47);
            }

            ctx.textAlign = "center";
            ctx.font = "10px 'Press Start 2P', monospace";
            for (const an of annoncesFlottantes) {
                ctx.fillStyle = an.couleur;
                ctx.fillText(an.texte, W / 2, Math.floor(an.y));
            }

            if (etatJeu === "ATTENTE") {
                ctx.fillStyle = "rgba(9, 13, 22, 0.78)";
                ctx.fillRect(160, 84, W - 320, 236);
                ctx.strokeStyle = "#38bdf8";
                ctx.lineWidth = 3;
                ctx.strokeRect(160, 84, W - 320, 236);

                ctx.textAlign = "center";
                ctx.fillStyle = "#4ade80";
                ctx.font = "18px 'Press Start 2P', monospace";
                ctx.fillText("FLAPPY BTS", W / 2, 132);
                ctx.fillStyle = "#f8fafc";
                ctx.font = "8px 'Press Start 2P', monospace";
                ctx.fillText("PRÉPARE TON ÉQUIPEMENT AU SHOP", W / 2, 168);
                ctx.fillStyle = "#facc15";
                ctx.fillText("& PAUSE TRANSAT TOUS LES 30 PTS !", W / 2, 192);

                dessinerBoutonCanvas("play", 224, 236, 144, 46, "▶ JOUER", "#166534", "#4ade80");
                dessinerBoutonCanvas("shop", 392, 236, 144, 46, "🛒 SHOP", "#1e293b", "#facc15", "#facc15");
            } else if (etatJeu === "PERDU") {
                ctx.fillStyle = "rgba(9, 13, 22, 0.86)";
                ctx.fillRect(160, 74, W - 320, 256);
                ctx.strokeStyle = "#ef4444";
                ctx.lineWidth = 3;
                ctx.strokeRect(160, 74, W - 320, 256);

                ctx.textAlign = "center";
                ctx.fillStyle = "#ef4444";
                ctx.font = "16px 'Press Start 2P', monospace";
                ctx.fillText("CRASH SERVEUR !", W / 2, 122);

                ctx.fillStyle = "#f8fafc";
                ctx.font = "11px 'Press Start 2P', monospace";
                ctx.fillText("SCORE : " + score, W / 2, 160);

                ctx.fillStyle = "#facc15";
                ctx.fillText("+" + Math.floor(piecesRun) + " PIECES", W / 2, 190);

                dessinerBoutonCanvas("play", 224, 242, 144, 46, "↻ REJOUER", "#166534", "#4ade80");
                dessinerBoutonCanvas("shop", 392, 242, 144, 46, "🛒 SHOP", "#1e293b", "#facc15", "#facc15");
            }
        }

        function boucle(maintenant) {
            requestAnimationFrame(boucle);
            try {
                const dt = Math.min(0.05, Math.max(0.001, (maintenant - dernierFrame) / 1000));
                dernierFrame = maintenant;
                update(dt);
                render(maintenant, dt);
            } catch (err) {
                console.error(err);
            }
        }

        syncCRTButtons();
        majInterfaceComplete();
        requestAnimationFrame(boucle);
    </script>
</body>
</html>