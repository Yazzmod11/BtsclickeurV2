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

// 1. Création de la table AVANT toute transaction (évite le commit implicite de MySQL)
$pdo->exec("CREATE TABLE IF NOT EXISTS partie_vip (
    id_partie INT NOT NULL,
    code_item VARCHAR(64) NOT NULL,
    date_achat DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id_partie, code_item)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

// Détection automatique de la colonne de monnaie dans la table `partie`
$colonnesPartie = $pdo->query("SHOW COLUMNS FROM partie")->fetchAll(PDO::FETCH_COLUMN);
$colTokens = "tokens";
foreach (["tokens", "nb_tokens", "argent", "solde", "points"] as $candidat) {
    if (in_array($candidat, $colonnesPartie, true)) {
        $colTokens = $candidat;
        break;
    }
}

// Récupération de la partie active du joueur
$req = $pdo->prepare("SELECT id_partie, `$colTokens` AS solde FROM partie WHERE id_joueur = ? ORDER BY id_partie DESC LIMIT 1");
$req->execute([$id_joueur]);
$partie = $req->fetch(PDO::FETCH_ASSOC);

if (!$partie) {
    header("Location: index.php");
    exit;
}

$id_partie = (int) $partie["id_partie"];
$soldeActuel = (float) $partie["solde"];

function icone_vip_svg(string $code): string {
    return match ($code) {
        "cafetiere_nucleaire" => '<svg viewBox="0 0 64 64" width="62" height="62"><ellipse cx="32" cy="50" rx="22" ry="7" fill="#64748b"/><ellipse cx="32" cy="48" rx="18" ry="5" fill="#94a3b8"/><path d="M16 22h28v16c0 8-6 13-14 13s-14-5-14-13V22z" fill="#cbd5e1"/><path d="M44 26h6c4 0 6 3 6 6s-2 6-6 6h-6" fill="none" stroke="#94a3b8" stroke-width="4"/><ellipse cx="30" cy="22" rx="14" ry="5" fill="#475569"/><ellipse cx="30" cy="22" rx="11" ry="3.5" fill="#451a03"/></svg>',
        "de_pipe_maths" => '<svg viewBox="0 0 64 64" width="62" height="62"><polygon points="32,8 54,20 32,32 10,20" fill="#f8fafc"/><polygon points="10,20 32,32 32,56 10,44" fill="#cbd5e1"/><polygon points="54,20 32,32 32,56 54,44" fill="#94a3b8"/><circle cx="32" cy="20" r="3.2" fill="#4c1d95"/><circle cx="17" cy="29" r="2.6" fill="#4c1d95"/><circle cx="25" cy="45" r="2.6" fill="#4c1d95"/><circle cx="39" cy="34" r="2.6" fill="#4c1d95"/><circle cx="43" cy="39" r="2.6" fill="#4c1d95"/><circle cx="47" cy="44" r="2.6" fill="#4c1d95"/></svg>',
        "engrais_ogm_labo" => '<svg viewBox="0 0 64 64" width="62" height="62"><g transform="rotate(38 32 32)"><rect x="24" y="10" width="16" height="42" rx="8" fill="#bae6fd" opacity="0.55"/><rect x="26" y="24" width="12" height="26" rx="6" fill="#4ade80"/><rect x="21" y="7" width="22" height="5" rx="2.5" fill="#e0f2fe"/><circle cx="30" cy="32" r="2" fill="#bbf7d0"/><circle cx="34" cy="40" r="2.5" fill="#bbf7d0"/></g></svg>',
        "algo_delit_initie" => '<svg viewBox="0 0 64 64" width="62" height="62"><rect x="10" y="10" width="44" height="44" rx="6" fill="#e2e8f0"/><path d="M10 14h44M10 25h44M10 36h44M10 47h44M21 10v44M32 10v44M43 10v44" stroke="#cbd5e1" stroke-width="1.5"/><polyline points="12,24 22,38 34,26 42,40 52,48" fill="none" stroke="#e11d48" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/></svg>',
        "manette_turbo_bde" => '<svg viewBox="0 0 64 64" width="62" height="62"><polygon points="12,38 32,28 52,38 32,48" fill="#475569"/><polygon points="12,38 32,48 32,56 12,46" fill="#1e293b"/><polygon points="52,38 32,48 32,56 52,46" fill="#334155"/><rect x="30" y="18" width="4" height="18" fill="#cbd5e1"/><circle cx="32" cy="15" r="7" fill="#ec4899"/><circle cx="42" cy="37" r="3.5" fill="#ef4444"/></svg>',
        "diplome_recteur" => '<svg viewBox="0 0 64 64" width="62" height="62"><polygon points="32,14 56,25 32,36 8,25" fill="#4c1d95"/><path d="M18 30v11c0 5 6 9 14 9s14-4 14-9V30l-14 6-14-6z" fill="#3b0764"/><path d="M46 28v16" stroke="#f59e0b" stroke-width="3" stroke-linecap="round"/><circle cx="46" cy="45" r="3" fill="#facc15"/></svg>',
        default => ""
    };
}

