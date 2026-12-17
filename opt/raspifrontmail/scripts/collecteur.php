<?php
declare(strict_types=1);

// ==================================================
// RASPIFRONTMAIL
// Programme principal de collecte
// Version 1.0
// ==================================================

date_default_timezone_set('UTC');

$debut = microtime(true);

$programmes = [
    'Système et file Postfix' => 'collecteur_systeme.php',
    'Postfix et SpamAssassin' => 'collecteur_journaux.php',
    'Antivirus ClamAV' => 'analyse_clamav.php'
];

$erreurs = 0;

echo "============================================\n";
echo " RASPIFRONTMAIL - Collecte générale\n";
echo " " . gmdate('Y-m-d H:i:s') . " UTC\n";
echo "============================================\n";

foreach ($programmes as $nom => $programme) {

    echo "\n============================================\n";
    echo " $nom\n";
    echo "============================================\n\n";

    $fichier = __DIR__ . '/' . $programme;

    if (!is_readable($fichier)) {

        fwrite(
            STDERR,
            "ERREUR : fichier inaccessible : $fichier\n"
        );

        $erreurs++;
        continue;
    }

    $codeRetour = 0;

    passthru(
        escapeshellarg(PHP_BINARY) . ' ' .
        escapeshellarg($fichier),
        $codeRetour
    );

    if ($codeRetour !== 0) {

        $erreurs++;

        fwrite(
            STDERR,
            "\nECHEC : $nom (code $codeRetour)\n"
        );

    } else {

        echo "\nOK : $nom\n";
    }
}

$duree = microtime(true) - $debut;

echo "\n============================================\n";
echo " BILAN DE LA COLLECTE\n";
echo "============================================\n";

printf(
    "Collecteurs réussis : %d / %d\n",
    count($programmes) - $erreurs,
    count($programmes)
);

printf("Erreurs             : %d\n", $erreurs);
printf("Durée totale        : %.3f secondes\n", $duree);

echo "Fin                 : " .
    gmdate('Y-m-d H:i:s') . " UTC\n";

exit($erreurs > 0 ? 1 : 0);