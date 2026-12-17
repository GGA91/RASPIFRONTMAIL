'use strict';

document.addEventListener('DOMContentLoaded', () => {

    const identifiant =
        document.getElementById('identifiant');

    const domaine =
        document.getElementById('domaine');

    const adresse =
        document.getElementById('adresse-complete');

    function actualiserAdresse() {

        const nom = identifiant.value
            .trim()
            .toLowerCase();

        adresse.value =
            nom && domaine.value
                ? nom + '@' + domaine.value
                : '';
    }

    identifiant.addEventListener(
        'input',
        actualiserAdresse
    );

    domaine.addEventListener(
        'change',
        actualiserAdresse
    );

    actualiserAdresse();
});