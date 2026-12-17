<?php

declare(strict_types=1);

// --------------------------------------------------
// RASPIFRONTMAIL
// Bibliotheque d'administration SMTP sortante
// Version 1.1
// --------------------------------------------------

const SMTP_SORTANT_JSON_MAX = 16384;


// --------------------------------------------------
// Execution securisee d'un moteur Python
// --------------------------------------------------

function executerCommandeSMTP(
    array $commande,
    #[\SensitiveParameter]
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

        if (strlen($json) > SMTP_SORTANT_JSON_MAX) {

            throw new InvalidArgumentException(
                'Demande SMTP trop volumineuse.'
            );
        }
    }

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
            'Impossible de lancer le moteur SMTP.'
        );
    }

    try {

        $position = 0;
        $longueur = strlen($json);

        while ($position < $longueur) {

            $ecrits = fwrite(
                $tuyaux[0],
                substr($json, $position)
            );

            if ($ecrits === false || $ecrits === 0) {

                throw new RuntimeException(
                    'Transmission SMTP impossible.'
                );
            }

            $position += $ecrits;
        }

        fclose($tuyaux[0]);

        $sortie = stream_get_contents($tuyaux[1]);

        if ($sortie === false) {

            throw new RuntimeException(
                'Lecture du resultat SMTP impossible.'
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

    try {

        $resultat = json_decode(
            $sortie,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

    } catch (JsonException) {

        throw new RuntimeException(
            'Reponse du moteur SMTP invalide.'
        );
    }

    if (!is_array($resultat)) {

        throw new RuntimeException(
            'Format de reponse SMTP inattendu.'
        );
    }

    return [
        'code' => $codeRetour,
        'donnees' => $resultat
    ];
}


// --------------------------------------------------
// Consultation de la configuration
// --------------------------------------------------

function consulterEtatSMTP(): array
{
    $execution = executerCommandeSMTP([
        '/usr/bin/sudo',
        '-n',
        '/usr/local/sbin/frontmail-etat-smtp-sortant'
    ]);

    $resultat = $execution['donnees'];

    if (
        $execution['code'] !== 0
        || isset($resultat['erreur'])
        || !isset(
            $resultat['serveur'],
            $resultat['application']
        )
    ) {

        throw new RuntimeException(
            'Consultation SMTP impossible.'
        );
    }

    return $resultat;
}


// --------------------------------------------------
// Verification du resultat d'une operation
// --------------------------------------------------

function verifierResultatSMTP(array $execution): array
{
    $resultat = $execution['donnees'];

    if (
        !isset($resultat['ok'])
        || !is_bool($resultat['ok'])
        || (
            ($execution['code'] === 0)
            !== $resultat['ok']
        )
    ) {

        throw new RuntimeException(
            'Resultat du moteur SMTP incoherent.'
        );
    }

    return $resultat;
}


// --------------------------------------------------
// Simulation et modification
// --------------------------------------------------

function gererConfigurationSMTP(
    string $action,
    #[\SensitiveParameter]
    array $donnees
): array {

    if (!in_array(
        $action,
        ['simuler', 'modifier'],
        true
    )) {

        throw new InvalidArgumentException(
            'Action SMTP non autorisee.'
        );
    }

    ignore_user_abort(true);
    set_time_limit(600);

    $execution = executerCommandeSMTP(
        [
            '/usr/bin/sudo',
            '-n',
            '/usr/local/sbin/'
                . 'frontmail-gestion-smtp-sortant',
            $action
        ],
        $donnees
    );

    return verifierResultatSMTP($execution);
}


// --------------------------------------------------
// Diagnostic et envoi de test
// --------------------------------------------------

function testerConfigurationSMTP(
    string $action,
    string $langue = 'fr'
): array {

    if (!in_array(
        $action,
        ['diagnostiquer', 'envoyer'],
        true
    )) {

        throw new InvalidArgumentException(
            'Action de test SMTP non autorisee.'
        );
    }

    set_time_limit(300);

    $execution = executerCommandeSMTP([
        '/usr/bin/sudo',
        '-n',
        '/usr/local/sbin/frontmail-test-smtp-sortant',
        $action
    ], $action === 'envoyer' ? ['langue' => $langue === 'en' ? 'en' : 'fr'] : null);

    return verifierResultatSMTP($execution);
}


// --------------------------------------------------
// Lecture des parametres applicatifs
// --------------------------------------------------

function lireConfigurationApplicativeSMTP(): array
{
    $fichier = '/etc/frontmail/smtp-sortant.json';

    $contenu = file_get_contents($fichier);

    if ($contenu === false) {

        throw new RuntimeException(
            'Configuration applicative SMTP inaccessible.'
        );
    }

    $configuration = json_decode(
        $contenu,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($configuration)
        || !isset(
            $configuration['adresse_expediteur'],
            $configuration['nom_expediteur'],
            $configuration['destinataire_notifications']
        )
    ) {

        throw new RuntimeException(
            'Configuration applicative SMTP invalide.'
        );
    }

    foreach ([
        'adresse_expediteur',
        'destinataire_notifications'
    ] as $cle) {

        if (
            !is_string($configuration[$cle])
            || !filter_var(
                $configuration[$cle],
                FILTER_VALIDATE_EMAIL
            )
        ) {

            throw new RuntimeException(
                'Adresse SMTP applicative invalide.'
            );
        }
    }

    if (
        !is_string($configuration['nom_expediteur'])
        || preg_match(
            '/[\x00-\x1F\x7F]/',
            $configuration['nom_expediteur']
        )
    ) {

        throw new RuntimeException(
            'Nom expediteur invalide.'
        );
    }

    return [
        'adresse_expediteur' =>
            $configuration['adresse_expediteur'],

        'nom_expediteur' =>
            $configuration['nom_expediteur'],

        'destinataire_notifications' =>
            $configuration['destinataire_notifications']
    ];
}


// --------------------------------------------------
// Soumission locale a Postfix (sans sudo ni shell)
// Le succes signifie uniquement que Postfix a accepte
// le message dans sa file, pas sa reception finale.
// --------------------------------------------------

function envoyerMessageSMTP(
    string $destinataire,
    string $sujet,
    #[\SensitiveParameter]
    string $message
): bool {

    try {

        $configuration = lireConfigurationApplicativeSMTP();
        $expediteur = $configuration['adresse_expediteur'];
        $nom = $configuration['nom_expediteur'];

        foreach ([$expediteur, $destinataire] as $adresse) {
            if (
                strlen($adresse) > 254
                || !filter_var($adresse, FILTER_VALIDATE_EMAIL)
                || preg_match('/[\x00-\x20\x7F-\xFF]/', $adresse)
                || str_starts_with($adresse, '-')
            ) {
                throw new InvalidArgumentException('Adresse SMTP invalide.');
            }
        }

        foreach ([$nom, $sujet] as $valeur) {
            if (
                $valeur === ''
                || strlen($valeur) > 512
                || preg_match('/[\x00-\x1F\x7F]/', $valeur)
                || !mb_check_encoding($valeur, 'UTF-8')
            ) {
                throw new InvalidArgumentException('En-tete SMTP invalide.');
            }
        }

        if (strlen($message) > 1048576 || !mb_check_encoding($message, 'UTF-8')) {
            throw new InvalidArgumentException('Message SMTP invalide.');
        }

        $nomEncode = mb_encode_mimeheader($nom, 'UTF-8', 'B', "\r\n", 6);
        // Encoder aussi les noms ASCII avec ponctuation (phrase RFC 5322).
        if (!str_contains($nomEncode, '=?')) {
            $nomEncode = '"' . addcslashes($nom, "\\\"") . '"';
        }
        $sujetEncode = mb_encode_mimeheader($sujet, 'UTF-8', 'B', "\r\n", 9);

        $courrier = 'From: ' . $nomEncode . ' <' . $expediteur . ">\r\n"
            . 'To: ' . $destinataire . "\r\n"
            . 'Subject: ' . $sujetEncode . "\r\n"
            . 'Date: ' . date(DATE_RFC2822) . "\r\n"
            . "MIME-Version: 1.0\r\n"
            . "Content-Type: text/plain; charset=UTF-8\r\n"
            . "Content-Transfer-Encoding: base64\r\n\r\n"
            . chunk_split(base64_encode($message), 76, "\r\n");

        $processus = proc_open(
            ['/usr/sbin/sendmail', '-i', '-f', $expediteur, '--', $destinataire],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'],
                2 => ['file', '/dev/null', 'w']],
            $tuyaux
        );

        if (!is_resource($processus)) {
            throw new RuntimeException('Soumission Postfix indisponible.');
        }

        $complet = false;
        try {
            $position = 0;
            $longueur = strlen($courrier);
            while ($position < $longueur) {
                $ecrits = fwrite($tuyaux[0], substr($courrier, $position));
                if ($ecrits === false || $ecrits === 0) {
                    throw new RuntimeException('Transmission Postfix impossible.');
                }
                $position += $ecrits;
            }
            $complet = true;
        } finally {
            fclose($tuyaux[0]);
            if (!$complet) {
                proc_terminate($processus);
            }
            $code = proc_close($processus);
        }

        if ($code !== 0) {
            throw new RuntimeException('Soumission Postfix refusee.');
        }

        return true;

    } catch (Throwable $e) {
        // Ne jamais journaliser le corps du message ni le jeton de reset.
        error_log('RASPIFRONTMAIL : echec soumission locale SMTP.');
        return false;
    }
}

// Traduction des résultats moteur, sans exposer de données techniques inconnues.
function traduireResultatSMTPSortant(array $resultat, bool $test = false): string
{
    $ok = ($resultat['ok'] ?? false) === true;
    $code = $resultat[$ok ? 'code_message' : 'code_erreur'] ?? null;
    $cle = is_string($code) ? ($test ? $code : 'moteur_' . $code) : '';
    $cles = [
        'moteur_postfix_occupe',
        'moteur_action_interdite',
        'moteur_action_attendue',
        'moteur_restauration_ok',
        'moteur_restauration_echec',
        'moteur_destinataire_invalide',
        'moteur_expediteur_invalide',
        'moteur_auth_incompatible',
        'moteur_secret_requis',
        'moteur_secret_espaces',
        'moteur_identifiant_invalide',
        'moteur_identifiant_requis',
        'moteur_auth_sans_tls',
        'moteur_auth_invalide',
        'moteur_chiffrement_invalide',
        'moteur_port_invalide',
        'moteur_serveur_invalide',
        'moteur_json_parametre',
        'moteur_obligatoire',
        'moteur_caracteres',
        'moteur_longueur',
        'moteur_type',
        'moteur_objet_attendu',
        'moteur_json_invalide',
        'moteur_demande_taille',
        'moteur_simulation_ok',
        'moteur_aucun_changement',
        'moteur_configuration_ok',
        'moteur_sauvegarde_ok',
        'moteur_interne',
        'test_consultation',
        'test_verrou',
        'test_postfix_occupe',
        'test_configuration_inactive',
        'test_tls_mode',
        'test_auth_sans_tls',
        'test_sasl_permissions',
        'test_identifiants_indisponibles',
        'test_adresse_invalide',
        'test_nom_invalide',
        'test_certificat',
        'test_tls',
        'test_dns',
        'test_delai',
        'test_connexion',
        'test_auth',
        'test_fonction',
        'test_commande',
        'test_communication',
        'test_message_ok',
        'test_diagnostic_ok',
        'test_action_interdite',
    ];
    if (!in_array($cle, $cles, true)) {
        return t($ok ? 'smtp_sortant.operation_ok' : 'smtp_sortant.operation_refusee');
    }
    $parametres = [];
    $champ = $resultat['parametres_erreur']['champ'] ?? null;
    $champs = [
        'serveur' => 'serveur', 'port' => 'port', 'chiffrement' => 'chiffrement',
        'authentification' => 'authentification', 'identifiant' => 'identifiant',
        'mot_de_passe' => 'mot_de_passe', 'adresse_expediteur' => 'adresse_expediteur_court',
        'nom_expediteur' => 'nom_expediteur_court', 'destinataire_notifications' => 'destinataire_notifications_court'
    ];
    if (in_array($cle, ['moteur_type', 'moteur_longueur', 'moteur_caracteres', 'moteur_obligatoire'], true)) {
        if (!is_string($champ) || !isset($champs[$champ])) {
            return t('smtp_sortant.operation_refusee');
        }
        $parametres['champ'] = t('smtp_sortant.' . $champs[$champ]);
    }
    return t('smtp_sortant.' . $cle, $parametres);
}
