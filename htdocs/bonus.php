<?php
// Bonus du joueur, calculés côté serveur à partir de ses compétences débloquées.
function bonus_joueur(PDO $pdo, int $id_joueur): array {
    $b = [
        "clic_plus" => 0.0,      // tokens en plus par clic
        "prod_mult" => 0.0,      // % de production globale
        "cout_reduc" => 0.0,     // % de réduction sur les usines
        "depart" => 0.0,         // tokens au début de chaque partie
        "prestige_mult" => 0.0,  // % de points de prestige en plus au reset
        "surprise_freq" => 0.0,  // le bonus surprise apparaît plus souvent
        "surprise_gain" => 0.0,  // le bonus surprise rapporte plus
        "surprise_duree" => 0.0, // le bonus surprise reste plus longtemps
        "prod_usine" => []       // [id_usine => bonus de production de cette usine]
    ];
    $req = $pdo->prepare("SELECT c.bonus_type, c.id_usine, SUM(c.bonus_valeur)
                          FROM debloquer d JOIN competence c ON c.id_competence = d.id_competence
                          WHERE d.id_joueur = ? GROUP BY c.bonus_type, c.id_usine");
    $req->execute([$id_joueur]);
    foreach ($req->fetchAll(PDO::FETCH_NUM) as [$type, $id_usine, $valeur]) {
        if ($type === "prod_usine" && $id_usine !== null) {
            $b["prod_usine"][(int) $id_usine] = (float) $valeur;
        } elseif (isset($b[$type]) && !is_array($b[$type])) {
            $b[$type] += (float) $valeur;
        }
    }
    $b["cout_reduc"] = min($b["cout_reduc"], 0.5); // réduction plafonnée à 50 %
    $b["surprise_freq"] = min($b["surprise_freq"], 0.7);
    return $b;
}

// Prix de la prochaine usine : +15 % par achat, moins la réduction des compétences (en float pour éviter le dépassement 64 bits)
function cout_usine($cout_base, int $quantite, float $reduction): float {
    $cout = (float) $cout_base * pow(1.15, $quantite) * (1.0 - $reduction);
    if (!is_finite($cout)) {
        return INF;
    }
    return max(1.0, ceil($cout));
}

function texte_bonus(string $type, float $valeur, ?string $usine = null): string {
    switch ($type) {
        case "clic_plus":      return "+" . number_format($valeur, 0, ",", " ") . " token par clic";
        case "prod_mult":      return "+" . round($valeur * 100) . " % de production";
        case "prod_usine":     return "+" . round($valeur * 100) . " % de production de " . $usine;
        case "cout_reduc":     return "-" . round($valeur * 100) . " % sur le prix des usines";
        case "clic_prod":      return "Chaque clic rapporte " . round($valeur * 100) . " % de ta production par seconde";
        case "prod_flat":      return "+" . rtrim(rtrim(number_format($valeur, 1, ",", " "), "0"), ",") . " tokens par seconde";
        case "ouvrier":        return "Recrute un mineur dans la carrière";
        case "surprise_freq":  return "Le bonus surprise apparaît " . round($valeur * 100) . " % plus souvent";
        case "surprise_gain":  return "Le bonus surprise rapporte +" . round($valeur * 100) . " %";
        case "surprise_duree": return "Le bonus surprise reste +" . round($valeur * 100) . " % plus longtemps";
        case "depart":         return "Chaque partie commence avec " . number_format($valeur, 0, ",", " ") . " tokens";
        case "prestige_mult":  return "+" . round($valeur * 100) . " % de points de prestige au reset";
    }
    return "";
}