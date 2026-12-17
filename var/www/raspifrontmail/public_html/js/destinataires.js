'use strict';

document.addEventListener('DOMContentLoaded', () => {

    const filtreDomaine =
        document.getElementById('filtre-domaine');

    const rechercheAdresse =
        document.getElementById('recherche-adresse');

    const compteur =
        document.getElementById('nombre-selection');

    const aucun =
        document.getElementById('aucun-destinataire');

    const lignes =
        document.querySelectorAll('.ligne-destinataire');

    const effacer =
        document.getElementById('effacer-filtres');

    function filtrerDestinataires() {

        const domaine = filtreDomaine.value;

        const recherche = rechercheAdresse.value
            .trim()
            .toLowerCase();

        let nombre = 0;

        lignes.forEach(ligne => {

            const adresse = ligne.dataset.adresse;

            const domaineAdresse = ligne.dataset.domaine;

            const domaineOK =
                domaine === ''
                || domaine === domaineAdresse;

            const rechercheOK =
                recherche === ''
                || adresse.includes(recherche);

            const visible = domaineOK && rechercheOK;

            ligne.hidden = !visible;

            if (visible) {
                nombre++;
            }
        });

        compteur.textContent =
            nombre.toLocaleString(compteur.dataset.locale || 'fr-FR');

        aucun.hidden = nombre !== 0;
    }

    filtreDomaine.addEventListener(
        'change',
        filtrerDestinataires
    );

    rechercheAdresse.addEventListener(
        'input',
        filtrerDestinataires
    );

    effacer.addEventListener('click', () => {

        filtreDomaine.value = '';
        rechercheAdresse.value = '';

        filtrerDestinataires();
    });

    filtrerDestinataires();
});
