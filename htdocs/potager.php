<?php
session_start();
if (!isset($_SESSION["id_joueur"])) {
    header("Location: connexion.php");
    exit;
}
require "db.php";
require "bonus.php";
require "minijeux.php";
require "vip_helper.php";

if (!defined("POTAGER_GAIN_MIN")) {
    define("POTAGER_GAIN_MIN", 25);
}

const ID_MINIJEU = 3;

const POTAGER_CASES = 25;
const POTAGER_COLONNES = 5;
const POTAGER_NIVEAU_MAX = 10;
const POTAGER_DUREE_BASE = 120;
const POTAGER_DUREE_PAR_NIVEAU = 60;
const POTAGER_GAIN_SECONDES_BASE = 5;
const POTAGER_MULT_GAIN = 2;
const POTAGER_GRAINES_RECOLTE = 2;
const POTAGER_GRAINES_DEPART = 3;
const POTAGER_PRIX_SECONDES = 15;
const POTAGER_PRIX_MIN = 100;
const POTAGER_MULT_PRIX = 2;
const POTAGER_DEBLOCAGE = 10;

// Pièces Flappy rapportées par la vente d'une plante, selon son niveau (à ajuster pour équilibrer)
const POTAGER_PIECES_PAR_NIVEAU = [1 => 1, 2 => 2, 3 => 3, 4 => 5, 5 => 8, 6 => 12, 7 => 18, 8 => 27, 9 => 40, 10 => 60];

function duree_niveau(int $niveau, float $vitesse = 1.0): int {
    return (int) ceil((POTAGER_DUREE_BASE + POTAGER_DUREE_PAR_NIVEAU * ($niveau - 1)) / $vitesse);
}

function prix_graine(float $prod, int $niveau): float {
    $base = max((float) POTAGER_PRIX_MIN, floor($prod * POTAGER_PRIX_SECONDES));
    $prix = floor($base * pow(POTAGER_MULT_PRIX, $niveau - 1));
    return is_finite($prix) ? $prix : INF;
}

function gain_recolte(float $prod, int $niveau, array $vip): float {
    $base = max((float) POTAGER_GAIN_MIN, floor($prod * POTAGER_GAIN_SECONDES_BASE));
    return floor($base * pow(POTAGER_MULT_GAIN, $niveau - 1) * $vip["potager_mult"]);
}

function ajouter_graines(PDO $pdo, int $id_partie, int $niveau, int $nb): void {
    $req = $pdo->prepare("INSERT INTO potager_graine (id_partie, niveau, quantite) VALUES (?, ?, ?)
                          ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)");
    $req->execute([$id_partie, $niveau, $nb]);
}

