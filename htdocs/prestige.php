<?php
// Valeur totale d'une partie = tokens actuels + coût de toutes les usines achetées.
// C'est calculé côté serveur à partir de la base : le navigateur ne peut pas la falsifier.
function valeur_partie(PDO $pdo, int $id_partie, int $tokens): float {
    $req = $pdo->prepare("SELECT u.cout_base, p.quantite
                          FROM posseder p JOIN usine u ON u.id_usine = p.id_usine
                          WHERE p.id_partie = ?");
    $req->execute([$id_partie]);
    $valeur = $tokens;
    // Les améliorations achetées ont coûté des tokens : elles comptent aussi
    $req2 = $pdo->prepare("SELECT COALESCE(SUM(a.cout), 0)
                           FROM acheter ac JOIN amelioration a ON a.id_amelioration = ac.id_amelioration
                           WHERE ac.id_partie = ?");
    $req2->execute([$id_partie]);
    $valeur += (float) $req2->fetchColumn();
    foreach ($req->fetchAll() as $l) {
        for ($k = 0; $k < $l["quantite"]; $k++) {
            $valeur += ceil($l["cout_base"] * pow(1.15, $k));
        }
    }
    return $valeur;
}

// Points de prestige gagnés : même formule que l'affichage dans index.php
const SEUIL_RESET = 1000000;

function points_depuis_valeur(float $valeur, float $multiplicateur = 1.0): int {
    if ($valeur < SEUIL_RESET) {
        return 0;
    }
    return (int) floor($multiplicateur * pow($valeur / SEUIL_RESET, 1 / 3) + 1e-9);
}
