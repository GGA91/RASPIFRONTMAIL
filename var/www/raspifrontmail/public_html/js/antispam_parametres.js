"use strict";

document.addEventListener("DOMContentLoaded", function () {

    const spam = document.getElementById("seuil_spam");
    const rejet = document.getElementById("seuil_rejet");
    const taille = document.getElementById("taille");

    const bayes = document.getElementById("bayes");
    const autoLearn = document.getElementById("auto_learn");

    const confirmation = document.getElementById(
        "confirmation-antispam"
    );

    const bouton = document.getElementById(
        "enregistrer-antispam"
    );

    const coherence = document.getElementById(
        "coherence-antispam"
    );

    if (
        !spam || !rejet || !taille ||
        !bayes || !autoLearn ||
        !confirmation || !bouton || !coherence
    ) {
        return;
    }

    function verifier() {

        const seuilSpam = Number(spam.value);
        const seuilRejet = Number(rejet.value);
        const tailleMax = Number(taille.value);

        let valide = true;
        let message = "";

        if (!bayes.checked) {

            autoLearn.checked = false;
            autoLearn.disabled = true;

        } else {

            autoLearn.disabled = false;
        }

        if (
            spam.value === "" ||
            !Number.isFinite(seuilSpam) ||
            !spam.checkValidity() ||
            seuilSpam < 1 ||
            seuilSpam > 20
        ) {

            message = coherence.dataset.jsSpam;
            valide = false;

        } else if (
            rejet.value === "" ||
            !Number.isInteger(seuilRejet) ||
            seuilRejet < 1 ||
            seuilRejet > 50
        ) {

            message = coherence.dataset.jsRejet;
            valide = false;

        } else if (seuilRejet < seuilSpam) {

            message =
                coherence.dataset.jsInferieur;

            valide = false;

        } else if (
            taille.value === "" ||
            !Number.isInteger(tailleMax) ||
            tailleMax < 1 ||
            tailleMax > 25
        ) {

            message = coherence.dataset.jsTaille;
            valide = false;

        } else {

            message = coherence.dataset.jsOk;
        }

        coherence.textContent = message;

        coherence.classList.toggle(
            "vert",
            valide
        );

        coherence.classList.toggle(
            "rouge",
            !valide
        );

        bouton.disabled =
            !valide || !confirmation.checked;
    }

    [spam, rejet, taille].forEach(function (champ) {

        champ.addEventListener("input", verifier);
    });

    [bayes, autoLearn, confirmation].forEach(function (champ) {

        champ.addEventListener("change", verifier);
    });

    verifier();

});
