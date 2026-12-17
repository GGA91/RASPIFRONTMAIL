"use strict";

document.addEventListener("DOMContentLoaded", function () {

    const formulaire = document.getElementById(
        "formulaire-restauration-antivirus"
    );

    const confirmation = document.getElementById(
        "confirmation-restauration-antivirus"
    );

    const bouton = document.getElementById(
        "restaurer-antivirus"
    );

    if (!formulaire || !confirmation || !bouton) {
        return;
    }

    let soumissionEnCours = false;

    const expiration = Date.now() + 900000;

    function actualiserBouton() {

        const expire = Date.now() >= expiration;

        bouton.disabled =

            !confirmation.checked

            || soumissionEnCours

            || expire;

        if (expire && !soumissionEnCours) {

            bouton.textContent = formulaire.dataset.expired;

        }
    }

    confirmation.addEventListener(
        "change",
        actualiserBouton
    );

    formulaire.addEventListener("submit", function (event) {

        if (

            !confirmation.checked

            || soumissionEnCours

            || Date.now() >= expiration

        ) {

            event.preventDefault();

            return;
        }

        soumissionEnCours = true;

        bouton.disabled = true;

        bouton.textContent = formulaire.dataset.restoring;
    });

    window.addEventListener(
        "pageshow",
        function (event) {

            if (event.persisted) {

                window.location.reload();

                return;
            }

            actualiserBouton();
        }
    );

    window.setInterval(
        actualiserBouton,
        1000
    );

    actualiserBouton();
});