function ajouter_recolte(PDO $pdo, int $id_partie, int $niveau, int $nb): void {
    $req = $pdo->prepare("INSERT INTO potager_recolte (id_partie, niveau, quantite) VALUES (?, ?, ?)
                          ON DUPLICATE KEY UPDATE quantite = quantite + VALUES(quantite)");
    $req->execute([$id_partie, $niveau, $nb]);
}

function ajouter_pieces_flappy(PDO $pdo, int $id_joueur, int $nb): void {
    $req = $pdo->prepare("INSERT INTO flappy_profil (id_joueur, pieces) VALUES (?, ?)
                          ON DUPLICATE KEY UPDATE pieces = pieces + VALUES(pieces)");
    $req->execute([$id_joueur, $nb]);
}

function compter_obtenues(PDO $pdo, int $id_partie, int $niveau, int $nb): void {
    $req = $pdo->prepare("INSERT INTO potager_obtenu (id_partie, niveau, total) VALUES (?, ?, ?)
                          ON DUPLICATE KEY UPDATE total = total + VALUES(total)");
    $req->execute([$id_partie, $niveau, $nb]);
}

function noter_score(PDO $pdo, int $id_partie, int $niveau): void {
    $req = $pdo->prepare("INSERT INTO jouer (id_partie, id_minijeu, meilleur_score, dernier_jeu)
                          VALUES (?, ?, ?, NOW())
                          ON DUPLICATE KEY UPDATE meilleur_score = GREATEST(meilleur_score, VALUES(meilleur_score)),
                                                  dernier_jeu = NOW()");
    $req->execute([$id_partie, ID_MINIJEU, $niveau]);
}

function total_obtenu(PDO $pdo, int $id_partie, int $niveau): int {
    $req = $pdo->prepare("SELECT total FROM potager_obtenu WHERE id_partie = ? AND niveau = ?");
    $req->execute([$id_partie, $niveau]);
    return (int) $req->fetchColumn();
}

function etat_potager(PDO $pdo, int $id_partie, int $id_joueur, float $prod): array {
    $graines = [];
    $recolte = [];
    $boutique = [];
    for ($n = 1; $n <= POTAGER_NIVEAU_MAX; $n++) {
        $graines[$n] = 0;
        $recolte[$n] = 0;
        $obtenu = total_obtenu($pdo, $id_partie, $n);
        $boutique[] = [
            "niveau" => $n,
            "prix" => prix_graine($prod, $n),
            "obtenu" => min($obtenu, POTAGER_DEBLOCAGE),
            "debloque" => $n === 1 || $obtenu >= POTAGER_DEBLOCAGE
        ];
    }
    $req = $pdo->prepare("SELECT niveau, quantite FROM potager_graine WHERE id_partie = ?");
    $req->execute([$id_partie]);
    foreach ($req->fetchAll() as $l) {
        $graines[(int) $l["niveau"]] = (int) $l["quantite"];
    }
    $req = $pdo->prepare("SELECT niveau, quantite FROM potager_recolte WHERE id_partie = ?");
    $req->execute([$id_partie]);
    foreach ($req->fetchAll() as $l) {
        $recolte[(int) $l["niveau"]] = (int) $l["quantite"];
    }

    $req = $pdo->prepare("SELECT case_num, niveau, TIMESTAMPDIFF(SECOND, plante_a, NOW()) AS ecoule
                          FROM potager_parcelle WHERE id_partie = ? ORDER BY case_num");
    $req->execute([$id_partie]);
    $vitesse = vip_bonus($pdo, $id_partie)["potager_vitesse"];
    $cases = [];
    foreach ($req->fetchAll() as $l) {
        $niveau = (int) $l["niveau"];
        $duree = duree_niveau($niveau, $vitesse);
        $cases[] = [
            "case" => (int) $l["case_num"],
            "niveau" => $niveau,
            "duree" => $duree,
            "reste" => max(0, $duree - (int) $l["ecoule"])
        ];
    }

    $req = $pdo->prepare("SELECT tokens FROM partie WHERE id_partie = ?");
    $req->execute([$id_partie]);
    $tokens = floor((float) $req->fetchColumn());

    $req = $pdo->prepare("SELECT COALESCE(pieces, 0) FROM flappy_profil WHERE id_joueur = ?");
    $req->execute([$id_joueur]);
    $pieces = (int) $req->fetchColumn();

    return [
        "graines" => $graines,
        "recolte" => $recolte,
        "cases" => $cases,
        "boutique" => $boutique,
        "tokens" => $tokens,
        "pieces" => $pieces,
        "prix_pieces" => POTAGER_PIECES_PAR_NIVEAU
    ];
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    header("Content-Type: application/json; charset=utf-8");
    $action = $_POST["action"] ?? "";

    try {
        // Tables créées AVANT la transaction (le DDL provoque un commit implicite en MySQL)
        $pdo->exec("CREATE TABLE IF NOT EXISTS potager_recolte (
            id_partie INT NOT NULL,
            niveau INT NOT NULL,
            quantite INT NOT NULL DEFAULT 0,
            PRIMARY KEY (id_partie, niveau)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // Même définition que dans flappy.php : la banque de pièces est partagée entre les deux jeux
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

        $id_joueur = (int) $_SESSION["id_joueur"];
        $pdo->beginTransaction();

        $req = $pdo->prepare("SELECT id_partie FROM partie
                              WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1 FOR UPDATE");
        $req->execute([$id_joueur]);
        $id_partie = (int) $req->fetchColumn();
        if (!$id_partie) {
            throw new RuntimeException("Pas de partie.", 400);
        }

        $mj = minijeu_infos($pdo, $id_partie, ID_MINIJEU);
        if (!$mj || !$mj["debloque"]) {
            throw new RuntimeException("Mini-jeu verrouillé.", 403);
        }

        $bonus = bonus_joueur($pdo, $id_joueur);
        $prod = production_serveur($pdo, $id_partie, $bonus);

        $req = $pdo->prepare("SELECT COALESCE(SUM(quantite), 0) FROM potager_graine WHERE id_partie = ?");
        $req->execute([$id_partie]);
        $nb_graines = (int) $req->fetchColumn();
        $req = $pdo->prepare("SELECT COUNT(*) FROM potager_parcelle WHERE id_partie = ?");
        $req->execute([$id_partie]);
        if ($nb_graines === 0 && (int) $req->fetchColumn() === 0) {
            ajouter_graines($pdo, $id_partie, 1, POTAGER_GRAINES_DEPART);
        }

        $vip = vip_bonus($pdo, $id_partie);
        $info = "";
        $case = filter_input(INPUT_POST, "case", FILTER_VALIDATE_INT);
        $niveau = filter_input(INPUT_POST, "niveau", FILTER_VALIDATE_INT);
        $case_ok = is_int($case) && $case >= 0 && $case < POTAGER_CASES;
        $niveau_ok = is_int($niveau) && $niveau >= 1 && $niveau <= POTAGER_NIVEAU_MAX;

        if ($action === "planter") {
            if (!$case_ok || !$niveau_ok) {
                throw new RuntimeException("Plantation invalide.", 400);
            }
            $req = $pdo->prepare("SELECT 1 FROM potager_parcelle WHERE id_partie = ? AND case_num = ?");
            $req->execute([$id_partie, $case]);
            if ($req->fetch()) {
                throw new RuntimeException("Cette case est déjà occupée.", 400);
            }
            $req = $pdo->prepare("UPDATE potager_graine SET quantite = quantite - 1
                                  WHERE id_partie = ? AND niveau = ? AND quantite >= 1");
            $req->execute([$id_partie, $niveau]);
            if ($req->rowCount() === 0) {
                throw new RuntimeException("Tu n'as pas de graine de ce niveau.", 400);
            }
            $req = $pdo->prepare("INSERT INTO potager_parcelle (id_partie, case_num, niveau, plante_a)
                                  VALUES (?, ?, ?, NOW())");
            $req->execute([$id_partie, $case, $niveau]);
            $info = "Graine niveau " . $niveau . " plantée.";

        } elseif ($action === "recolter") {
            if (!$case_ok) {
                throw new RuntimeException("Case invalide.", 400);
            }
            $req = $pdo->prepare("SELECT niveau, TIMESTAMPDIFF(SECOND, plante_a, NOW()) AS ecoule
                                  FROM potager_parcelle WHERE id_partie = ? AND case_num = ? FOR UPDATE");
            $req->execute([$id_partie, $case]);
            $plante = $req->fetch();
            if (!$plante) {
                throw new RuntimeException("Rien à récolter ici.", 400);
            }
            $niveau = (int) $plante["niveau"];
            if ((int) $plante["ecoule"] < duree_niveau($niveau, $vip["potager_vitesse"])) {
                throw new RuntimeException("Cette plante n'est pas encore mûre.", 400);
            }

            $gain = gain_recolte($prod, $niveau, $vip);

            $req = $pdo->prepare("DELETE FROM potager_parcelle WHERE id_partie = ? AND case_num = ?");
            $req->execute([$id_partie, $case]);
            $req = $pdo->prepare("UPDATE partie SET tokens = tokens + ? WHERE id_partie = ?");
            $req->execute([$gain, $id_partie]);

            ajouter_graines($pdo, $id_partie, $niveau, POTAGER_GRAINES_RECOLTE);
            compter_obtenues($pdo, $id_partie, $niveau, POTAGER_GRAINES_RECOLTE);
            ajouter_recolte($pdo, $id_partie, $niveau, 1);
            noter_score($pdo, $id_partie, $niveau);

            $info = "Récolte : +" . number_format($gain, 0, ",", " ") . " tokens, +" . POTAGER_GRAINES_RECOLTE
                  . " graines et 1 plante niveau " . $niveau . " dans ton panier.";

        } elseif ($action === "tout_recolter") {
            $req = $pdo->prepare("SELECT case_num, niveau, TIMESTAMPDIFF(SECOND, plante_a, NOW()) AS ecoule
                                  FROM potager_parcelle WHERE id_partie = ? FOR UPDATE");
            $req->execute([$id_partie]);
            $murs = [];
            foreach ($req->fetchAll() as $l) {
                $n = (int) $l["niveau"];
                if ((int) $l["ecoule"] >= duree_niveau($n, $vip["potager_vitesse"])) {
                    $murs[$n][] = (int) $l["case_num"];
                }
            }
            if (!$murs) {
                throw new RuntimeException("Rien n'est mûr pour le moment.", 400);
            }
            $gainTotal = 0.0;
            $nbTotal = 0;
            $niveauMax = 0;
            $del = $pdo->prepare("DELETE FROM potager_parcelle WHERE id_partie = ? AND case_num = ?");
            foreach ($murs as $n => $liste) {
                $nb = count($liste);
                foreach ($liste as $c) {
                    $del->execute([$id_partie, $c]);
                }
                $gainTotal += gain_recolte($prod, $n, $vip) * $nb;
                ajouter_graines($pdo, $id_partie, $n, POTAGER_GRAINES_RECOLTE * $nb);
                compter_obtenues($pdo, $id_partie, $n, POTAGER_GRAINES_RECOLTE * $nb);
                ajouter_recolte($pdo, $id_partie, $n, $nb);
                $nbTotal += $nb;
                $niveauMax = max($niveauMax, $n);
            }
            $req = $pdo->prepare("UPDATE partie SET tokens = tokens + ? WHERE id_partie = ?");
            $req->execute([$gainTotal, $id_partie]);
            noter_score($pdo, $id_partie, $niveauMax);

            $info = $nbTotal . " plante" . ($nbTotal > 1 ? "s" : "") . " récoltée" . ($nbTotal > 1 ? "s" : "")
                  . " : +" . number_format($gainTotal, 0, ",", " ") . " tokens et +" . (POTAGER_GRAINES_RECOLTE * $nbTotal) . " graines.";

        } elseif ($action === "deplacer") {
            $mouvements = json_decode($_POST["mouvements"] ?? "[]", true);
            if (!is_array($mouvements) || !$mouvements || count($mouvements) > POTAGER_CASES) {
                throw new RuntimeException("Déplacement invalide.", 400);
            }
            $sources = [];
            $dests = [];
            foreach ($mouvements as $m) {
                $de = is_array($m) ? filter_var($m["de"] ?? null, FILTER_VALIDATE_INT) : false;
                $vers = is_array($m) ? filter_var($m["vers"] ?? null, FILTER_VALIDATE_INT) : false;
                if ($de === false || $vers === false || $de < 0 || $de >= POTAGER_CASES || $vers < 0 || $vers >= POTAGER_CASES
                    || isset($sources[$de]) || isset($dests[$vers])) {
                    throw new RuntimeException("Déplacement invalide.", 400);
                }
                $sources[$de] = $vers;
                $dests[$vers] = $de;
            }

            $req = $pdo->prepare("SELECT case_num, niveau, plante_a FROM potager_parcelle WHERE id_partie = ? FOR UPDATE");
            $req->execute([$id_partie]);
            $occupees = [];
            foreach ($req->fetchAll() as $l) {
                $occupees[(int) $l["case_num"]] = $l;
            }
            foreach ($sources as $de => $vers) {
                if (!isset($occupees[$de])) {
                    throw new RuntimeException("Il n'y a pas de plante sur une des cases choisies.", 400);
                }
            }
            foreach ($dests as $vers => $de) {
                if (isset($occupees[$vers]) && !isset($sources[$vers])) {
                    throw new RuntimeException("Une des cases d'arrivée est déjà occupée.", 400);
                }
            }

            $del = $pdo->prepare("DELETE FROM potager_parcelle WHERE id_partie = ? AND case_num = ?");
            foreach ($sources as $de => $vers) {
                $del->execute([$id_partie, $de]);
            }
            $ins = $pdo->prepare("INSERT INTO potager_parcelle (id_partie, case_num, niveau, plante_a) VALUES (?, ?, ?, ?)");
            foreach ($sources as $de => $vers) {
                $ins->execute([$id_partie, $vers, (int) $occupees[$de]["niveau"], $occupees[$de]["plante_a"]]);
            }
            $nb = count($sources);
            $info = $nb . " plante" . ($nb > 1 ? "s déplacées" : " déplacée") . ".";

        } elseif ($action === "vendre" || $action === "vendre_tout") {
            $total = 0;
            $nbVendues = 0;
            if ($action === "vendre") {
                if (!$niveau_ok) {
                    throw new RuntimeException("Vente invalide.", 400);
                }
                $req = $pdo->prepare("UPDATE potager_recolte SET quantite = quantite - 1
                                      WHERE id_partie = ? AND niveau = ? AND quantite >= 1");
                $req->execute([$id_partie, $niveau]);
                if ($req->rowCount() === 0) {
                    throw new RuntimeException("Tu n'as pas de plante de ce niveau dans ton panier.", 400);
                }
                $total = POTAGER_PIECES_PAR_NIVEAU[$niveau];
                $nbVendues = 1;
            } else {
                $req = $pdo->prepare("SELECT niveau, quantite FROM potager_recolte WHERE id_partie = ? AND quantite > 0 FOR UPDATE");
                $req->execute([$id_partie]);
                foreach ($req->fetchAll() as $l) {
                    $n = (int) $l["niveau"];
                    if (!isset(POTAGER_PIECES_PAR_NIVEAU[$n])) {
                        continue;
                    }
                    $total += POTAGER_PIECES_PAR_NIVEAU[$n] * (int) $l["quantite"];
                    $nbVendues += (int) $l["quantite"];
                }
                if ($nbVendues === 0) {
                    throw new RuntimeException("Ton panier est vide.", 400);
                }
                $req = $pdo->prepare("UPDATE potager_recolte SET quantite = 0 WHERE id_partie = ?");
                $req->execute([$id_partie]);
            }
            ajouter_pieces_flappy($pdo, $id_joueur, $total);
            $info = "Vendu : " . $nbVendues . " plante" . ($nbVendues > 1 ? "s" : "") . " = +" . $total . " pièce" . ($total > 1 ? "s" : "") . " Flappy.";

        } elseif ($action === "fusionner") {
            if (!$niveau_ok || $niveau >= POTAGER_NIVEAU_MAX) {
                throw new RuntimeException("Ce niveau ne peut pas être fusionné.", 400);
            }
            $req = $pdo->prepare("UPDATE potager_graine SET quantite = quantite - 2
                                  WHERE id_partie = ? AND niveau = ? AND quantite >= 2");
            $req->execute([$id_partie, $niveau]);
            if ($req->rowCount() === 0) {
                throw new RuntimeException("Il faut 2 graines du même niveau.", 400);
            }
            ajouter_graines($pdo, $id_partie, $niveau + 1, 1);
            compter_obtenues($pdo, $id_partie, $niveau + 1, 1);
            $info = "Fusion réussie : graine niveau " . ($niveau + 1) . " obtenue !";

        } elseif ($action === "boutique") {
            if (!$niveau_ok) {
                throw new RuntimeException("Achat invalide.", 400);
            }
            if ($niveau > 1 && total_obtenu($pdo, $id_partie, $niveau) < POTAGER_DEBLOCAGE) {
                throw new RuntimeException("Niveau pas encore débloqué.", 400);
            }
            $prix = prix_graine($prod, $niveau);
            if (!is_finite($prix)) {
                throw new RuntimeException("Prix trop élevé.", 400);
            }
            $req = $pdo->prepare("UPDATE partie SET tokens = tokens - ? WHERE id_partie = ? AND tokens >= ?");
            $req->execute([$prix, $id_partie, $prix]);
            if ($req->rowCount() === 0) {
                throw new RuntimeException("Pas assez de tokens.", 400);
            }
            ajouter_graines($pdo, $id_partie, $niveau, 1);
            $info = "Graine niveau " . $niveau . " achetée.";

        } elseif ($action !== "etat") {
            throw new RuntimeException("Action inconnue.", 400);
        }

        $etat = etat_potager($pdo, $id_partie, $id_joueur, $prod);
        $pdo->commit();
        echo json_encode(["etat" => $etat, "info" => $info]);
        exit;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException) {
            http_response_code(500);
            echo json_encode(["erreur" => $e->getCode() === "42S02"
                ? "Table manquante : lance potager_shop.sql dans phpMyAdmin."
                : "Erreur base de données : " . $e->getMessage()]);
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
    <title>Potager - BTSClickeur</title>
    <script src="sons.js"></script>
    <style>
        @import url('https://fonts.googleapis.com/css2?family=Press+Start+2P&display=swap');
        * { box-sizing: border-box; }
        body { margin: 0; padding: 12px 14px 32px; background: #0a0b10; color: #e2e8f0;
               font-family: 'Press Start 2P', monospace; text-align: center; line-height: 1.5; }
        .page { max-width: 1120px; margin: 0 auto; }
        .header-crt { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; margin-bottom: 14px; }
        .header-crt a, .btn-crt { color: #38bdf8; text-decoration: none; background: #141926; border: 2px solid #334155; padding: 8px 12px;
               border-radius: 8px; font-family: inherit; font-size: .65rem; cursor: pointer; }
        .header-crt a:hover, .btn-crt:hover:not(:disabled) { border-color: #38bdf8; }
        .btn-crt:disabled { opacity: .4; cursor: default; }
        .btn-crt.actif { border-color: #facc15; color: #facc15; }
        h1 { color: #4ade80; text-shadow: 2px 0 #ef4444, -2px 0 #38bdf8; font-size: 1rem; margin: 0; }
        h2 { font-size: .62rem; margin: 0 0 10px; color: #e2e8f0; }
        .message-bloc { background: #121724; border: 3px solid #2e3a52; border-radius: 16px; padding: 22px; font-size: .7rem; }
        .px { image-rendering: pixelated; shape-rendering: crispEdges; display: inline-block; vertical-align: middle; flex-shrink: 0; }

        .barre { display: flex; flex-wrap: wrap; justify-content: center; align-items: center; gap: 10px; margin-bottom: 14px; }
        .compteur { display: inline-flex; align-items: center; gap: 8px; background: #121724; border: 3px solid #2e3a52; border-radius: 10px;
                    padding: 9px 12px; font-size: .6rem; color: #facc15; }
        .btn-recolte { color: #fff; background: #166534; border-color: #4ade80 !important; box-shadow: 0 4px 0 #052e16; }
        .btn-recolte:active:not(:disabled) { transform: translateY(3px); box-shadow: 0 1px 0 #052e16; }

        #zone { display: grid; grid-template-columns: minmax(300px, 520px) 1fr; gap: 16px; align-items: start; justify-content: center; }
        .colonne { display: flex; flex-direction: column; gap: 12px; text-align: left; }
        .groupe { background: #121724; border: 3px solid #2e3a52; border-radius: 16px; padding: 12px; }

        /* Télé CRT autour du potager */
        .tv-boitier { background: linear-gradient(145deg, #2b2d38, #181a22); padding: 14px; border-radius: 26px; border: 4px solid #3f4454;
               box-shadow: 0 20px 45px rgba(0,0,0,.85), inset 0 2px 6px rgba(255,255,255,.12); }
        .tv-ecran { position: relative; border-radius: 20px; overflow: hidden; border: 6px solid #090a0f; background: #0b1120; padding: 12px; }
        .crt-overlay { position: absolute; inset: 0; pointer-events: none; z-index: 5;
               background: linear-gradient(rgba(18,16,16,0) 50%, rgba(0,0,0,.34) 50%), radial-gradient(circle at center, transparent 68%, rgba(0,0,0,.45) 100%);
               background-size: 100% 4px, 100% 100%; box-shadow: inset 0 0 24px rgba(56,189,248,.14); animation: flicker .14s infinite alternate; }
        .crt-overlay.off { display: none; }
        @keyframes flicker { from { opacity: .94; } to { opacity: 1; } }
        @media (prefers-reduced-motion: reduce) { .crt-overlay { animation: none; } .etal.attend { animation: none; } }
        .tv-bas { display: flex; justify-content: space-between; padding: 10px 8px 0; font-size: .5rem; color: #94a3b8; }
        .led { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #22c55e; box-shadow: 0 0 10px #22c55e; margin-right: 6px; }

        #grille { display: grid; grid-template-columns: repeat(5, 1fr); gap: 6px; }
        .case { aspect-ratio: 1; position: relative; display: flex; flex-direction: column; align-items: center; justify-content: flex-end;
                background: #2a1d12; border: 3px solid #3d2a18; border-radius: 4px; overflow: hidden; user-select: none; -webkit-user-select: none;
                box-shadow: inset 0 -6px 0 rgba(0,0,0,.28); }
        .case.occupee { touch-action: none; cursor: grab; }
        .case.survol { border-color: #4ade80; background: #33492a; }
        .case.refus { border-color: #ef4444; background: #4a2020; }
        .case.mure { border-color: #facc15; box-shadow: inset 0 0 14px rgba(250,204,21,.45); cursor: pointer; }
        .case.choisie { outline: 3px dashed #38bdf8; outline-offset: -3px; }
        .case.choisie::after { content: "✔"; position: absolute; top: 2px; right: 4px; font-size: .55rem; color: #38bdf8; }
        .case .niv { font-size: .42rem; color: #e2e8f0; text-shadow: 1px 1px 0 #000; padding-bottom: 2px; z-index: 1; }
        .case .temps { font-size: .42rem; color: #94a3b8; z-index: 1; }
        .case.mure .temps { color: #facc15; }
        .case .plus { position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); color: #4a3622; font-size: .9rem; }
        .case .px { width: 70%; height: auto; position: absolute; top: 4px; left: 15%; }
        .prog { position: absolute; left: 0; bottom: 0; height: 5px; background: #4ade80; }

        .graines, .fruits { display: flex; flex-wrap: wrap; gap: 6px; }
        .rang { margin-bottom: 10px; }
        .label { font-size: .46rem; color: #94a3b8; margin-bottom: 5px; }
        .graine, .fruit { width: 38px; height: 38px; display: flex; align-items: center; justify-content: center; background: #0f1422;
                border: 2px solid #334155; border-radius: 6px; cursor: grab; touch-action: none; user-select: none; -webkit-user-select: none; position: relative; }
        .graine .px, .fruit .px { width: 26px; height: 26px; }
        .graine.tenue, .fruit.tenue { opacity: .35; }
        .graine.cible { outline: 3px solid #fff; outline-offset: 2px; }
        .graine b, .fruit b { position: absolute; right: 1px; bottom: -1px; font-size: .4rem; font-weight: normal; color: #fff; text-shadow: 1px 1px 0 #000; }
        .fantome { position: fixed; z-index: 100; pointer-events: none; transform: translate(-50%, -50%); width: 46px; height: 46px; opacity: .92; }
        .fantome .px { width: 100%; height: 100%; }
        .fantome em { position: absolute; right: -10px; bottom: -8px; background: #38bdf8; color: #06121a; border-radius: 8px; font-style: normal; font-size: .5rem; padding: 2px 5px; }

        /* Étal du marché (zone de dépôt pour vendre) */
        .etal { border: 3px solid #ca8a04; border-radius: 12px; background: #1a1409; padding: 0 10px 10px; overflow: hidden; text-align: center; }
        .etal .auvent { height: 18px; margin: 0 -10px 10px; background: repeating-linear-gradient(90deg, #ef4444 0 16px, #f8fafc 16px 32px); border-bottom: 3px solid #7f1d1d; }
        .etal.survol { border-color: #4ade80; background: #14291a; box-shadow: 0 0 18px rgba(74,222,128,.55); }
        .etal.attend { animation: pulse 0.9s infinite alternate; }
        @keyframes pulse { from { box-shadow: 0 0 0 rgba(250,204,21,0); } to { box-shadow: 0 0 16px rgba(250,204,21,.6); } }
        .etal.vente { animation: flashvente .45s; }
        @keyframes flashvente { 0% { background: #365314; } 100% { background: #1a1409; } }
        .etal-titre { font-size: .62rem; color: #facc15; margin-bottom: 6px; }
        .etal-aide { font-size: .44rem; color: #94a3b8; margin-bottom: 8px; }
        .prix-grille { display: grid; grid-template-columns: 1fr 1fr; gap: 4px 10px; font-size: .46rem; text-align: left; margin-bottom: 10px; }
        .prix-grille span { display: flex; justify-content: space-between; align-items: center; gap: 4px; color: #cbd5e1; }
        .prix-grille b { color: #facc15; font-weight: normal; display: inline-flex; align-items: center; gap: 3px; }

        .article { display: flex; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 7px; font-size: .5rem; }
        .article button { font-family: inherit; font-size: .5rem; color: #facc15; background: #141926; border: 2px solid #334155; border-radius: 6px; padding: 7px 8px; cursor: pointer; }
        .article button:hover:not(:disabled) { border-color: #facc15; }
        .article button:disabled { opacity: .4; cursor: default; }
        .vide-txt { font-size: .5rem; color: #64748b; }
        #message { min-height: 2.4em; margin-top: 14px; color: #facc15; font-size: .6rem; }
        .aide { font-size: .48rem; color: #64748b; line-height: 1.8; }
        @media (max-width: 860px) { #zone { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="page">
    <div class="header-crt">
        <a href="index.php">← RETOUR AU JEU</a>
        <h1>POTAGER BTS</h1>
        <button type="button" class="btn-crt" id="toggle-crt">CRT : ON</button>
    </div>

<?php if (!$mj): ?>
    <div class="message-bloc">Ce mini-jeu n'est pas installé dans la table <b>minijeu</b>.</div>
<?php elseif (!$mj["debloque"]): ?>
    <div class="message-bloc">🔒 MINI-JEU VERROUILLÉ<br><br>Possède <b><?= (int) $mj["quantite_min"] ?> × <?= htmlspecialchars($mj["usine_nom"]) ?></b>
       (tu en as <?= (int) $mj["possede"] ?>) dans la partie en cours.</div>
<?php else: ?>
    <div class="barre">
        <div class="compteur"><span id="ico-token"></span> <span id="tokens">-</span> TOKENS</div>
        <div class="compteur"><span id="ico-piece"></span> <span id="pieces">-</span> PIÈCES FLAPPY</div>
        <button type="button" class="btn-crt btn-recolte" id="btn-tout" disabled>🌾 TOUT RÉCOLTER</button>
        <button type="button" class="btn-crt" id="btn-select">SÉLECTION : OFF</button>
    </div>

    <div id="zone">
        <div>
            <div class="tv-boitier">
                <div class="tv-ecran">
                    <div id="grille"></div>
                    <div class="crt-overlay" id="crt-overlay"></div>
                </div>
                <div class="tv-bas"><span><span class="led"></span>PARCELLES</span><span id="stat-parcelles">0/25</span></div>
            </div>
            <p class="aide">GLISSE UNE GRAINE SUR UNE CASE POUR LA PLANTER · MAJ + CLIC (OU BOUTON SÉLECTION) POUR CHOISIR PLUSIEURS PLANTES, PUIS GLISSE-LES · ÉCHAP POUR DÉSÉLECTIONNER</p>
        </div>

        <div class="colonne">
            <div class="etal" id="etal" data-drop="shop">
                <div class="auvent"></div>
                <div class="etal-titre">🪙 MARCHÉ AUX PIÈCES</div>
                <div class="etal-aide">DÉPOSE UNE PLANTE DU PANIER ICI POUR LA VENDRE CONTRE DES PIÈCES FLAPPY</div>
                <div class="prix-grille" id="prix-grille"></div>
                <button type="button" class="btn-crt" id="btn-vendre-tout" disabled>TOUT VENDRE</button>
            </div>
            <div class="groupe">
                <h2>🧺 PANIER DE RÉCOLTE</h2>
                <div id="panier"></div>
            </div>
            <div class="groupe">
                <h2>🌰 GRAINES</h2>
                <div id="inventaire"></div>
            </div>
            <div class="groupe">
                <h2>🛒 BOUTIQUE DE GRAINES</h2>
                <div id="boutique"></div>
            </div>
        </div>
    </div>
    <div id="message"></div>

    <script>
        const NB_CASES = <?= POTAGER_CASES ?>, COLS = <?= POTAGER_COLONNES ?>, NIVEAU_MAX = <?= POTAGER_NIVEAU_MAX ?>, DEBLOCAGE = <?= POTAGER_DEBLOCAGE ?>, MAX_AFFICHEES = 14;
        const LIGNES = NB_CASES / COLS;
        const COULEURS = ["", "#c9a06b", "#8fd16a", "#58c6f0", "#c58bff", "#ffc14d", "#ff7a93", "#4de0c0", "#ff8c42", "#e8e8e8", "#ffe600"];

        const CLE_FORMAT_COURT = "bts_format_court_" + <?= json_encode($_SESSION["pseudo"] ?? "") ?>;
        const formatCourtActif = localStorage.getItem(CLE_FORMAT_COURT) !== "0";
        const ECHELLES_NOMBRES = [
            { seuil: 1e30, sing: "quintillion",  plur: "quintillions" },
            { seuil: 1e27, sing: "quadrilliard", plur: "quadrilliards" },
            { seuil: 1e24, sing: "quadrillion",  plur: "quadrillions" },
            { seuil: 1e21, sing: "trilliard",    plur: "trilliards" },
            { seuil: 1e18, sing: "trillion",     plur: "trillions" },
            { seuil: 1e15, sing: "billiard",     plur: "billiards" },
            { seuil: 1e12, sing: "billion",      plur: "billions" },
            { seuil: 1e9,  sing: "milliard",     plur: "milliards" },
            { seuil: 1e6,  sing: "million",      plur: "millions" }
        ];
        function fr(n) {
            const num = Math.floor(Number(n));
            if (!Number.isFinite(num)) return "0";
            const abs = Math.abs(num);
            if (formatCourtActif && abs >= 1e6) {
                for (const echelle of ECHELLES_NOMBRES) {
                    if (abs >= echelle.seuil) {
                        const val = num / echelle.seuil;
                        const mot = Math.abs(val) < 2 ? echelle.sing : echelle.plur;
                        return val.toLocaleString("fr-FR", { minimumFractionDigits: 0, maximumFractionDigits: 2 }) + " " + mot;
                    }
                }
            }
            return num.toLocaleString("fr-FR");
        }

        // ---------- Sprites pixel art ----------
        // g/G = feuilles, s/S = tige, d/D = terre, f/F = couleur du niveau, h = reflet, k = contour, y/Y = or
        const PAL = { g: "#4ade80", G: "#15803d", s: "#a16207", S: "#713f12", d: "#5b3a1e", D: "#3b2412",
                      k: "#111827", h: "#fffbe6", y: "#facc15", Y: "#ca8a04" };
        const SPRITES = {
            pousse: ["............", "............", "............", "............", "............", "............",
                     "...gg..gg...", "..gGGggGGg..", "...gGGGGg...", ".....sS.....", ".....sS.....", "..dddddddd.."],
            tige:   ["............", "............", "....gg......", "...gGGg.gg..", "..gGGGggGGg.", "...ggGGGGg..",
                     ".gg..gGGg...", "gGGg..sS.gg.", ".gGGg.sS.gGg", "..ggGgsSgGg.", ".....sS.....", "..dddddddd.."],
            mure:   ["....ffff....", "...ffhhff...", "...ffffff...", "....ffff....", "..gg.sS.gg..", ".gGGgsSgGGg.",
                     "..gGGgSGGg..", "...ggsSgg...", ".....sS.....", ".....sS.....", "..gg.sS.gg..", "..dddddddd.."],
            graine: ["...kk...", "..kffk..", ".kfhffk.", ".kffffk.", ".kffffk.", "..kFFk..", "...kk...", "........"],
            fruit:  ["....sg....", "....sgg...", "..ffffff..", ".ffhhffff.", ".ffhfffff.", ".fffffffF.", ".fffffffF.", "..ffffFF..", "...FFFF...", ".........."],
            piece:  ["..kkkk..", ".kyyyyk.", "kyyhhyyk", "kyhyyyYk", "kyhyyyYk", "kyyyyYYk", ".kYYYYk.", "..kkkk.."],
            token:  ["..kkkk..", ".kyyyyk.", "kyhhyyyk", "kyhyyyYk", "kyyyyYYk", "kyyyYYYk", ".kYYYYk.", "..kkkk.."]
        };
        function assombrir(hex) {
            const n = parseInt(hex.slice(1), 16);
            const c = v => Math.max(0, Math.floor(v * 0.65)).toString(16).padStart(2, "0");
            return "#" + c(n >> 16) + c((n >> 8) & 255) + c(n & 255);
        }
        const cacheSprites = {};
        function sprite(nom, niveau = 1) {
            const cle = nom + niveau;
            if (cacheSprites[cle]) return cacheSprites[cle];
            const couleur = COULEURS[niveau] || "#c9a06b";
            const pal = Object.assign({ f: couleur, F: assombrir(couleur) }, PAL);
            const lignes = SPRITES[nom], h = lignes.length, w = lignes[0].length;
            let rects = "";
            lignes.forEach((ligne, y) => {
                let x = 0;
                while (x < w) {
                    const ch = ligne[x];
                    if (ch === "." || !pal[ch]) { x++; continue; }
                    let l = 1;
                    while (x + l < w && ligne[x + l] === ch) l++;
                    rects += '<rect x="' + x + '" y="' + y + '" width="' + l + '" height="1" fill="' + pal[ch] + '"/>';
                    x += l;
                }
            });
            const html = '<svg class="px" viewBox="0 0 ' + w + " " + h + '" shape-rendering="crispEdges">' + rects + "</svg>";
            cacheSprites[cle] = html;
            return html;
        }
        document.getElementById("ico-piece").innerHTML = sprite("piece").replace('class="px"', 'class="px" width="18" height="18"');
        document.getElementById("ico-token").innerHTML = sprite("token").replace('class="px"', 'class="px" width="18" height="18"');
        const petitePiece = sprite("piece").replace('class="px"', 'class="px" width="12" height="12"');

        // ---------- État ----------
        let etat = { graines: {}, recolte: {}, cases: [], boutique: [], tokens: 0, pieces: 0, prix_pieces: {} };
        let recuLe = Date.now(), occupe = false, drag = null, pending = null, modeSelection = false;
        const selection = new Set();
        const invEl = document.getElementById("inventaire");
        const panierEl = document.getElementById("panier");
        const grilleEl = document.getElementById("grille");
        const boutiqueEl = document.getElementById("boutique");
        const etalEl = document.getElementById("etal");
        const msgEl = document.getElementById("message");
        const btnTout = document.getElementById("btn-tout");
        const btnSelect = document.getElementById("btn-select");
        const btnVendreTout = document.getElementById("btn-vendre-tout");
        const cellules = [];

        for (let i = 0; i < NB_CASES; i++) {
            const c = document.createElement("div");
            c.className = "case";
            c.dataset.drop = "case";
            c.dataset.case = i;
            grilleEl.appendChild(c);
            cellules.push(c);
        }

        const parCase = i => etat.cases.find(x => x.case === i);
        const resteSec = c => Math.max(0, c.reste - (Date.now() - recuLe) / 1000);
        const caseOccupee = i => !!parCase(i);

        function majCases() {
            let nbMures = 0;
            cellules.forEach((el, i) => {
                const c = parCase(i);
                let html = '<span class="plus">+</span>', mure = false, pousse = false;
                if (c) {
                    const reste = resteSec(c);
                    const ratio = 1 - reste / c.duree;
                    if (reste <= 0) {
                        mure = true; nbMures++;
                        html = sprite("mure", c.niveau) + '<span class="niv">NV ' + c.niveau + '</span><span class="temps">RÉCOLTER !</span>';
                    } else {
                        pousse = true;
                        const s = Math.ceil(reste);
                        html = sprite(ratio < 0.34 ? "pousse" : "tige", c.niveau) + '<span class="niv">NV ' + c.niveau + '</span><span class="temps">' +
                               Math.floor(s / 60) + ":" + String(s % 60).padStart(2, "0") + '</span><div class="prog" style="width:' + (ratio * 100).toFixed(1) + '%"></div>';
                    }
                }
                if (el.dataset.html !== html) { el.innerHTML = html; el.dataset.html = html; }
                el.classList.toggle("occupee", !!c);
                el.classList.toggle("mure", mure);
                el.classList.toggle("choisie", !!c && selection.has(i));
            });
            document.getElementById("stat-parcelles").textContent = etat.cases.length + "/" + NB_CASES;
            btnTout.disabled = occupe || nbMures === 0;
            btnTout.textContent = nbMures ? "🌾 TOUT RÉCOLTER (" + nbMures + ")" : "🌾 TOUT RÉCOLTER";
        }

        function rendreInventaire() {
            invEl.innerHTML = "";
            for (let n = 1; n <= NIVEAU_MAX; n++) {
                const qte = etat.graines[n] || 0;
                if (qte <= 0) continue;
                const rang = document.createElement("div");
                rang.className = "rang";
                rang.innerHTML = '<div class="label">NIVEAU ' + n + " · " + qte + '</div>';
                const liste = document.createElement("div");
                liste.className = "graines";
                for (let k = 0; k < Math.min(qte, MAX_AFFICHEES); k++) {
                    const g = document.createElement("div");
                    g.className = "graine";
                    g.dataset.drop = "graine";
                    g.dataset.niveau = n;
                    g.innerHTML = sprite("graine", n) + "<b>" + n + "</b>";
                    liste.appendChild(g);
                }
                rang.appendChild(liste);
                invEl.appendChild(rang);
            }
            if (!invEl.children.length) invEl.innerHTML = '<span class="vide-txt">AUCUNE GRAINE.</span>';
        }

        function rendrePanier() {
            panierEl.innerHTML = "";
            let total = 0;
            for (let n = 1; n <= NIVEAU_MAX; n++) {
                const qte = etat.recolte[n] || 0;
                if (qte <= 0) continue;
                total += qte;
                const rang = document.createElement("div");
                rang.className = "rang";
                rang.innerHTML = '<div class="label">NIVEAU ' + n + " · " + qte + " · " + (etat.prix_pieces[n] || 0) + " 🪙 PIÈCE</div>";
                const liste = document.createElement("div");
                liste.className = "fruits";
                for (let k = 0; k < Math.min(qte, MAX_AFFICHEES); k++) {
                    const f = document.createElement("div");
                    f.className = "fruit";
                    f.dataset.niveau = n;
                    f.innerHTML = sprite("fruit", n) + "<b>" + n + "</b>";
                    liste.appendChild(f);
                }
                rang.appendChild(liste);
                panierEl.appendChild(rang);
            }
            if (!total) panierEl.innerHTML = '<span class="vide-txt">PANIER VIDE : RÉCOLTE DES PLANTES MÛRES.</span>';
            btnVendreTout.disabled = occupe || total === 0;
        }

        function rendrePrix() {
            const g = document.getElementById("prix-grille");
            let html = "";
            for (let n = 1; n <= NIVEAU_MAX; n++) {
                html += "<span>NV " + n + "<b>" + (etat.prix_pieces[n] || 0) + petitePiece + "</b></span>";
            }
            g.innerHTML = html;
        }

        function rendreBoutique() {
            document.getElementById("tokens").textContent = fr(etat.tokens);
            document.getElementById("pieces").textContent = fr(etat.pieces);
            boutiqueEl.innerHTML = "";
            etat.boutique.forEach(a => {
                const ligne = document.createElement("div");
                ligne.className = "article";
                const nom = document.createElement("span");
                nom.textContent = (a.debloque ? "🌰" : "🔒") + " NV " + a.niveau + (a.debloque ? "" : " (" + a.obtenu + "/" + DEBLOCAGE + ")");
                const b = document.createElement("button");
                b.textContent = fr(a.prix);
                b.disabled = !a.debloque || etat.tokens < a.prix;
                b.addEventListener("click", () => appel("boutique", { niveau: a.niveau }));
                ligne.append(nom, b);
                boutiqueEl.appendChild(ligne);
            });
        }

        function toutRendre() {
            for (const i of [...selection]) if (!caseOccupee(i)) selection.delete(i);
            rendreInventaire();
            rendrePanier();
            rendrePrix();
            rendreBoutique();
            majCases();
            majBoutonSelection();
        }

        function majBoutonSelection() {
            btnSelect.textContent = "SÉLECTION : " + (modeSelection ? "ON" : "OFF") + (selection.size ? " (" + selection.size + ")" : "");
            btnSelect.classList.toggle("actif", modeSelection || selection.size > 0);
        }

        async function appel(action, params) {
            if (occupe) return;
            occupe = true;
            btnTout.disabled = true;
            let ok = false, data = {};
            try {
                const r = await fetch("potager.php", { method: "POST", body: new URLSearchParams({ action, ...(params || {}) }) });
                data = await r.json().catch(() => ({}));
                ok = r.ok;
            } catch (e) {
                data = { erreur: "Connexion impossible." };
            }
            occupe = false;
            if (!ok) {
                Son.jouer("erreur");
                msgEl.textContent = (data.erreur || "Erreur.").toUpperCase();
                majCases();
                return;
            }
            if (action === "planter") Son.jouer("planter");
            else if (action === "recolter" || action === "tout_recolter") Son.jouer("recolter");
            else if (action === "fusionner") Son.jouer("fusion");
            else if (action === "boutique") Son.jouer("achat");
            else if (action === "vendre" || action === "vendre_tout") {
                Son.jouer("vente");
                etalEl.classList.remove("vente"); void etalEl.offsetWidth; etalEl.classList.add("vente");
            } else if (action === "deplacer") { Son.jouer("cable"); selection.clear(); }

            etat = data.etat;
            recuLe = Date.now();
            if (data.info) msgEl.textContent = data.info.toUpperCase();
            toutRendre();
        }

        // ---------- Glisser-déposer ----------
        function cibleSous(x, y) {
            const e = document.elementFromPoint(x, y);
            return e ? e.closest("[data-drop]") : null;
        }
        function nettoyerSurvol() {
            document.querySelectorAll(".survol, .refus, .graine.cible").forEach(e => e.classList.remove("survol", "refus", "cible"));
        }

        // Calcule les déplacements d'un groupe de plantes en gardant leur disposition relative
        function calculerMouvements(groupe, ancre, destAncre) {
            const dr = Math.floor(destAncre / COLS) - Math.floor(ancre / COLS);
            const dc = (destAncre % COLS) - (ancre % COLS);
            const set = new Set(groupe);
            const mouvements = [];
            let ok = true;
            groupe.forEach(c => {
                const r = Math.floor(c / COLS) + dr, col = (c % COLS) + dc;
                if (r < 0 || r >= LIGNES || col < 0 || col >= COLS) { ok = false; return; }
                const vers = r * COLS + col;
                if (caseOccupee(vers) && !set.has(vers)) ok = false;
                mouvements.push({ de: c, vers });
            });
            return { ok, mouvements, identique: dr === 0 && dc === 0 };
        }

        function demarrerDrag(infos, e, visuelHtml, badge) {
            const fantome = document.createElement("div");
            fantome.className = "fantome";
            fantome.innerHTML = visuelHtml + (badge ? "<em>×" + badge + "</em>" : "");
            fantome.style.left = e.clientX + "px";
            fantome.style.top = e.clientY + "px";
            document.body.appendChild(fantome);
            drag = Object.assign({ fantome }, infos);
            if (infos.type === "recolte") etalEl.classList.add("attend");
        }

        document.addEventListener("pointerdown", e => {
            if (occupe || drag || pending) return;
            const g = e.target.closest(".graine");
            const f = e.target.closest(".fruit");
            const c = e.target.closest(".case");
            if (g) {
                e.preventDefault();
                g.classList.add("tenue");
                demarrerDrag({ type: "graine", niveau: Number(g.dataset.niveau), source: g }, e, sprite("graine", Number(g.dataset.niveau)));
            } else if (f) {
                e.preventDefault();
                f.classList.add("tenue");
                demarrerDrag({ type: "recolte", niveau: Number(f.dataset.niveau), source: f }, e, sprite("fruit", Number(f.dataset.niveau)));
            } else if (c && caseOccupee(Number(c.dataset.case))) {
                e.preventDefault();
                pending = { case: Number(c.dataset.case), x: e.clientX, y: e.clientY, multi: e.shiftKey || modeSelection };
            }
        });

        document.addEventListener("pointermove", e => {
            if (pending && !drag && Math.hypot(e.clientX - pending.x, e.clientY - pending.y) > 6) {
                const groupe = selection.has(pending.case) ? [...selection].sort((a, b) => a - b) : [pending.case];
                const p = parCase(pending.case);
                demarrerDrag({ type: "plante", ancre: pending.case, groupe }, e, sprite(resteSec(p) <= 0 ? "mure" : "tige", p.niveau), groupe.length > 1 ? groupe.length : 0);
                pending = null;
            }
            if (!drag) return;
            drag.fantome.style.left = e.clientX + "px";
            drag.fantome.style.top = e.clientY + "px";
            nettoyerSurvol();
            const t = cibleSous(e.clientX, e.clientY);
            if (!t) return;
            if (drag.type === "graine") {
                if (t.dataset.drop === "case" && !caseOccupee(Number(t.dataset.case))) t.classList.add("survol");
                else if (t.dataset.drop === "graine" && t !== drag.source && Number(t.dataset.niveau) === drag.niveau && drag.niveau < NIVEAU_MAX) t.classList.add("cible");
            } else if (drag.type === "recolte") {
                if (t.dataset.drop === "shop") t.classList.add("survol");
            } else if (drag.type === "plante" && t.dataset.drop === "case") {
                const r = calculerMouvements(drag.groupe, drag.ancre, Number(t.dataset.case));
                r.mouvements.forEach(m => { if (m.vers >= 0 && m.vers < NB_CASES) cellules[m.vers].classList.add(r.ok ? "survol" : "refus"); });
            }
        });

        function finDrag(e) {
            if (pending) {
                // Simple clic (pas de glisser)
                const { case: i, multi } = pending;
                pending = null;
                if (multi) {
                    if (selection.has(i)) selection.delete(i); else selection.add(i);
                    majCases(); majBoutonSelection();
                } else {
                    const c = parCase(i);
                    if (c && resteSec(c) <= 0) appel("recolter", { case: i });
                }
                return;
            }
            if (!drag) return;
            const d = drag;
            drag = null;
            d.fantome.remove();
            if (d.source) d.source.classList.remove("tenue");
            etalEl.classList.remove("attend");
            nettoyerSurvol();
            const t = cibleSous(e.clientX, e.clientY);

            if (d.type === "plante") {
                if (!t || t.dataset.drop !== "case") return;
                const r = calculerMouvements(d.groupe, d.ancre, Number(t.dataset.case));
                if (r.identique) return;
                if (!r.ok) { Son.jouer("erreur"); msgEl.textContent = "DÉPLACEMENT IMPOSSIBLE : CASE OCCUPÉE OU HORS DU POTAGER."; return; }
                appel("deplacer", { mouvements: JSON.stringify(r.mouvements) });
                return;
            }
            if (!t) return;
            if (d.type === "graine") {
                if (t.dataset.drop === "case" && !caseOccupee(Number(t.dataset.case))) {
                    appel("planter", { case: t.dataset.case, niveau: d.niveau });
                } else if (t.dataset.drop === "graine" && t !== d.source && Number(t.dataset.niveau) === d.niveau) {
                    if (d.niveau >= NIVEAU_MAX) msgEl.textContent = "NIVEAU MAXIMUM ATTEINT.";
                    else appel("fusionner", { niveau: d.niveau });
                }
            } else if (d.type === "recolte" && t.dataset.drop === "shop") {
                appel("vendre", { niveau: d.niveau });
            }
        }
        document.addEventListener("pointerup", finDrag);
        document.addEventListener("pointercancel", () => {
            if (drag) { drag.fantome.remove(); if (drag.source) drag.source.classList.remove("tenue"); drag = null; etalEl.classList.remove("attend"); nettoyerSurvol(); }
            pending = null;
        });

        // Clic dans le vide : on désélectionne
        grilleEl.addEventListener("click", e => {
            const c = e.target.closest(".case");
            if (c && !caseOccupee(Number(c.dataset.case)) && selection.size) { selection.clear(); majCases(); majBoutonSelection(); }
        });
        document.addEventListener("keydown", e => {
            if (e.key === "Escape" && selection.size) { selection.clear(); majCases(); majBoutonSelection(); }
        });

        btnTout.addEventListener("click", () => appel("tout_recolter"));
        btnVendreTout.addEventListener("click", () => appel("vendre_tout"));
        btnSelect.addEventListener("click", () => {
            modeSelection = !modeSelection;
            if (!modeSelection) selection.clear();
            majCases(); majBoutonSelection();
        });

        // ---------- Filtre CRT ----------
        const CLE_CRT = "bts_potager_crt";
        const overlay = document.getElementById("crt-overlay");
        const btnCrt = document.getElementById("toggle-crt");
        let crtActif = localStorage.getItem(CLE_CRT) !== "0";
        function majCrt() {
            btnCrt.textContent = "CRT : " + (crtActif ? "ON" : "OFF");
            overlay.classList.toggle("off", !crtActif);
        }
        btnCrt.addEventListener("click", () => { crtActif = !crtActif; localStorage.setItem(CLE_CRT, crtActif ? "1" : "0"); majCrt(); });
        majCrt();

        setInterval(majCases, 500);
        toutRendre();
        appel("etat");
    </script>
<?php endif; ?>
</div>
</body>
</html>
