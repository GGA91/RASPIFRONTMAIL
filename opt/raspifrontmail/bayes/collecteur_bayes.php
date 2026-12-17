<?php
declare(strict_types=1);

// ==================================================
// RASPIFRONTMAIL
// Collecteur des statistiques Bayes
// Version 1.0
// ==================================================

date_default_timezone_set('UTC');

$statistiques = [
    'version_bayes' => null,
    'nb_spams'      => null,
    'nb_hams'       => null,
    'nb_tokens'     => null
];

$minimumSpams = 200;
$minimumHams = 200;

$collecteOK = 0;
$erreur = null;

$date = gmdate('Y-m-d H:i:s');

// --------------------------------------------------
// Collecte des informations Bayes
// --------------------------------------------------

try {

    $sortie = [];
    $codeRetour = 1;

    exec(
        'LC_ALL=C /usr/bin/timeout 30s ' .
        '/usr/bin/sa-learn --dump magic 2>&1',
        $sortie,
        $codeRetour
    );

    if ($codeRetour !== 0) {

        throw new RuntimeException(
            'Erreur sa-learn (code ' .
            $codeRetour . ') : ' .
            implode(' ', $sortie)
        );
    }

    $correspondances = [
        'bayes db version' => 'version_bayes',
        'nspam'            => 'nb_spams',
        'nham'             => 'nb_hams',
        'ntokens'          => 'nb_tokens'
    ];

    foreach ($sortie as $ligne) {

        if (preg_match(
            '/^\s*\S+\s+\S+\s+(\d+)\s+\S+\s+' .
            'non-token data:\s*(.+?)\s*$/',
            $ligne,
            $m
        )) {

            $nom = trim($m[2]);

            if (isset($correspondances[$nom])) {

                $statistiques[
                    $correspondances[$nom]
                ] = (int) $m[1];
            }
        }
    }

    foreach ($statistiques as $nom => $valeur) {

        if ($valeur === null) {

            throw new RuntimeException(
                "Compteur Bayes absent : $nom"
            );
        }
    }

    $collecteOK = 1;

} catch (Throwable $e) {

    $erreur = $e->getMessage();

    fwrite(
        STDERR,
        "ERREUR BAYES : $erreur\n"
    );
}

// --------------------------------------------------
// Enregistrement dans MariaDB
// --------------------------------------------------

try {

    $pdo = new PDO(
        'mysql:host=localhost;' .
        'dbname=frontmail_db;charset=utf8mb4',
        'spamass-milter',
        '',
        [
            PDO::ATTR_ERRMODE =>
                PDO::ERRMODE_EXCEPTION,

            PDO::ATTR_EMULATE_PREPARES =>
                false
        ]
    );

    $stmt = $pdo->prepare("
        INSERT INTO etat_bayes (
            date_releve,
            version_bayes,
            nb_spams,
            nb_hams,
            nb_tokens,
            minimum_spams,
            minimum_hams,
            collecte_ok,
            erreur
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?
        )
    ");

    $stmt->execute([
        $date,
        $statistiques['version_bayes'],
        $statistiques['nb_spams'],
        $statistiques['nb_hams'],
        $statistiques['nb_tokens'],
        $minimumSpams,
        $minimumHams,
        $collecteOK,
        $erreur
    ]);

    echo "====================================\n";
    echo " RASPIFRONTMAIL - Collecte Bayes\n";
    echo " $date UTC\n";
    echo "====================================\n";

    foreach ($statistiques as $nom => $valeur) {

        echo $nom . ' : ' .
            ($valeur ?? 'Indisponible') . "\n";
    }

    echo "Minimum spams : $minimumSpams\n";
    echo "Minimum hams  : $minimumHams\n";

    echo "Collecte      : " .
        ($collecteOK ? 'OK' : 'ECHEC') . "\n";

} catch (Throwable $e) {

    fwrite(
        STDERR,
        "ERREUR MariaDB : " .
        $e->getMessage() . PHP_EOL
    );

    exit(1);
}

exit($collecteOK ? 0 : 1);
