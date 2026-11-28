<?php

function vip_catalogue(): array {
    return [
        "cafetiere_nucleaire" => [
            "categorie" => "Global & Carrière",
            "rarete" => "ARTEFACT BTS",
            "couleur" => "#f59e0b",
            "nom" => "Cafetière Nucléaire Salle B12",
            "desc" => "Expresso enrichi à l'uranium : production globale des usines ×5 et vitesse des mineurs de la Carrière ×4.",
            "prix" => 500e9,
            "prix_label" => "500 milliards tokens"
        ],
        "de_pipe_maths" => [
            "categorie" => "Mini-jeu : Casino",
            "rarete" => "LÉGENDAIRE",
            "couleur" => "#ef4444",
            "nom" => "Dé Pipé du Prof de Maths",
            "desc" => "Probabilités truquées : multiplicateur ×3 sur tous tes gains au Casino et +25 % de chance sur chaque tirage.",
            "prix" => 15e15,
            "prix_label" => "15 billiards tokens"
        ],
        "engrais_ogm_labo" => [
            "categorie" => "Mini-jeu : Potager",
            "rarete" => "LÉGENDAIRE",
            "couleur" => "#22c55e",
            "nom" => "Engrais OGM du Labo",
            "desc" => "Croissance mutante : les plantes poussent 4× plus vite (-75 % de temps) et rapportent ×5 tokens à la récolte.",
            "prix" => 250e15,
            "prix_label" => "250 billiards tokens"
        ],
        "algo_delit_initie" => [
            "categorie" => "Mini-jeu : Trading Crypto",
            "rarete" => "MYTHIQUE",
            "couleur" => "#ec4899",
            "nom" => "Algorithme de Délit d'Initié",
            "desc" => "Connexion fibre directe au serveur boursier : 0 % de frais d'achat/vente et +50 % de profit net sur chaque vente.",
            "prix" => 5e12,
            "prix_label" => "5 billions tokens"
        ],
        "manette_turbo_bde" => [
            "categorie" => "Flappy BTS & Arcade",
            "rarete" => "MYTHIQUE",
            "couleur" => "#a855f7",
            "nom" => "Manette Turbo Pucée du BDE",
            "desc" => "Overclocking arcade : ×5 pièces récoltées dans Flappy BTS, +2 boucliers gratuits par partie et aimant XXL.",
            "prix" => 100e12,
            "prix_label" => "100 billions tokens"
        ],
        "diplome_recteur" => [
            "categorie" => "CHEAT CODE ULTIME",
            "rarete" => "DIVIN · CHEAT",
            "couleur" => "#facc15",
            "nom" => "Diplôme Pré-Signé par le Recteur",
            "desc" => "Le Graal absolu du BTS : multiplie par ×10 tes clics, tes usines, tes pièces Flappy et tous les gains des mini-jeux.",
            "prix" => 25e18,
            "prix_label" => "25 trillions tokens"
        ]
    ];
}

if (!function_exists("catalogue_vip")) {
    function catalogue_vip(): array {
        return vip_catalogue();
    }
}

function vip_possedes(PDO $pdo, int $id_partie): array {
    if ($id_partie <= 0) {
        return [];
    }
    try {
        $chk = $pdo->query("SHOW TABLES LIKE 'partie_vip'")->fetchColumn();
        if (!$chk) {
            return [];
        }
        $req = $pdo->prepare("SELECT code_item FROM partie_vip WHERE id_partie = ?");
        $req->execute([$id_partie]);
        return $req->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (Throwable $ignored) {
        return [];
    }
}

function vip_bonus(PDO $pdo, int $id_partie): array {
    $clics = 1.0;
    $usines = 1.0;
    $carriere = 1.0;
    $casinoMult = 1.0;
    $casinoChance = 0.0;
    $potagerVitesse = 1.0;
    $potagerMult = 1.0;
    $cryptoFrais = 1.0;
    $cryptoProfit = 1.0;
    $flappyMult = 1.0;
    $flappyBoucliers = 0;
    $flappyAimant = 0;
    $minijeuxMult = 1.0;

    $items = vip_possedes($pdo, $id_partie);

    foreach ($items as $code) {
        switch ($code) {
            case "cafetiere_nucleaire":
                $usines *= 5.0;
                $carriere *= 4.0;
                break;
            case "de_pipe_maths":
                $casinoMult *= 3.0;
                $casinoChance += 0.25;
                break;
            case "engrais_ogm_labo":
                $potagerVitesse *= 4.0;
                $potagerMult *= 5.0;
                break;
            case "algo_delit_initie":
                $cryptoFrais = 0.0;
                $cryptoProfit *= 1.5;
                break;
            case "manette_turbo_bde":
                $flappyMult *= 5.0;
                $flappyBoucliers += 2;
                $flappyAimant += 90;
                break;
            case "diplome_recteur":
                $clics *= 10.0;
                $usines *= 10.0;
                $casinoMult *= 10.0;
                $potagerMult *= 10.0;
                $cryptoProfit *= 10.0;
                $flappyMult *= 10.0;
                $minijeuxMult *= 10.0;
                break;
        }
    }

    return [
        "clics_mult" => $clics,
        "usines_mult" => $usines,
        "carriere_mult" => $carriere,
        "mult_global" => $usines,
        "vitesse_mineurs" => $carriere,
        "casino_mult" => $casinoMult,
        "casino_chance" => $casinoChance,
        "potager_vitesse" => $potagerVitesse,
        "potager_mult" => $potagerMult,
        "crypto_frais_mult" => $cryptoFrais,
        "crypto_profit_mult" => $cryptoProfit,
        "flappy_mult" => $flappyMult,
        "flappy_boucliers" => $flappyBoucliers,
        "flappy_aimant" => $flappyAimant,
        "minijeux_mult" => $minijeuxMult,
        "clic" => $clics,
        "clics" => $clics,
        "clic_mult" => $clics,
        "usine" => $usines,
        "usines" => $usines,
        "usine_mult" => $usines,
        "mineur" => $carriere,
        "mineurs" => $carriere,
        "mineurs_mult" => $carriere,
        "items" => $items,
        "possedes" => $items
    ];
}