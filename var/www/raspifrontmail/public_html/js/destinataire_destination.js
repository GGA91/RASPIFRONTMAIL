"use strict";
(() => {
    const domaine = document.getElementById("domaine");
    const destination = document.getElementById("destination-smtp");
    if (!domaine || !destination) return;
    const actualiser = () => {
        destination.value = domaine.selectedOptions[0]?.dataset.destination || destination.dataset.inconnue;
    };
    domaine.addEventListener("change", actualiser);
    actualiser();
})();
