"use strict";

document.addEventListener("DOMContentLoaded", function () {

    const protocole = document.getElementById("protocole");
    const port = document.getElementById("port");

    if (!protocole || !port) {
        return;
    }

    protocole.addEventListener("change", function () {

        port.value = protocole.value === "IMAP"
            ? "993"
            : "995";

    });

});