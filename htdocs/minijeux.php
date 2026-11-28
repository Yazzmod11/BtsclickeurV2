<?php
// Réglages de la Chasse aux bugs (à ajuster pour équilibrer)
const BUGS_MANCHES = 5;          // nombre de bugs à trouver par session
const BUGS_DUREE = 15;           // secondes par bug
const BUGS_PAUSE = 180;          // secondes entre le début de deux sessions
const BUGS_GAIN_SECONDES = 5;    // un bug rapporte autant que 5 s de production
const BUGS_GAIN_MIN = 50;        // gain minimum par bug

// Réglages Trading crypto
const CRYPTO_TOURS = 6;          // nombre de ticks / tours de marché par session
const CRYPTO_PAUSE = 180;        // secondes entre deux sessions
const CRYPTO_GAIN_SECONDES = 12; // gain de base en secondes de production par bon trade
const CRYPTO_GAIN_MIN = 80;

// Réglages Potager
const POTAGER_PARCELLES = 6;     // nombre de parcelles à cultiver
const POTAGER_DUREE = 18;        // secondes par session
const POTAGER_PAUSE = 150;       // secondes entre deux sessions
const POTAGER_GAIN_SECONDES = 4; // par parcelle récoltée à maturité
const POTAGER_GAIN_MIN = 40;

// Réglages Câblage réseau
const CABLAGE_ETAPES = 5;        // nombre de réseaux / câbles à relier par session
const CABLAGE_DUREE = 20;        // secondes par étape
const CABLAGE_PAUSE = 180;       // secondes entre deux sessions
const CABLAGE_GAIN_SECONDES = 6; // par étape réussie
const CABLAGE_GAIN_MIN = 60;

// Infos d'un mini-jeu pour la partie en cours (possédé = nombre d'exemplaires de l'usine qui l'ouvre)
function minijeu_infos(PDO $pdo, int $id_partie, int $id_minijeu): ?array {
    $req = $pdo->prepare("SELECT m.*, u.nom AS usine_nom, COALESCE(p.quantite, 0) AS possede
                          FROM minijeu m
                          JOIN usine u ON u.id_usine = m.id_usine
                          LEFT JOIN posseder p ON p.id_usine = m.id_usine AND p.id_partie = ?
                          WHERE m.id_minijeu = ?");
    $req->execute([$id_partie, $id_minijeu]);
    $m = $req->fetch();
    if (!$m) {
        return null;
    }
    $m["debloque"] = (int) $m["possede"] >= (int) $m["quantite_min"];
    return $m;
}

// Production par seconde calculée côté serveur (usines + compétences).
// Les améliorations de la partie ne sont pas comptées : le gain des mini-jeux reste modeste.
function production_serveur(PDO $pdo, int $id_partie, array $bonus): float {
    $req = $pdo->prepare("SELECT u.id_usine, u.tokens_sec, p.quantite
                          FROM posseder p JOIN usine u ON u.id_usine = p.id_usine
                          WHERE p.id_partie = ?");
    $req->execute([$id_partie]);
    $total = 0.0;
    foreach ($req->fetchAll() as $l) {
        $mult = 1 + ($bonus["prod_usine"][(int) $l["id_usine"]] ?? 0);
        $total += (float) $l["tokens_sec"] * $mult * (int) $l["quantite"];
    }
    return $total * (1 + $bonus["prod_mult"]);
}
