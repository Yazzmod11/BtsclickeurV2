<?php
session_start();
if (!isset($_SESSION["id_joueur"])) {
    header("Location: connexion.php");
    exit;
}
require "db.php";
require "bonus.php";

$req = $pdo->prepare("SELECT points_prestige FROM joueur WHERE id_joueur = ?");
$req->execute([$_SESSION["id_joueur"]]);
$points = (int) $req->fetchColumn();

$req = $pdo->prepare("SELECT c.*, us.nom AS usine_nom, d.id_joueur IS NOT NULL AS acquise,
                             r.nom AS requise_nom, dr.id_joueur IS NOT NULL AS requise_ok
                      FROM competence c
                      LEFT JOIN usine us     ON us.id_usine = c.id_usine
                      LEFT JOIN debloquer d  ON d.id_competence = c.id_competence AND d.id_joueur = ?
                      LEFT JOIN competence r ON r.id_competence = c.id_competence_requise
                      LEFT JOIN debloquer dr ON dr.id_competence = c.id_competence_requise AND dr.id_joueur = ?
                      ORDER BY c.id_competence");
$req->execute([$_SESSION["id_joueur"], $_SESSION["id_joueur"]]);

$titres = [
    "clic_plus" => "Clic",
    "prod_mult" => "Production globale",
    "prod_usine" => "Usines",
    "cout_reduc" => "Prix des usines",
    "depart" => "Tokens de départ",
    "prestige_mult" => "Prestige",
    "surprise" => "Bonus surprise"
];
$branches = [];
foreach ($req->fetchAll() as $c) {
    $groupe = strpos($c["bonus_type"], "surprise_") === 0 ? "surprise" : $c["bonus_type"];
    $branches[$groupe][] = $c;
}

$noeuds = [];
$nbAcquises = 0;
foreach ($titres as $type => $titre) {
    foreach ($branches[$type] ?? [] as $c) {
        $acquise = (bool) $c["acquise"];
        if ($acquise) $nbAcquises++;
        $noeuds[] = [
            "id" => (int) $c["id_competence"],
            "req" => $c["id_competence_requise"] === null ? null : (int) $c["id_competence_requise"],
            "nom" => $c["nom"],
            "groupe" => $type,
            "branche" => $titre,
            "texte" => texte_bonus($c["bonus_type"], (float) $c["bonus_valeur"], $c["usine_nom"]),
            "cout" => (int) $c["cout_points"],
            "acquise" => $acquise
        ];
    }
}
?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Arbre de compétences - BTSClickeur</title>
    <style>
        html, body { margin: 0; height: 100%; overflow: hidden; background: #14110e; color: #e8e0d0; font-family: "Segoe UI", system-ui, sans-serif; }
        #arbre { width: 100%; height: 100%; display: block; cursor: grab; touch-action: none; user-select: none; }
        #arbre.glisse { cursor: grabbing; }
        .barre { position: fixed; top: 10px; left: 10px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; z-index: 10; }
        .barre > * { background: #221d17; border: 1px solid #6b5a3a; border-radius: 8px; padding: 7px 12px; color: #e8e0d0; font: inherit; text-decoration: none; }
        button { cursor: pointer; }
        #bulle { position: fixed; display: none; width: 255px; padding: 11px 12px; background: #0b0907; border: 1px solid #c9a45c; border-radius: 10px; pointer-events: none; font-size: .9rem; line-height: 1.4; z-index: 20; box-shadow: 0 8px 24px rgba(0,0,0,0.8); }
        #bulle b { color: #ffd97a; display: block; margin-bottom: 3px; }
        #bulle .badge-ultime { display: inline-block; margin-bottom: 5px; padding: 1px 7px; border-radius: 999px; font-size: .74rem; font-weight: 800; background: linear-gradient(90deg, #f59e0b, #ec4899); color: #fff; }
        #message { position: fixed; bottom: 10px; left: 0; right: 0; text-align: center; color: #ffd97a; pointer-events: none; }
        .noeud { cursor: pointer; }
        .noeud circle { stroke-width: 4; }
        .noeud:hover circle { stroke: #fff; }
    </style>
    <script src="sons.js"></script>
</head>
<body>
    <div class="barre">
        <a id="retour" href="index.php">← Retour au jeu</a>
        <span><b id="affiche-points"><?= $points ?></b> point<?= $points > 1 ? "s" : "" ?> de prestige</span>
        <span><b><?= $nbAcquises ?></b> / <?= count($noeuds) ?> débloquées</span>
        <button id="plus" title="Zoomer">＋</button>
        <button id="moins" title="Dézoomer">－</button>
        <button id="centrer">Recentrer</button>
    </div>
    <svg id="arbre"><g id="monde"></g></svg>
    <div id="bulle"></div>
    <div id="message">
        <?php if (isset($_GET["ok"])): ?>Compétence débloquée !<?php elseif (isset($_GET["erreur"])): ?>Achat impossible.<?php else: ?>Molette : zoomer · Glisser : se déplacer · Clic : débloquer<?php endif; ?>
    </div>
    <form id="achat" method="post" action="acheter_competence.php">
        <input type="hidden" name="id_competence">
    </form>

    <script>
        const NOEUDS = <?= json_encode($noeuds, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE) ?>;
        const POINTS = <?= $points ?>;
        const CLE_FORMAT_COURT = "bts_format_court_" + <?= json_encode($_SESSION["pseudo"] ?? "") ?>;
        const formatCourtActif = localStorage.getItem(CLE_FORMAT_COURT) !== "0";
        let achatEnCours = false;

        const ECHELLES_NOMBRES = [
            { seuil: 1e30, sing: "quintillion", plur: "quintillions" },
            { seuil: 1e27, sing: "quadrilliard", plur: "quadrilliards" },
            { seuil: 1e24, sing: "quadrillion", plur: "quadrillions" },
            { seuil: 1e21, sing: "trilliard",   plur: "trilliards" },
            { seuil: 1e18, sing: "trillion",    plur: "trillions" },
            { seuil: 1e15, sing: "billiard",    plur: "billiards" },
            { seuil: 1e12, sing: "billion",     plur: "billions" },
            { seuil: 1e9,  sing: "milliard",    plur: "milliards" },
            { seuil: 1e6,  sing: "million",     plur: "millions" }
        ];

        function formaterNombre(n) {
            const num = Number(n);
            if (!Number.isFinite(num)) return "0";
            const abs = Math.abs(num);
            if (formatCourtActif && abs >= 1e6) {
                for (const echelle of ECHELLES_NOMBRES) {
                    if (abs >= echelle.seuil) {
                        const val = num / echelle.seuil;
                        const mot = Math.abs(val) < 2 ? echelle.sing : echelle.plur;
                        const txt = val.toLocaleString("fr-FR", { minimumFractionDigits: 0, maximumFractionDigits: 2 });
                        return txt + " " + mot;
                    }
                }
            }
            return Math.floor(num).toLocaleString("fr-FR");
        }

        function embellirTexte(texte) {
            return String(texte).replace(/\d[\d\s\u00a0\u202f]{5,}/g, match => {
                const brut = Number(match.replace(/[\s\u00a0\u202f]/g, ""));
                return Number.isFinite(brut) && brut >= 1e6 ? formaterNombre(brut) : match;
            });
        }

        document.getElementById("affiche-points").textContent = formaterNombre(POINTS);

        const STYLES = {
            clic_plus: ["#ff7a59", "👆"], prod_mult: ["#4cc9f0", "⚙️"], prod_usine: ["#7bd88f", "🏭"],
            cout_reduc: ["#ffd23f", "💰"], depart: ["#b794ff", "🚀"], prestige_mult: ["#ff7ac6", "⭐"], surprise: ["#ff5d5d", "🎁"]
        };
        const svg = document.getElementById("arbre"), monde = document.getElementById("monde"), bulle = document.getElementById("bulle");

        const parId = {}, enfants = {}, racines = [];
        NOEUDS.forEach(n => parId[n.id] = n);
        NOEUDS.forEach(n => {
            if (n.req !== null && parId[n.req]) (enfants[n.req] = enfants[n.req] || []).push(n);
            else racines.push(n);
        });
        const feuilles = n => (enfants[n.id] || []).reduce((s, e) => s + feuilles(e), 0) || 1;
        const total = racines.reduce((s, r) => s + feuilles(r), 0) || 1;
        const PAS = 165, BASE = Math.max(190, total * 110 / (2 * Math.PI));
        let rayonMax = BASE;

        function placer(n, debut, ouverture, prof) {
            const angle = debut + ouverture / 2, r = BASE + prof * PAS;
            n.x = Math.cos(angle) * r;
            n.y = Math.sin(angle) * r;
            rayonMax = Math.max(rayonMax, r);
            let a = debut;
            (enfants[n.id] || []).forEach(e => {
                const part = ouverture * feuilles(e) / feuilles(n);
                placer(e, a, part, prof + 1);
                a += part;
            });
        }
        let a = -Math.PI / 2;
        racines.forEach(r => {
            const part = 2 * Math.PI * feuilles(r) / total;
            placer(r, a, part, 0);
            a += part;
        });

        function el(tag, attrs, parent, texte) {
            const e = document.createElementNS("http://www.w3.org/2000/svg", tag);
            for (const k in attrs) e.setAttribute(k, attrs[k]);
            if (texte !== undefined) e.textContent = texte;
            parent.appendChild(e);
            return e;
        }
        for (let r = BASE; r <= rayonMax; r += PAS) el("circle", { r, fill: "none", stroke: "#2a241c", "stroke-width": 2 }, monde);

        NOEUDS.forEach(n => {
            const p = parId[n.req] || { x: 0, y: 0, acquise: true };
            el("line", { x1: p.x, y1: p.y, x2: n.x, y2: n.y, stroke: n.acquise ? "#ffd97a" : "#5a4d35", "stroke-width": n.acquise ? 7 : 4 }, monde);
        });
        el("circle", { r: 58, fill: "#3a2f1d", stroke: "#ffd97a", "stroke-width": 6 }, monde);
        el("text", { "text-anchor": "middle", "dominant-baseline": "central", "font-size": 48 }, monde, "🎓");

        NOEUDS.forEach(n => {
            const [couleur, icone] = STYLES[n.groupe] || ["#aaa", "✦"];
            const prerequisOk = n.req === null || !parId[n.req] || parId[n.req].acquise;
            const achetable = !n.acquise && prerequisOk && POINTS >= n.cout;
            const estUltime = n.cout >= 100000000;
            const rayonNoeud = estUltime ? 40 : 34;

            const noeud = el("g", { class: "noeud", transform: `translate(${n.x} ${n.y})` }, monde);
            el("circle", { r: rayonNoeud, fill: "#14110e" }, noeud);
            const g = el("g", { opacity: n.acquise || prerequisOk ? 1 : 0.42 }, noeud);

            if (estUltime) {
                el("circle", { r: rayonNoeud + 7, fill: "none", stroke: "#f59e0b", "stroke-width": 2.5, opacity: 0.85 }, g);
            }
            if (achetable) {
                el("circle", { r: rayonNoeud + 12, fill: "none", stroke: "#fff", opacity: 0.7, "stroke-dasharray": "6 6" }, g);
            }
            el("circle", { r: rayonNoeud, fill: n.acquise ? couleur : "#1d1914", stroke: n.acquise || estUltime ? "#ffd97a" : couleur }, g);
            el("text", { "text-anchor": "middle", "dominant-baseline": "central", "font-size": estUltime ? 32 : 28 }, g, icone);
            el("text", { y: rayonNoeud + 22, "text-anchor": "middle", "font-size": 14, "font-weight": estUltime ? "bold" : "normal", fill: estUltime ? "#ffd97a" : "#e8e0d0" }, g, n.nom);

            noeud.addEventListener("pointerenter", () => {
                bulle.innerHTML = "";
                if (estUltime) {
                    const badge = document.createElement("span");
                    badge.className = "badge-ultime";
                    badge.textContent = "✨ COMPÉTENCE ULTIME";
                    bulle.appendChild(badge);
                }
                const coutFmt = formaterNombre(n.cout);
                [["b", n.nom], ["div", embellirTexte(n.texte)], ["div", "Branche : " + n.branche],
                 ["div", n.acquise ? "✔ Acquise" : "Coût : " + coutFmt + " pt" + (n.cout > 1 ? "s" : "")],
                 ["div", prerequisOk ? "" : "🔒 Nécessite : " + parId[n.req].nom]].forEach(([t, v]) => {
                    if (!v) return;
                    const e = document.createElement(t);
                    e.textContent = v;
                    bulle.appendChild(e);
                });
                bulle.style.display = "block";
            });
            noeud.addEventListener("pointermove", e => {
                bulle.style.left = Math.min(e.clientX + 16, innerWidth - 280) + "px";
                bulle.style.top = Math.min(e.clientY + 16, innerHeight - bulle.offsetHeight - 8) + "px";
            });
            noeud.addEventListener("pointerleave", () => bulle.style.display = "none");
            noeud.addEventListener("click", () => {
                if (aGlisse || !achetable || achatEnCours) return;
                achatEnCours = true;
                Son.jouer("achat");
                garderVue();
                const f = document.getElementById("achat");
                f.id_competence.value = n.id;
                f.submit();
            });
        });

        let vue = { x: 0, y: 0, z: 1 }, glisse = null, aGlisse = false;
        const appliquer = () => monde.setAttribute("transform", `translate(${vue.x} ${vue.y}) scale(${vue.z})`);
        function centrer() {
            const z = Math.min(1, Math.min(innerWidth, innerHeight) / (2 * rayonMax + 200));
            vue = { x: innerWidth / 2, y: innerHeight / 2, z };
            appliquer();
        }
        function zoomer(facteur, cx = innerWidth / 2, cy = innerHeight / 2) {
            const z = Math.max(0.05, Math.min(3, vue.z * facteur));
            vue.x = cx - (cx - vue.x) * z / vue.z;
            vue.y = cy - (cy - vue.y) * z / vue.z;
            vue.z = z;
            appliquer();
        }
        function garderVue() {
            try { sessionStorage.setItem("vueArbre", JSON.stringify(vue)); } catch (e) {}
        }
        svg.addEventListener("wheel", e => {
            e.preventDefault();
            zoomer(e.deltaY < 0 ? 1.15 : 1 / 1.15, e.clientX, e.clientY);
        }, { passive: false });
        svg.addEventListener("pointerdown", e => {
            glisse = { x: e.clientX, y: e.clientY, vx: vue.x, vy: vue.y };
            aGlisse = false;
        });
        window.addEventListener("pointermove", e => {
            if (!glisse) return;
            const dx = e.clientX - glisse.x, dy = e.clientY - glisse.y;
            if (!aGlisse && Math.hypot(dx, dy) < 5) return;
            aGlisse = true;
            svg.classList.add("glisse");
            vue.x = glisse.vx + dx;
            vue.y = glisse.vy + dy;
            appliquer();
        });
        const finGlisse = () => { glisse = null; svg.classList.remove("glisse"); };
        window.addEventListener("pointerup", finGlisse);
        window.addEventListener("pointercancel", finGlisse);
        document.getElementById("plus").addEventListener("click", () => zoomer(1.3));
        document.getElementById("moins").addEventListener("click", () => zoomer(1 / 1.3));
        document.getElementById("centrer").addEventListener("click", centrer);

        centrer();
        try {
            const v = JSON.parse(sessionStorage.getItem("vueArbre"));
            if (v) { vue = v; appliquer(); sessionStorage.removeItem("vueArbre"); }
        } catch (e) {}

        if (window.self !== window.top) document.getElementById("retour").remove();
    </script>
</body>
</html>