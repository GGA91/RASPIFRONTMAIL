<?php

declare(strict_types=1);

// --------------------------------------------------
// RASPIFRONTMAIL
// Bibliotheque d'administration Fetchmail
// Version 1.0
// --------------------------------------------------

const FETCHMAIL_TAILLE_JSON_MAX = 16384;

// --------------------------------------------------
// Execution d'une commande Fetchmail
// --------------------------------------------------

function executerCommandeFetchmail(
    array $commande,
    ?array $donnees = null
): array {

    $json = '';

    if ($donnees !== null) {

        $json = json_encode(
            (object)$donnees,
            JSON_UNESCAPED_UNICODE
            | JSON_UNESCAPED_SLASHES
            | JSON_THROW_ON_ERROR
        );

        if (strlen($json) > FETCHMAIL_TAILLE_JSON_MAX) {

            throw new InvalidArgumentException(
                'Demande Fetchmail trop volumineuse.'
            );
        }
    }

    // Aucun passage par un interpreteur shell.

    $descripteurs = [

        0 => ['pipe', 'r'],

        1 => ['pipe', 'w'],

        2 => ['file', '/dev/null', 'w']
    ];

    $processus = proc_open(

        $commande,

        $descripteurs,

        $tuyaux
    );

    if (!is_resource($processus)) {

        throw new RuntimeException(
            'Impossible de lancer la commande Fetchmail.'
        );
    }

    $sortie = '';
    $codeRetour = 1;

    try {

        // Transmission integrale du JSON sur stdin.

        $longueur = strlen($json);
        $position = 0;

        while ($position < $longueur) {

            $ecrits = fwrite(

                $tuyaux[0],

                substr($json, $position)
            );

            if ($ecrits === false || $ecrits === 0) {

                throw new RuntimeException(
                    'Transmission JSON impossible.'
                );
            }

            $position += $ecrits;
        }

        // Fermeture de stdin indispensable :
        // Python attend la fin du flux.

        fclose($tuyaux[0]);

        $sortie = stream_get_contents($tuyaux[1]);

        if ($sortie === false) {

            throw new RuntimeException(
                'Lecture du resultat Fetchmail impossible.'
            );
        }

        fclose($tuyaux[1]);

    } finally {

        foreach ($tuyaux as $tuyau) {

            if (is_resource($tuyau)) {

                fclose($tuyau);
            }
        }

        $codeRetour = proc_close($processus);
    }

    // Ne jamais journaliser la sortie brute.

    try {

        $resultat = json_decode(

            $sortie,

            true,

            512,

            JSON_THROW_ON_ERROR
        );

    } catch (JsonException) {

        throw new RuntimeException(
            'Reponse JSON Fetchmail invalide.'
        );
    }

    if (!is_array($resultat)) {

        throw new RuntimeException(
            'Format de reponse Fetchmail invalide.'
        );
    }

    return [

        'code' => $codeRetour,

        'donnees' => $resultat
    ];
}


// --------------------------------------------------
// Consultation de l'etat Fetchmail
// --------------------------------------------------

function consulterEtatFetchmail(): array
{
    $execution = executerCommandeFetchmail([

        '/usr/bin/sudo',

        '-n',

        '/usr/local/sbin/frontmail-etat-fetchmail'
    ]);

    $resultat = $execution['donnees'];

    if (

        $execution['code'] !== 0

        || isset($resultat['erreur'])

        || !isset($resultat['fetchmail'])

    ) {

        throw new RuntimeException(
            'Consultation de l\'etat Fetchmail impossible.'
        );
    }

    return $resultat;
}


// --------------------------------------------------
// Consultation des comptes externes
// --------------------------------------------------

function consulterComptesFetchmail(): array
{
    $execution = executerCommandeFetchmail([

        '/usr/bin/sudo',

        '-n',

        '/usr/local/sbin/frontmail-liste-comptes-fetchmail'
    ]);

    $resultat = $execution['donnees'];

    if (

        $execution['code'] !== 0

        || isset($resultat['erreur'])

        || !isset($resultat['comptes'])

        || !is_array($resultat['comptes'])

    ) {

        throw new RuntimeException(
            'Consultation des comptes Fetchmail impossible.'
        );
    }

    return $resultat;
}


// --------------------------------------------------
// Recherche d'un compte par son identifiant permanent
// --------------------------------------------------

function rechercherCompteFetchmail(
    string $pollname
): array {

    $donnees = consulterComptesFetchmail();

    $correspondances = [];

    foreach ($donnees['comptes'] as $compte) {

        if (($compte['pollname'] ?? null) === $pollname) {

            $correspondances[] = $compte;
        }
    }

    if (count($correspondances) !== 1) {

        throw new RuntimeException(
            'Compte Fetchmail introuvable ou non unique.'
        );
    }

    return $correspondances[0];
}


// --------------------------------------------------
// Administration des comptes
// --------------------------------------------------

function gererCompteFetchmail(

    string $action,

    #[\SensitiveParameter]
    array $donnees

): array {

    $actionsAutorisees = [

        'simuler-ajout',

        'ajouter',

        'simuler-modification',

        'modifier',

        'simuler-activation',

        'activer',

        'simuler-desactivation',

        'desactiver',

        'simuler-suppression',

        'supprimer'
    ];

    if (!in_array($action, $actionsAutorisees, true)) {

        throw new InvalidArgumentException(
            'Action Fetchmail non autorisee.'
        );
    }

    // Une deconnexion du navigateur ne doit pas
    // interrompre une transaction en cours.

    ignore_user_abort(true);

    set_time_limit(0);

    $execution = executerCommandeFetchmail(

        [

            '/usr/bin/sudo',

            '-n',

            '/usr/local/sbin/'
            . 'frontmail-gestion-comptes-fetchmail',

            $action
        ],

        $donnees
    );

    $resultat = $execution['donnees'];

    if (

        !isset($resultat['ok'])

        || !is_bool($resultat['ok'])

    ) {

        throw new RuntimeException(
            'Resultat de gestion Fetchmail invalide.'
        );
    }

    if (

        ($execution['code'] === 0)

        !== $resultat['ok']

    ) {

        throw new RuntimeException(
            'Code retour Fetchmail incoherent.'
        );
    }

    return [

        'code' => $execution['code'],

        ...$resultat
    ];
}