$catalogue = catalogue_vip();
$messageErreur = "";
$messageSucces = "";

// 2. Traitement de l'achat (une seule transaction propre, sans DDL dedans)
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["acheter_vip"])) {
    $code = (string) $_POST["acheter_vip"];

    if (!isset($catalogue[$code])) {
        $messageErreur = "Objet VIP introuvable.";
    } else {
        $item = $catalogue[$code];
        try {
            if (!$pdo->inTransaction()) {
                $pdo->beginTransaction();
            }

            // Verrouillage de la ligne de partie
            $stmt = $pdo->prepare("SELECT `$colTokens` AS solde FROM partie WHERE id_partie = ? AND id_joueur = ? FOR UPDATE");
            $stmt->execute([$id_partie, $id_joueur]);
            $soldeLock = $stmt->fetchColumn();

            if ($soldeLock === false) {
                throw new RuntimeException("Partie introuvable.");
            }

            // Vérifier si déjà acheté
            $chk = $pdo->prepare("SELECT 1 FROM partie_vip WHERE id_partie = ? AND code_item = ?");
            $chk->execute([$id_partie, $code]);
            if ($chk->fetchColumn()) {
                throw new RuntimeException("Tu possèdes déjà cet objet VIP.");
            }

            $soldeFloat = (float) $soldeLock;
            $prix = (float) $item["prix"];

            if ($soldeFloat < $prix) {
                throw new RuntimeException("Tokens insuffisants pour acheter « " . $item["nom"] . " ».");
            }

            $nouveauSolde = max(0, $soldeFloat - $prix);

            $upd = $pdo->prepare("UPDATE partie SET `$colTokens` = ? WHERE id_partie = ?");
            $upd->execute([$nouveauSolde, $id_partie]);

            $ins = $pdo->prepare("INSERT INTO partie_vip (id_partie, code_item) VALUES (?, ?)");
            $ins->execute([$id_partie, $code]);

            if ($pdo->inTransaction()) {
                $pdo->commit();
            }

            $soldeActuel = $nouveauSolde;
            $messageSucces = "Objet acheté : " . $item["nom"] . " !";
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $messageErreur = $e->getMessage();
        }
    }
}

