<?php
// Plafond de gain plausible, calculé côté serveur à partir de la base.
// Sert à empêcher un joueur d'envoyer un "delta" arbitraire à sauvegarder.php.
// Le plafond est volontairement généreux (frénésie ×7, clic surchargé ×15, ruée ×5,
// auto-clic rapide, bonus surprise) pour ne jamais gêner un joueur honnête.
require_once "bonus.php";
require_once "vip_helper.php";

const CLICS_MAX_PAR_SECONDE = 30;
const SURPRISE_MIN_INTERVALLE = 10; // on suppose au pire 1 surprise toutes les 10 s

function gain_max_par_seconde(PDO $pdo, int $id_joueur, int $id_partie): float {
    $bonus = bonus_joueur($pdo, $id_joueur);
    $vip = vip_bonus($pdo, $id_partie);

    // Améliorations achetées dans la partie
    $req = $pdo->prepare("SELECT a.bonus_type, a.bonus_valeur, a.id_usine, a.gain_ouvrier, a.delai_ouvrier
                          FROM acheter ac JOIN amelioration a ON a.id_amelioration = ac.id_amelioration
                          WHERE ac.id_partie = ?");
    $req->execute([$id_partie]);
    $A = ["prod" => 0.0, "clic" => 0.0, "clicProd" => 0.0, "flat" => 0.0, "usine" => []];
    $mineurs = 0.0; // tokens par seconde de base des mineurs
    foreach ($req->fetchAll() as $a) {
        $v = (float) $a["bonus_valeur"];
        switch ($a["bonus_type"]) {
            case "prod_mult":  $A["prod"] += $v; break;
            case "clic_plus":  $A["clic"] += $v; break;
            case "clic_prod":  $A["clicProd"] += $v; break;
            case "prod_flat":  $A["flat"] += $v; break;
            case "prod_usine": $A["usine"][(int) $a["id_usine"]] = ($A["usine"][(int) $a["id_usine"]] ?? 0.0) + $v; break;
        }
        if ($a["gain_ouvrier"] !== null) {
            $mineurs += (float) $a["gain_ouvrier"] / max(1, (int) $a["delai_ouvrier"]);
        }
    }

    // Production des usines
    $req = $pdo->prepare("SELECT u.id_usine, u.tokens_sec, p.quantite
                          FROM posseder p JOIN usine u ON u.id_usine = p.id_usine
                          WHERE p.id_partie = ?");
    $req->execute([$id_partie]);
    $total = $A["flat"];
    foreach ($req->fetchAll() as $l) {
        $mult = 1 + ($bonus["prod_usine"][(int) $l["id_usine"]] ?? 0) + ($A["usine"][(int) $l["id_usine"]] ?? 0);
        $total += (float) $l["tokens_sec"] * $mult * (int) $l["quantite"];
    }
    $multGlobal = (1 + $bonus["prod_mult"] + $A["prod"]) * 7 * $vip["mult_global"]; // ×7 = frénésie
    $prod = $total * $multGlobal;

    $prodMineurs = $mineurs * 5 * $vip["vitesse_mineurs"] * $vip["mult_global"]; // ×5 = ruée vers l'or

    $gainClic = (1 + $bonus["clic_plus"] + $A["clic"] + $prod * $A["clicProd"]) * 15 * $vip["clics_mult"]; // ×15 = clic surchargé
    $prodClics = $gainClic * CLICS_MAX_PAR_SECONDE;

    $surprise = max(250.0, $prod * 450) * (1 + $bonus["surprise_gain"]) / SURPRISE_MIN_INTERVALLE;

    return $prod + $prodMineurs + $prodClics + $surprise;
}
