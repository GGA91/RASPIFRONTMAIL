"use strict";

document.addEventListener("DOMContentLoaded", function () {

    const formulaire = document.getElementById(
        "formulaire-antivirus"
    );

    if (!formulaire) {
        return;
    }

    const champs = [
        "taille_fichier",
        "taille_analyse",
        "threads",
        "recursion",
        "fichiers",
        "temps_analyse"
    ].map(id => document.getElementById(id));

    const tailleFichier = document.getElementById(
        "taille_fichier"
    );

    const tailleAnalyse = document.getElementById(
        "taille_analyse"
    );

    const confirmation = document.getElementById(
        "confirmation-antivirus"
    );

    const bouton = document.getElementById(
        "enregistrer-antivirus"
    );

    const coherence = document.getElementById(
        "coherence-antivirus"
    );

    function verifier() {

        let valide = true;
        let message = "";

        for (const champ of champs) {

            if (!champ) {

                valide = false;
                message = formulaire.dataset.missing;
                break;
            }

            const valeur = Number(champ.value);

            if (
                champ.value.trim() === ""
                || !Number.isInteger(valeur)
                || valeur < Number(champ.min)
                || valeur > Number(champ.max)
            ) {

                valide = false;

                message =
                    formulaire.dataset.range;

                break;
            }
        }

        if (
            valide
            && Number(tailleAnalyse.value)
                < Number(tailleFichier.value)
        ) {

            valide = false;

            message =
                formulaire.dataset.size;
        }

        if (coherence) {

            coherence.textContent = valide
                ? formulaire.dataset.ok
                : message;

            coherence.classList.toggle(
                "vert",
                valide
            );

            coherence.classList.toggle(
                "rouge",
                !valide
            );
        }

        if (bouton) {

            bouton.disabled =
                !valide
                || !confirmation
                || !confirmation.checked;
        }

        return valide;
    }

    champs.forEach(function (champ) {

        if (champ) {

            champ.addEventListener(
                "input",
                verifier
            );

            champ.addEventListener(
                "change",
                verifier
            );
        }
    });

    if (confirmation) {

        confirmation.addEventListener(
            "change",
            verifier
        );
    }

    formulaire.addEventListener(
        "submit",
        function (evenement) {

            if (
                !bouton
                || !verifier()
                || !confirmation
                || !confirmation.checked
            ) {

                evenement.preventDefault();
                return;
            }

            bouton.disabled = true;

            bouton.textContent =
                formulaire.dataset.saving;
        }
    );

    verifier();
});
