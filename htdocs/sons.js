// Synthétiseur de bruitages BTSClickeur (Web Audio API - sans fichiers externes)
(() => {
    const CLE_MUET = "bts_son_muet";
    const CLE_VOL = "bts_son_volume";

    let ctx = null;
    let muet = localStorage.getItem(CLE_MUET) === "1";
    let volume = localStorage.getItem(CLE_VOL) !== null
        ? Math.max(0, Math.min(1, Number(localStorage.getItem(CLE_VOL))))
        : 0.45;
    let ignoreBouton = false;

    function audio() {
        if (!ctx) {
            const AC = window.AudioContext || window.webkitAudioContext;
            if (AC) ctx = new AC();
        }
        if (ctx && ctx.state === "suspended") {
            ctx.resume().catch(() => {});
        }
        return ctx;
    }

    function note(c, freq, debut, duree, type = "sine", gainMax = 0.25, freqFin = null) {
        const t0 = c.currentTime + debut;
        const osc = c.createOscillator();
        const gain = c.createGain();
        osc.type = type;
        osc.frequency.setValueAtTime(freq, t0);
        if (freqFin !== null) {
            osc.frequency.exponentialRampToValueAtTime(Math.max(20, freqFin), t0 + duree);
        }
        const v = Math.max(0.0001, gainMax * volume);
        gain.gain.setValueAtTime(0.0001, t0);
        gain.gain.linearRampToValueAtTime(v, t0 + 0.01);
        gain.gain.exponentialRampToValueAtTime(0.0001, t0 + duree);

        osc.connect(gain);
        gain.connect(c.destination);
        osc.start(t0);
        osc.stop(t0 + duree + 0.02);
    }

    function jouer(type) {
        if (type !== "bouton") {
            ignoreBouton = true;
            setTimeout(() => { ignoreBouton = false; }, 0);
        }
        if (muet || volume <= 0) return;
        const c = audio();
        if (!c) return;

        switch (type) {
            case "clic":
                // Pop doux et réactif sur l'image centrale
                note(c, 320, 0, 0.065, "triangle", 0.32, 130);
                note(c, 640, 0, 0.035, "sine", 0.14, 900);
                break;

            case "bouton":
                // Petit tic d'interface
                note(c, 520, 0, 0.04, "sine", 0.14, 380);
                break;

            case "achat":
                // Double tintement de pièces
                note(c, 987.77, 0, 0.08, "sine", 0.22);       // Si5
                note(c, 1318.51, 0.065, 0.16, "sine", 0.25);  // Mi6
                break;

            case "vente":
                // Encaissement crypto
                note(c, 587.33, 0, 0.07, "triangle", 0.22);    // Ré5
                note(c, 880, 0.06, 0.07, "triangle", 0.22);    // La5
                note(c, 1174.66, 0.12, 0.18, "sine", 0.26);    // Ré6
                break;

            case "planter":
                // Petit bruit de terre / plantation
                note(c, 190, 0, 0.08, "triangle", 0.28, 95);
                note(c, 280, 0.04, 0.06, "sine", 0.16, 360);
                break;

            case "recolter":
                // Arpège joyeux de récolte
                note(c, 523.25, 0, 0.08, "sine", 0.22);       // Do5
                note(c, 659.25, 0.055, 0.08, "sine", 0.22);   // Mi5
                note(c, 783.99, 0.11, 0.08, "sine", 0.22);    // Sol5
                note(c, 1046.5, 0.165, 0.2, "triangle", 0.26);// Do6
                break;

            case "fusion":
                // Montée magique de fusion de graines
                note(c, 330, 0, 0.22, "sine", 0.22, 880);
                note(c, 660, 0.1, 0.18, "triangle", 0.18, 1320);
                break;

            case "bug":
                // Écrasement d'insecte
                note(c, 480, 0, 0.06, "sawtooth", 0.2, 110);
                note(c, 740, 0.05, 0.1, "sine", 0.22, 980);
                break;

            case "cable":
                // Cliquetis de prise RJ45 branchée
                note(c, 260, 0, 0.035, "square", 0.18, 140);
                note(c, 780, 0.03, 0.05, "sine", 0.2, 620);
                break;

            case "surprise":
                // Fanfare bonus surprise
                note(c, 523.25, 0, 0.08, "triangle", 0.25);
                note(c, 659.25, 0.07, 0.08, "triangle", 0.25);
                note(c, 783.99, 0.14, 0.08, "triangle", 0.25);
                note(c, 1046.5, 0.21, 0.25, "sine", 0.3);
                break;

            case "reset":
                // Montée prestige
                note(c, 220, 0, 0.35, "triangle", 0.28, 880);
                note(c, 440, 0.15, 0.35, "sine", 0.25, 1320);
                break;

            case "erreur":
                // Buzzer grave
                note(c, 150, 0, 0.16, "sawtooth", 0.2, 110);
                break;
        }
    }

    // Joue un petit tic sur n'importe quel bouton cliqué (si aucun son spécifique n'a été déclenché)
    document.addEventListener("click", e => {
        if (ignoreBouton) return;
        const cible = e.target.closest("button, a.mj, summary");
        if (cible && !cible.disabled) {
            jouer("bouton");
        }
    });

    window.Son = {
        jouer,
        estMuet: () => muet,
        setMuet: v => {
            muet = Boolean(v);
            localStorage.setItem(CLE_MUET, muet ? "1" : "0");
        },
        getVolume: () => volume,
        setVolume: v => {
            volume = Math.max(0, Math.min(1, Number(v)));
            localStorage.setItem(CLE_VOL, String(volume));
        }
    };
})();