"use strict";

document.addEventListener("DOMContentLoaded", function () {

    const formulaires = document.querySelectorAll(
        ".formulaire-maintenance"
    );

    let operationEnCours = false;

    formulaires.forEach(function (formulaire) {

        const bouton = formulaire.querySelector(
            'button[type="submit"]'
        );

        const confirmation = formulaire.querySelector(
            'input[name="confirmation"]'
        );

        if (!bouton) {
            return;
        }

        function actualiserBouton() {

            bouton.disabled =

                operationEnCours

                || (

                    confirmation !== null

                    && !confirmation.checked
                );
        }

        if (confirmation) {

            confirmation.addEventListener(

                "change",

                actualiserBouton
            );
        }

        formulaire.addEventListener(

            "submit",

            function (evenement) {

                if (

                    operationEnCours

                    || (

                        confirmation

                        && !confirmation.checked
                    )

                ) {

                    evenement.preventDefault();

                    return;
                }

                operationEnCours = true;

                formulaire.querySelectorAll(
                    'input[type="checkbox"]'
                ).forEach(function (champ) {

                    // Conserver sa valeur pour le POST.

                    champ.tabIndex = -1;
                });

                document.querySelectorAll(

                    '.formulaire-maintenance '
                    + 'button[type="submit"]'

                ).forEach(function (element) {

                    element.disabled = true;
                });

                bouton.textContent =
                    formulaire.dataset.working;
            }
        );

        actualiserBouton();
    });
});
