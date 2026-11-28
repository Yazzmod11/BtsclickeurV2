<?php
session_start();
if (!isset($_SESSION["id_joueur"])) {
    header("Location: connexion.php");
    exit;
}
require "db.php";
require "bonus.php";
require "vip_helper.php";

$idMoi = (int) $_SESSION["id_joueur"];

// 1. Récupère tous les joueurs + leur dernière partie active + nombre total de parties (resets)
$sqlJoueurs = "
    SELECT j.id_joueur,
           j.pseudo,
           j.points_prestige,
           p.id_partie,
           COALESCE(p.tokens, 0) AS tokens,
           (SELECT COUNT(*) FROM partie p2 WHERE p2.id_joueur = j.id_joueur) AS nb_parties
    FROM joueur j
    LEFT JOIN partie p ON p.id_partie = (
        SELECT MAX(p3.id_partie) FROM partie p3 WHERE p3.id_joueur = j.id_joueur
    )
";
$joueursBruts = $pdo->query($sqlJoueurs)->fetchAll();

// 2. Récupère toutes les usines possédées sur les parties actives
$usinesParPartie = [];
$reqUsines = $pdo->query("
    SELECT po.id_partie, po.id_usine, po.quantite, u.cout_base, u.tokens_sec
    FROM posseder po
    JOIN usine u ON u.id_usine = po.id_usine
    WHERE po.quantite > 0
");
foreach ($reqUsines->fetchAll() as $row) {
    $usinesParPartie[(int) $row["id_partie"]][] = $row;
}

// 3. Récupère toutes les améliorations achetées sur les parties actives
$ameliosParPartie = [];
$reqAmelios = $pdo->query("
    SELECT ac.id_partie, a.cout, a.bonus_type, a.bonus_valeur, a.id_usine
    FROM acheter ac
    JOIN amelioration a ON a.id_amelioration = ac.id_amelioration
");
foreach ($reqAmelios->fetchAll() as $row) {
    $ameliosParPartie[(int) $row["id_partie"]][] = $row;
}

// 4. Points de prestige déjà dépensés dans l'arbre de compétences par joueur
$prestigeDepenseParJoueur = [];
try {
    $reqComp = $pdo->query("
        SELECT d.id_joueur, COALESCE(SUM(c.cout_points), 0) AS depense
        FROM debloquer d
        JOIN competence c ON c.id_competence = d.id_competence
        GROUP BY d.id_joueur
    ");
    foreach ($reqComp->fetchAll() as $row) {
        $prestigeDepenseParJoueur[(int) $row["id_joueur"]] = (int) $row["depense"];
    }
} catch (PDOException $e) {
    // Table optionnelle
}

// 5. Meilleurs scores aux mini-jeux par joueur (toutes parties confondues)
$scoresMinijeux = [];
try {
    $reqMj = $pdo->query("
        SELECT p.id_joueur, j.id_minijeu, MAX(j.meilleur_score) AS best
        FROM jouer j
        JOIN partie p ON p.id_partie = j.id_partie
        GROUP BY p.id_joueur, j.id_minijeu
    ");
    foreach ($reqMj->fetchAll() as $row) {
        $scoresMinijeux[(int) $row["id_joueur"]][(int) $row["id_minijeu"]] = (int) $row["best"];
    }
} catch (PDOException $e) {
    // Table optionnelle
}

// Détermine le Tier d'un joueur selon son score de puissance globale
function calculer_tier(float $prodSec, int|float $valeurTotale, int|float $prestigeTotal): array {
    $scorePuissance = $prodSec * 25 + $valeurTotale / 500 + $prestigeTotal * 1500;

    if ($scorePuissance >= 5000000 || $prestigeTotal >= 100) {
        return ["code" => "legende", "label" => "👑 Légende BTS", "couleur" => "#ff5d8f"];
    }
    if ($scorePuissance >= 750000 || $prestigeTotal >= 35) {
        return ["code" => "fullstack", "label" => "💎 Full-Stack", "couleur" => "#4cc9f0"];
    }
    if ($scorePuissance >= 120000 || $prestigeTotal >= 12) {
        return ["code" => "architecte", "label" => "🥇 Architecte", "couleur" => "#ffc857"];
    }
    if ($scorePuissance >= 20000 || $prestigeTotal >= 3) {
        return ["code" => "adminsys", "label" => "🥈 Admin Sys", "couleur" => "#cbd5e1"];
    }
    if ($scorePuissance >= 2500 || $valeurTotale >= 1500) {
        return ["code" => "junior", "label" => "🥉 Dev Junior", "couleur" => "#cd7f32"];
    }
    return ["code" => "stagiaire", "label" => "🪵 Stagiaire", "couleur" => "#8f9bb0"];
}

// 6. Calcul des statistiques complètes de chaque joueur
$classement = [];
foreach ($joueursBruts as $j) {
    $idJ = (int) $j["id_joueur"];
    $idP = $j["id_partie"] !== null ? (int) $j["id_partie"] : 0;
    $tokens = (float) $j["tokens"];
    $pointsDispo = (int) $j["points_prestige"];
    $pointsDepenses = $prestigeDepenseParJoueur[$idJ] ?? 0;
    $prestigeTotal = $pointsDispo + $pointsDepenses;
    $resets = max(0, (int) $j["nb_parties"] - 1);

    $bonus = bonus_joueur($pdo, $idJ);

    $amelioProdMult = 0.0;
    $amelioFlat = 0.0;
    $amelioUsine = [];
    $coutAmelios = 0.0;

    foreach ($ameliosParPartie[$idP] ?? [] as $a) {
        $coutAmelios += (float) $a["cout"];
        $val = (float) $a["bonus_valeur"];
        switch ($a["bonus_type"]) {
            case "prod_mult":
                $amelioProdMult += $val;
                break;
            case "prod_flat":
                $amelioFlat += $val;
                break;
            case "prod_usine":
                $uId = (int) $a["id_usine"];
                $amelioUsine[$uId] = ($amelioUsine[$uId] ?? 0.0) + $val;
                break;
        }
    }

    $totalBrut = 0.0;
    $totalUsines = 0;
    $valeurUsines = 0.0;

    foreach ($usinesParPartie[$idP] ?? [] as $u) {
        $uId = (int) $u["id_usine"];
        $qte = (int) $u["quantite"];
        $base = (float) $u["cout_base"];
        $tSec = (float) $u["tokens_sec"];

        $multUsine = 1.0 + ($bonus["prod_usine"][$uId] ?? 0.0) + ($amelioUsine[$uId] ?? 0.0);
        $totalBrut += $tSec * $multUsine * $qte;
        $totalUsines += $qte;

        for ($k = 0; $k < $qte; $k++) {
            $valeurUsines += ceil($base * pow(1.15, $k));
        }
    }

    $prodSec = ($totalBrut + $amelioFlat) * (1.0 + $bonus["prod_mult"] + $amelioProdMult)
        * vip_bonus($pdo, $idP)["usines_mult"];
    $valeurTotale = $tokens + $valeurUsines + $coutAmelios;
    $tier = calculer_tier($prodSec, $valeurTotale, $prestigeTotal);

    $mj = $scoresMinijeux[$idJ] ?? [];
    $scoreBugs = $mj[1] ?? 0;
    $scoreCrypto = $mj[2] ?? 0;
    $scorePotager = $mj[3] ?? 0;
    $scoreCablage = $mj[4] ?? 0;

    $classement[] = [
        "id_joueur"      => $idJ,
        "pseudo"         => $j["pseudo"],
        "est_moi"        => ($idJ === $idMoi),
        "tokens"         => $tokens,
        "prod_sec"       => round($prodSec, 1),
        "valeur_totale"  => $valeurTotale,
        "prestige_dispo" => $pointsDispo,
        "prestige_total" => $prestigeTotal,
        "usines"         => $totalUsines,
        "resets"         => $resets,
        "mj_bugs"        => $scoreBugs,
        "mj_crypto"      => $scoreCrypto,
        "mj_potager"     => $scorePotager,
        "mj_cablage"     => $scoreCablage,
        "mj_score_global"=> $scoreBugs * 100 + $scorePotager * 80 + $scoreCablage * 100 + (int) floor($scoreCrypto / 1000),
        "tier"           => $tier,
        "badges"         => []
    ];
}

// 7. Attribution automatique des badges de records aux premiers de chaque catégorie
$categoriesBadges = [
    ["cle" => "prod_sec",      "min" => 0.1, "badge" => "⚡ Roi du Débit"],
    ["cle" => "tokens",        "min" => 1,   "badge" => "🏦 Baleine à Tokens"],
    ["cle" => "valeur_totale", "min" => 1,   "badge" => "💎 Empire Max"],
    ["cle" => "prestige_total","min" => 1,   "badge" => "⭐ Maître Prestige"],
    ["cle" => "usines",        "min" => 1,   "badge" => "🏭 Magnat"],
    ["cle" => "mj_bugs",       "min" => 1,   "badge" => "🐞 Exterminateur"],
    ["cle" => "mj_crypto",     "min" => 1,   "badge" => "📈 Loup de Wall Street"],
    ["cle" => "mj_potager",    "min" => 2,   "badge" => "🌱 Botaniste"],
    ["cle" => "mj_cablage",    "min" => 1,   "badge" => "🔌 As du RJ45"],
];

foreach ($categoriesBadges as $cat) {
    $cle = $cat["cle"];
    $maxVal = 0;
    foreach ($classement as $joueur) {
        if ($joueur[$cle] > $maxVal) {
            $maxVal = $joueur[$cle];
        }
    }
    if ($maxVal >= $cat["min"]) {
        foreach ($classement as &$joueur) {
            if ($joueur[$cle] == $maxVal) {
                $joueur["badges"][] = $cat["badge"];
            }
        }
        unset($joueur);
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Classement Général - BTSClickeur</title>
    <link rel="stylesheet" href="style.css?v=4">
    <script src="sons.js"></script>
    <style>
        .conteneur-classement {
            max-width: 1140px;
            margin: 0 auto;
            padding: 0 12px;
        }
        .barre-retour {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 18px;
        }
        .btn-retour {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 16px;
            border: 1px solid var(--bord);
            border-radius: 20px;
            background: var(--carte);
            color: var(--texte);
            font-weight: 600;
        }
        .btn-retour:hover {
            text-decoration: none;
            border-color: var(--accent);
        }

        /* Ma carte résumé */
        .carte-moi {
            display: flex;
            justify-content: space-between;
            align-items: center;
            flex-wrap: wrap;
            gap: 14px;
            background: linear-gradient(135deg, #1a2336 0%, #151b26 100%);
            border: 1px solid var(--accent);
            border-radius: 16px;
            padding: 14px 20px;
            margin-bottom: 22px;
            text-align: left;
            box-shadow: 0 8px 25px rgba(76, 201, 240, 0.15);
        }
        .carte-moi-gauche {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .rang-bulle {
            width: 52px;
            height: 52px;
            border-radius: 50%;
            background: rgba(76, 201, 240, 0.15);
            border: 2px solid var(--accent);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 1.25rem;
            font-weight: 800;
            color: var(--accent);
            flex-shrink: 0;
        }
        .carte-moi-stats {
            display: flex;
            gap: 18px;
            flex-wrap: wrap;
        }
        .mini-stat {
            display: flex;
            flex-direction: column;
        }
        .mini-stat span {
            font-size: 0.75rem;
            color: var(--doux);
        }
        .mini-stat b {
            font-size: 1rem;
            color: var(--texte);
        }

        /* Podium Top 3 */
        .podium {
            display: flex;
            justify-content: center;
            align-items: flex-end;
            gap: 14px;
            margin: 18px 0 26px;
            flex-wrap: wrap;
        }
        .marche {
            width: 240px;
            background: var(--carte);
            border: 1px solid var(--bord);
            border-radius: 16px;
            padding: 16px 14px;
            position: relative;
            transition: transform 0.2s ease;
        }
        .marche:hover {
            transform: translateY(-4px);
        }
        .marche.top1 {
            order: 2;
            min-height: 195px;
            border: 2px solid #ffd23f;
            background: linear-gradient(180deg, #2a2416 0%, var(--carte) 100%);
            box-shadow: 0 0 28px rgba(255, 210, 63, 0.22);
        }
        .marche.top2 {
            order: 1;
            min-height: 168px;
            border: 2px solid #cbd5e1;
            background: linear-gradient(180deg, #222834 0%, var(--carte) 100%);
        }
        .marche.top3 {
            order: 3;
            min-height: 152px;
            border: 2px solid #cd7f32;
            background: linear-gradient(180deg, #261d17 0%, var(--carte) 100%);
        }
        .marche-medaille {
            font-size: 2rem;
            line-height: 1;
            margin-bottom: 6px;
        }
        .marche-pseudo {
            font-size: 1.15rem;
            font-weight: 800;
            margin-bottom: 4px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .marche-valeur {
            font-size: 1.05rem;
            font-weight: 700;
            color: var(--or);
            margin-top: 8px;
        }

        /* Barre d'outils : tri + filtre tier + recherche */
        .controles-classement {
            background: var(--carte);
            border: 1px solid var(--bord);
            border-radius: 14px;
            padding: 14px;
            margin-bottom: 16px;
            display: flex;
            flex-direction: column;
            gap: 12px;
        }
        .groupe-tri {
            display: flex;
            flex-wrap: wrap;
            justify-content: center;
            gap: 8px;
        }
        .btn-tri {
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 0.9rem;
            background: #202736;
            border: 1px solid var(--bord);
        }
        .btn-tri.actif {
            background: var(--accent);
            color: #06121a;
            border-color: var(--accent);
            font-weight: 700;
        }
        .filtres-secondaires {
            display: flex;
            justify-content: center;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .filtres-secondaires select,
        .filtres-secondaires input {
            background: #0f131c;
            color: var(--texte);
            border: 1px solid var(--bord);
            border-radius: 10px;
            padding: 8px 12px;
            font: inherit;
            font-size: 0.9rem;
        }

        /* Tableau principal */
        .table-wrap {
            overflow-x: auto;
            background: var(--carte);
            border: 1px solid var(--bord);
            border-radius: 16px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
            text-align: left;
            font-size: 0.92rem;
        }
        th {
            background: #121722;
            color: var(--doux);
            font-size: 0.78rem;
            text-transform: uppercase;
            letter-spacing: 0.5px;
            padding: 12px 14px;
            border-bottom: 1px solid var(--bord);
            white-space: nowrap;
            cursor: pointer;
            user-select: none;
        }
        th:hover {
            color: var(--accent);
        }
        th.col-active {
            color: var(--accent);
        }
        td {
            padding: 12px 14px;
            border-bottom: 1px solid rgba(43, 51, 66, 0.55);
            vertical-align: middle;
        }
        tr:last-child td {
            border-bottom: none;
        }
        tr:hover td {
            background: rgba(255, 255, 255, 0.03);
        }
        tr.ligne-moi td {
            background: rgba(76, 201, 240, 0.12);
        }
        tr.ligne-moi td:first-child {
            box-shadow: inset 4px 0 0 var(--accent);
        }

        .rang-num {
            font-weight: 800;
            font-size: 1rem;
            text-align: center;
            width: 48px;
        }
        .joueur-cell {
            display: flex;
            flex-direction: column;
            gap: 4px;
        }
        .joueur-nom {
            font-weight: 700;
            font-size: 0.98rem;
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .tag-moi {
            font-size: 0.7rem;
            padding: 2px 7px;
            border-radius: 999px;
            background: var(--accent);
            color: #06121a;
            font-weight: 800;
        }
        .badges-liste {
            display: flex;
            flex-wrap: wrap;
            gap: 4px;
        }
        .badge-record {
            font-size: 0.72rem;
            padding: 2px 7px;
            border-radius: 6px;
            background: rgba(255, 200, 87, 0.14);
            border: 1px solid rgba(255, 200, 87, 0.35);
            color: var(--or);
            white-space: nowrap;
        }
        .pill-tier {
            display: inline-block;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            background: rgba(255, 255, 255, 0.06);
            border: 1px solid currentColor;
            white-space: nowrap;
        }
        .val-principale {
            font-weight: 700;
            color: var(--or);
        }
        .val-prod {
            font-weight: 700;
            color: #4ade80;
        }
        .mj-pills {
            display: flex;
            gap: 6px;
            flex-wrap: wrap;
            font-size: 0.78rem;
            color: var(--doux);
        }
        .mj-pills span {
            background: #101520;
            border: 1px solid var(--bord);
            padding: 2px 6px;
            border-radius: 6px;
        }

        @media (max-width: 780px) {
            .marche.top1, .marche.top2, .marche.top3 {
                order: unset;
                width: 100%;
                min-height: auto;
            }
        }
    </style>
</head>
<body>
    <div class="conteneur-classement">
        <h1>🏆 Classement Général</h1>
        <div class="barre-retour">
            <a class="btn-retour" href="index.php">← Retour au jeu</a>
            <button type="button" onclick="location.reload()">🔄 Actualiser les scores</button>
        </div>

        <!-- Résumé du joueur connecté -->
        <div id="carte-moi" class="carte-moi"></div>

        <!-- Podium Top 3 -->
        <div id="podium" class="podium"></div>

        <!-- Contrôles de tri et filtres -->
        <div class="controles-classement">
            <div class="groupe-tri" id="barre-tri">
                <button type="button" class="btn-tri actif" data-critere="prod_sec">⚡ Tokens / sec</button>
                <button type="button" class="btn-tri" data-critere="tokens">🪙 Tokens en banque</button>
                <button type="button" class="btn-tri" data-critere="valeur_totale">💎 Valeur totale</button>
                <button type="button" class="btn-tri" data-critere="prestige_total">⭐ Prestige</button>
                <button type="button" class="btn-tri" data-critere="usines">🏭 Usines</button>
                <button type="button" class="btn-tri" data-critere="resets">🔄 Resets</button>
                <button type="button" class="btn-tri" data-critere="mj_score_global">🎮 Mini-jeux</button>
            </div>

            <div class="filtres-secondaires">
                <select id="filtre-tier" aria-label="Filtrer par Tier">
                    <option value="tous">🎖️ Tous les Tiers</option>
                    <option value="legende">👑 Légende BTS</option>
                    <option value="fullstack">💎 Full-Stack</option>
                    <option value="architecte">🥇 Architecte</option>
                    <option value="adminsys">🥈 Admin Sys</option>
                    <option value="junior">🥉 Dev Junior</option>
                    <option value="stagiaire">🪵 Stagiaire</option>
                </select>
                <input type="search" id="recherche-pseudo" placeholder="🔍 Rechercher un joueur...">
            </div>
        </div>

        <!-- Tableau des joueurs -->
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th style="text-align:center;">#</th>
                        <th>Joueur & Badges</th>
                        <th>Tier</th>
                        <th data-col="prod_sec">⚡ Tokens/s</th>
                        <th data-col="tokens">🪙 Tokens</th>
                        <th data-col="valeur_totale">💎 Valeur partie</th>
                        <th data-col="prestige_total">⭐ Prestige</th>
                        <th data-col="usines">🏭 Usines</th>
                        <th data-col="resets">🔄 Resets</th>
                        <th data-col="mj_score_global">🎮 Records Mini-jeux</th>
                    </tr>
                </thead>
                <tbody id="corps-classement"></tbody>
            </table>
        </div>
    </div>

    <script>
        const JOUEURS = <?= json_encode($classement, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;

        const LIBELLES = {
            prod_sec:        j => fr(j.prod_sec, 1) + " tokens/s",
            tokens:          j => fr(j.tokens) + " tokens",
            valeur_totale:   j => fr(j.valeur_totale) + " tokens",
            prestige_total:  j => fr(j.prestige_total) + " pts (" + fr(j.prestige_dispo) + " dispo)",
            usines:          j => fr(j.usines) + " usines",
            resets:          j => fr(j.resets) + " reset" + (j.resets > 1 ? "s" : ""),
            mj_score_global: j => fr(j.mj_score_global) + " pts mini-jeux"
        };

        let critereActif = "prod_sec";
        let ordreAsc = false;
        let tierActif = "tous";
        let recherche = "";

        const fr = (n, d = 0) => Number(n).toLocaleString("fr-FR", {
            minimumFractionDigits: d,
            maximumFractionDigits: d
        });

        function echapper(str) {
            const div = document.createElement("div");
            div.textContent = str;
            return div.innerHTML;
        }

        function trierListe(liste) {
            return [...liste].sort((a, b) => {
                const diff = (a[critereActif] - b[critereActif]);
                if (diff !== 0) return ordreAsc ? diff : -diff;
                return b.valeur_totale - a.valeur_totale;
            });
        }

        function rendreTout() {
            // Classement complet sur le critère actif (pour connaître le vrai rang global)
            const tries = trierListe(JOUEURS);

            // Mise à jour de ma carte personnelle
            const monIndex = tries.findIndex(j => j.est_moi);
            const moi = monIndex >= 0 ? tries[monIndex] : null;
            const carteMoi = document.getElementById("carte-moi");

            if (moi) {
                const devant = monIndex > 0 ? tries[monIndex - 1] : null;
                const ecartTxt = devant
                    ? `À <b>${LIBELLES[critereActif]({ ...devant, [critereActif]: Math.max(0, devant[critereActif] - moi[critereActif]) })}</b> de <b>${echapper(devant.pseudo)}</b> (#${monIndex})`
                    : "🔥 Tu es <b>1er</b> sur ce critère !";

                carteMoi.innerHTML = `
                    <div class="carte-moi-gauche">
                        <div class="rang-bulle">#${monIndex + 1}</div>
                        <div>
                            <div style="font-size:1.1rem; font-weight:800;">
                                ${echapper(moi.pseudo)}
                                <span class="pill-tier" style="color:${moi.tier.couleur}; margin-left:6px;">${moi.tier.label}</span>
                            </div>
                            <div class="petit" style="margin-top:4px;">${ecartTxt}</div>
                        </div>
                    </div>
                    <div class="carte-moi-stats">
                        <div class="mini-stat"><span>Tokens/s</span><b style="color:#4ade80;">+${fr(moi.prod_sec, 1)}/s</b></div>
                        <div class="mini-stat"><span>Tokens</span><b style="color:var(--or);">${fr(moi.tokens)}</b></div>
                        <div class="mini-stat"><span>Prestige</span><b>⭐ ${fr(moi.prestige_total)}</b></div>
                        <div class="mini-stat"><span>Usines</span><b>🏭 ${fr(moi.usines)}</b></div>
                    </div>
                `;
            }

            // Podium Top 3 (toujours basé sur le meilleur du critère)
            const top3 = [...JOUEURS].sort((a, b) => b[critereActif] - a[critereActif]).slice(0, 3);
            const medailles = ["🥇", "🥈", "🥉"];
            const classesPodium = ["top1", "top2", "top3"];
            document.getElementById("podium").innerHTML = top3.map((j, idx) => `
                <div class="marche ${classesPodium[idx]}">
                    <div class="marche-medaille">${medailles[idx]}</div>
                    <div class="marche-pseudo">${echapper(j.pseudo)} ${j.est_moi ? '<span class="tag-moi">TOI</span>' : ''}</div>
                    <div><span class="pill-tier" style="color:${j.tier.couleur};">${j.tier.label}</span></div>
                    <div class="marche-valeur">${LIBELLES[critereActif](j)}</div>
                </div>
            `).join("");

            // Filtrage pour le tableau
            const filtres = tries
                .map((j, idx) => ({ ...j, rangGlobal: idx + 1 }))
                .filter(j => (tierActif === "tous" || j.tier.code === tierActif))
                .filter(j => j.pseudo.toLowerCase().includes(recherche));

            const tbody = document.getElementById("corps-classement");
            if (!filtres.length) {
                tbody.innerHTML = `<tr><td colspan="10" style="text-align:center; padding:24px; color:var(--doux);">Aucun joueur ne correspond à ce filtre.</td></tr>`;
                return;
            }

            tbody.innerHTML = filtres.map(j => {
                const rangAff = j.rangGlobal === 1 ? "🥇" : j.rangGlobal === 2 ? "🥈" : j.rangGlobal === 3 ? "🥉" : "#" + j.rangGlobal;
                const badgesHtml = j.badges.length
                    ? `<div class="badges-liste">${j.badges.map(b => `<span class="badge-record">${b}</span>`).join("")}</div>`
                    : "";

                return `
                    <tr class="${j.est_moi ? "ligne-moi" : ""}">
                        <td class="rang-num">${rangAff}</td>
                        <td>
                            <div class="joueur-cell">
                                <div class="joueur-nom">
                                    <span>${echapper(j.pseudo)}</span>
                                    ${j.est_moi ? '<span class="tag-moi">TOI</span>' : ""}
                                </div>
                                ${badgesHtml}
                            </div>
                        </td>
                        <td><span class="pill-tier" style="color:${j.tier.couleur};">${j.tier.label}</span></td>
                        <td class="val-prod">+${fr(j.prod_sec, 1)}/s</td>
                        <td class="val-principale">${fr(j.tokens)}</td>
                        <td>${fr(j.valeur_totale)}</td>
                        <td>⭐ ${fr(j.prestige_total)} <span class="petit">(${fr(j.prestige_dispo)})</span></td>
                        <td>${fr(j.usines)}</td>
                        <td>${fr(j.resets)}</td>
                        <td>
                            <div class="mj-pills">
                                <span title="Chasse aux bugs">🐞 ${j.mj_bugs}</span>
                                <span title="Meilleur profit crypto">📈 +${fr(j.mj_crypto)}</span>
                                <span title="Graine max potager">🌱 Nv ${j.mj_potager}</span>
                                <span title="Câblage réseau">🔌 ${j.mj_cablage}</span>
                            </div>
                        </td>
                    </tr>
                `;
            }).join("");

            // Mise à jour visuelle des boutons et en-têtes actifs
            document.querySelectorAll(".btn-tri").forEach(b => {
                b.classList.toggle("actif", b.dataset.critere === critereActif);
            });
            document.querySelectorAll("th[data-col]").forEach(th => {
                th.classList.toggle("col-active", th.dataset.col === critereActif);
            });
        }

        document.querySelectorAll(".btn-tri").forEach(btn => {
            btn.addEventListener("click", () => {
                const c = btn.dataset.critere;
                if (critereActif === c) {
                    ordreAsc = !ordreAsc;
                } else {
                    critereActif = c;
                    ordreAsc = false;
                }
                rendreTout();
            });
        });

        document.querySelectorAll("th[data-col]").forEach(th => {
            th.addEventListener("click", () => {
                const c = th.dataset.col;
                if (critereActif === c) {
                    ordreAsc = !ordreAsc;
                } else {
                    critereActif = c;
                    ordreAsc = false;
                }
                rendreTout();
            });
        });

        document.getElementById("filtre-tier").addEventListener("change", e => {
            tierActif = e.target.value;
            rendreTout();
        });

        document.getElementById("recherche-pseudo").addEventListener("input", e => {
            recherche = e.target.value.trim().toLowerCase();
            rendreTout();
        });

        rendreTout();
    </script>
</body>
</html>