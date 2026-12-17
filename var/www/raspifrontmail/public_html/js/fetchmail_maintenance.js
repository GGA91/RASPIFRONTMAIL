"use strict";

document.addEventListener("DOMContentLoaded", function () {

    const formulaires = document.querySelectorAll(
        ".formulaire-maintenance"
    );

    let operationEnCours = false;

    formulaires.forEach(function (formulaire) {

        formulaire.addEventListener("submit", function (event) {

            if (operationEnCours) {

                event.preventDefault();

                return;
            }

            const confirmation = formulaire.querySelector(
                'input[name="confirmation"]'
            );

            if (confirmation && !confirmation.checked) {

                event.preventDefault();

                return;
            }

            operationEnCours = true;

            const boutonActif = formulaire.querySelector(
                'button[type="submit"]'
            );

            if (boutonActif) {

                boutonActif.textContent =
                    formulaire.dataset.operationCours || boutonActif.textContent;
            }

            formulaires.forEach(function (autreFormulaire) {

                const bouton = autreFormulaire.querySelector(
                    'button[type="submit"]'
                );

                if (bouton) {

                    bouton.disabled = true;
                }
            });
        });
    });

    // Reinitialisation lors d'un retour navigateur.

    window.addEventListener("pageshow", function (event) {

        if (event.persisted) {

            window.location.reload();
        }
    });
});