// Liste des objets déjà débloqués sur cette partie
$reqOwned = $pdo->prepare("SELECT code_item FROM partie_vip WHERE id_partie = ?");
$reqOwned->execute([$id_partie]);
$possedes = array_flip($reqOwned->fetchAll(PDO::FETCH_COLUMN));
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Boutique VIP - BTS Clicker</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 18px 20px 40px;
            background: #0b0f19;
            color: #e2e8f0;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
        }
        .topbar {
            max-width: 1220px;
            margin: 0 auto 14px;
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 12px;
            flex-wrap: wrap;
        }
        .btn-retour {
            color: #38bdf8;
            text-decoration: none;
            background: #141c2e;
            border: 1px solid #2b3854;
            padding: 9px 15px;
            border-radius: 10px;
            font-weight: 600;
            font-size: 0.9rem;
        }
        .btn-retour:hover { border-color: #38bdf8; }
        .alert-msg {
            max-width: 1220px;
            margin: 0 auto 16px;
            text-align: center;
            font-weight: 700;
            font-size: 1rem;
            color: #facc15;
        }
        .alert-msg.ok { color: #4ade80; }
        .grille-vip {
            max-width: 1220px;
            margin: 0 auto;
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 20px;
        }
        .carte-vip {
            background: linear-gradient(180deg, #161e31 0%, #101625 100%);
            border: 1px solid #26324d;
            border-radius: 16px;
            padding: 18px 20px 20px;
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 14px;
            box-shadow: 0 10px 25px rgba(0, 0, 0, 0.35);
            transition: transform 0.15s ease, border-color 0.15s ease;
        }
        .carte-vip:hover {
            transform: translateY(-2px);
            border-color: var(--c-vip, #38bdf8);
        }
        .carte-vip.possede {
            border-color: #22c55e;
        }
        .vip-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 8px;
        }
        .vip-cat {
            font-size: 0.78rem;
            color: #94a3b8;
            font-weight: 600;
        }
        .vip-badge {
            font-size: 0.7rem;
            font-weight: 800;
            letter-spacing: 0.04em;
            padding: 4px 10px;
            border-radius: 999px;
            background: rgba(15, 23, 42, 0.85);
            color: var(--c-vip, #facc15);
            border: 1px solid var(--c-vip, #facc15);
            white-space: nowrap;
        }
        .vip-icone {
            display: flex;
            justify-content: center;
            align-items: center;
            height: 76px;
            margin: 4px 0;
        }
        .vip-titre {
            margin: 0;
            text-align: center;
            font-size: 1.12rem;
            font-weight: 800;
            color: #f8fafc;
        }
        .vip-desc {
            margin: 0;
            text-align: center;
            font-size: 0.86rem;
            line-height: 1.45;
            color: #94a3b8;
            flex: 1;
        }
        .btn-achat-vip {
            width: 100%;
            padding: 12px 14px;
            border: none;
            border-radius: 10px;
            font-family: inherit;
            font-size: 0.9rem;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: #facc15;
            color: #090d16;
            transition: filter 0.15s ease, transform 0.1s ease;
        }
        .btn-achat-vip:hover:not(:disabled) {
            filter: brightness(1.06);
            transform: scale(1.01);
        }
        .btn-achat-vip:disabled {
            background: #1a2234;
            color: #475569;
            cursor: not-allowed;
        }
        .btn-achat-vip.deja {
            background: #14532d;
            color: #86efac;
            cursor: default;
        }
        .coin-dot {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 16px;
            height: 16px;
            border-radius: 50%;
            background: rgba(245, 158, 11, 0.35);
            border: 1px solid currentColor;
            font-size: 0.65rem;
        }
        @media (max-width: 980px) {
            .grille-vip { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .grille-vip { grid-template-columns: 1fr; }
        }
    </style>
</head>
<body>
    <div class="topbar">
        <a href="index.php" class="btn-retour">← Retour au jeu</a>
    </div>

    <?php if ($messageErreur !== ""): ?>
        <div class="alert-msg"><?= htmlspecialchars($messageErreur) ?></div>
    <?php elseif ($messageSucces !== ""): ?>
        <div class="alert-msg ok"><?= htmlspecialchars($messageSucces) ?></div>
    <?php endif; ?>

    <div class="grille-vip">
        <?php foreach ($catalogue as $code => $item): ?>
            <?php
                $estPossede = isset($possedes[$code]);
                $peutAcheter = !$estPossede && ($soldeActuel >= $item["prix"]);
            ?>
            <div class="carte-vip <?= $estPossede ? "possede" : "" ?>" style="--c-vip: <?= htmlspecialchars($item["couleur"]) ?>;">
                <div class="vip-head">
                    <span class="vip-cat"><?= htmlspecialchars($item["categorie"]) ?></span>
                    <span class="vip-badge"><?= htmlspecialchars($item["rarete"]) ?></span>
                </div>

                <div class="vip-icone">
                    <?= icone_vip_svg($code) ?>
                </div>

                <h2 class="vip-titre"><?= htmlspecialchars($item["nom"]) ?></h2>
                <p class="vip-desc"><?= htmlspecialchars($item["desc"]) ?></p>

                <form method="post" style="margin:0;">
                    <input type="hidden" name="acheter_vip" value="<?= htmlspecialchars($code) ?>">
                    <?php if ($estPossede): ?>
                        <button type="button" class="btn-achat-vip deja" disabled>POSSÉDÉ ✓</button>
                    <?php else: ?>
                        <button type="submit" class="btn-achat-vip" <?= $peutAcheter ? "" : "disabled" ?>>
                            <span class="coin-dot">$</span>
                            <span><?= htmlspecialchars($item["prix_label"]) ?></span>
                        </button>
                    <?php endif; ?>
                </form>
            </div>
        <?php endforeach; ?>
    </div>
</body>
</html>