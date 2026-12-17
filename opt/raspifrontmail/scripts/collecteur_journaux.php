<?php
declare(strict_types=1);
require_once __DIR__ . '/connexion.php';
require_once __DIR__ . '/analyse_spamassassin.php';
require_once __DIR__ . '/gestion_journaux.php';

// ==================================================
// RASPIFRONTMAIL
// Collecteur des journaux de messagerie
// Version 1.0 - Postfix
// ==================================================

const JOURNAL_POSTFIX = '/var/log/mail.log';

// --------------------------------------------------
// Analyse d'une ligne Postfix
// --------------------------------------------------

function analyserPostfix(string $ligne): ?array
{
    if (!preg_match(
        '~^(\S+)\s+\S+\s+postfix/([\w-]+)\[(\d+)\]:\s+(.*)$~',
        $ligne,
        $m
    )) {
        return null;
    }

    $date = new DateTimeImmutable($m[1]);

    $date = $date->setTimezone(
        new DateTimeZone('UTC')
    );

    $processus = $m[2];
    $pid = (int)$m[3];
    $message = $m[4];

    $e = [
        'date_evenement'       => $date->format('Y-m-d H:i:s.u'),
        'type_evenement'       => null,
        'processus'            => $processus,
        'pid'                  => $pid,
        'adresse_ip'           => null,
        'nom_hote'             => null,
        'queue_id'             => null,
        'expediteur'           => null,
        'destinataire'         => null,
        'domaine_destinataire' => null,
        'serveur_relais'       => null,
        'code_smtp'            => null,
        'code_dsn'             => null,
        'delai'                => null,
        'version_tls'          => null,
        'message_log'          => $ligne,
        'empreinte'            => hash('sha256', $ligne, true)
    ];

    // Connexion entrante

    if ($processus === 'smtpd' &&
        preg_match(
            '/^connect from (.+?)\[([^\]]+)\]/',
            $message,
            $r
        )) {

        $e['type_evenement'] = 'connexion';
        $e['nom_hote'] = $r[1];
        $e['adresse_ip'] = $r[2];
    }

    // Déconnexion

    elseif ($processus === 'smtpd' &&
        preg_match(
            '/^disconnect from (.+?)\[([^\]]+)\]/',
            $message,
            $r
        )) {

        $e['type_evenement'] = 'deconnexion';
        $e['nom_hote'] = $r[1];
        $e['adresse_ip'] = $r[2];
    }

    // Connexion interrompue

    elseif (preg_match(
        '/^(?:NOQUEUE: )?lost connection after (\S+) from (.+?)\[([^\]]+)\]/',
        $message,
        $r
    )) {

        $e['type_evenement'] =
            'abandon_' . strtolower($r[1]);

        $e['nom_hote'] = $r[2];
        $e['adresse_ip'] = $r[3];
    }

    // Connexion TLS

    elseif (preg_match(
        '/TLS connection established from (.+?)\[([^\]]+)\]:\s+(\S+)/',
        $message,
        $r
    )) {

        $e['type_evenement'] = 'connexion_tls';
        $e['nom_hote'] = $r[1];
        $e['adresse_ip'] = $r[2];
        $e['version_tls'] = $r[3];
    }

    // Rejet SMTP

    elseif (preg_match(
        '/^(?:NOQUEUE|[A-Za-z0-9]+): (?:milter-)?reject:/',
        $message
    )) {

        $e['type_evenement'] = 'rejet_smtp';

        if (stripos($message, 'User unknown') !== false) {

            $e['type_evenement'] =
                'destinataire_inconnu';

        } elseif (
            stripos($message, 'Relay access denied') !== false
        ) {

            $e['type_evenement'] =
                'relais_interdit';

        } elseif (
            str_contains($message, 'milter-reject:')
        ) {

            $e['type_evenement'] = 'rejet_milter';
        }

        if (preg_match(
            '/from (.+?)\[([^\]]+)\]:/',
            $message,
            $r
        )) {

            $e['nom_hote'] = $r[1];
            $e['adresse_ip'] = $r[2];
        }

        if (preg_match(
            '/:\s+(?:([245]\d{2})\s+)?([245]\.\d+\.\d+)/',
            $message,
            $r
        )) {

            $e['code_smtp'] =
                $r[1] !== '' ? (int)$r[1] : null;

            $e['code_dsn'] = $r[2];
        }
    }

    // Résultat d'une distribution

    elseif (preg_match(
        '/\bstatus=(sent|deferred|bounced)\b/',
        $message,
        $r
    )) {

        $e['type_evenement'] = match ($r[1]) {
            'sent'     => 'distribution_ok',
            'deferred' => 'distribution_differee',
            'bounced'  => 'distribution_echec'
        };
    }

    // Avertissements et erreurs

    elseif (preg_match(
        '/^(warning|error|fatal|panic):/',
        $message,
        $r
    )) {

        $e['type_evenement'] = $r[1];
    }

    // Autres lignes ignorées pour cette version

    else {
        return null;
    }

    // Identifiant Postfix

    if (preg_match(
        '/^([A-Za-z0-9]{5,40}):/',
        $message,
        $r
    )) {

        if (!in_array(strtolower($r[1]), [
            'noqueue', 'warning', 'error',
            'fatal', 'panic'
        ], true)) {
            $e['queue_id'] = $r[1];
        }
    }

    // Expéditeur

    if (preg_match('/\bfrom=<([^>]*)>/', $message, $r)) {
        $e['expediteur'] = $r[1];
    }

    // Destinataire

    if (preg_match('/\bto=<([^>]*)>/', $message, $r)) {

        $e['destinataire'] = $r[1];

        $position = strrpos($r[1], '@');

        if ($position !== false) {

            $e['domaine_destinataire'] =
                strtolower(substr($r[1], $position + 1));
        }
    }

    // Serveur relais

    if (preg_match('/\brelay=([^,]+)/', $message, $r)) {
        $e['serveur_relais'] = $r[1];
    }

    // Code DSN

    if (preg_match('/\bdsn=([^,]+)/', $message, $r)) {
        $e['code_dsn'] = $r[1];
    }

    // Délai de distribution

    if (preg_match('/\bdelay=([\d.]+)/', $message, $r)) {
        $e['delai'] = (float)$r[1];
    }

    return $e;
}

// --------------------------------------------------
// Lecture incrémentale d'un fichier
// --------------------------------------------------

function lireJournal(
    PDO $pdo,
    $handle,
    int $position,
    PDOStatement $stmt,
    array &$compteurs
): int {

    if (fseek($handle, $position) !== 0) {
        throw new RuntimeException(
            'Impossible de positionner la lecture'
        );
    }

    while (true) {

        $debut = ftell($handle);
        $ligne = fgets($handle);

        if ($ligne === false) {
            break;
        }

        // Ne pas importer une ligne encore incomplète

        if (!str_ends_with($ligne, "\n")) {

            fseek($handle, $debut);
            break;
        }

        $ligne = rtrim($ligne, "\r\n");

        $compteurs['lignes']++;

        // Analyse SpamAssassin

        analyserSpamAssassin(
            $pdo,
            $ligne,
            $compteurs
        );

        // Analyse Postfix

        $evenement = analyserPostfix($ligne);

        if ($evenement === null) {
            continue;
        }

        $stmt->execute(array_values($evenement));

        if ($stmt->rowCount() === 1) {

            $compteurs['insertions']++;

            $type = $evenement['type_evenement'];

            $compteurs['types'][$type] =
                ($compteurs['types'][$type] ?? 0) + 1;

        } else {

            $compteurs['doublons']++;
        }
    }

    return ftell($handle);
}

// --------------------------------------------------
// Programme principal
// --------------------------------------------------

$pdo = null;
$handle = null;
$archive = null;
$verrou = false;

try {

    $pdo = connexionDB();

    // Interdire deux collectes simultanées

    $verrou = (int)$pdo->query(
        "SELECT GET_LOCK('frontmail_journaux', 0)"
    )->fetchColumn() === 1;

    if (!$verrou) {
        throw new RuntimeException(
            'Une collecte est déjà en cours'
        );
    }

    $fichier = JOURNAL_POSTFIX;

    $compteurs = [
        'lignes'          => 0,
        'insertions'      => 0,
        'doublons'        => 0,
        'types'           => [],

        'spam_analyses'   => 0,
        'spam_detectes'   => 0,
        'spam_legitimes'  => 0,
        'spam_gtube'      => 0,
        'spam_enrichis'   => 0,
        'spam_doublons'   => 0,
        'spam_orphelins'  => 0
    ];

    $pdo->beginTransaction();

    // Récupération de la dernière position

    $stmtEtat = $pdo->prepare("
        SELECT *
        FROM collecte_etat
        WHERE fichier = ?
        FOR UPDATE
    ");

    $stmtEtat->execute([$fichier]);

    $etat = $stmtEtat->fetch();

    // Ouverture du journal actuel

    $handle = fopen($fichier, 'rb');

    if ($handle === false) {
        throw new RuntimeException(
            'Impossible de lire ' . $fichier
        );
    }

    $stat = fstat($handle);

    if ($stat === false) {
        throw new RuntimeException(
            'Impossible de lire les informations du fichier'
        );
    }

    // Préparation de la requête d'insertion

    $stmt = $pdo->prepare("
        INSERT INTO evenements_smtp (
            date_evenement,
            type_evenement,
            processus,
            pid,
            adresse_ip,
            nom_hote,
            queue_id,
            expediteur,
            destinataire,
            domaine_destinataire,
            serveur_relais,
            code_smtp,
            code_dsn,
            delai,
            version_tls,
            message_log,
            empreinte
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?,
            ?, ?, ?, ?, ?, ?, ?, ?
        )
        ON DUPLICATE KEY UPDATE id = id
    ");

    $position = 0;

    // --------------------------------------------------
    // Reprise de la lecture
    // --------------------------------------------------

    if ($etat !== false) {

        $memeFichier =
            (int)$etat['inode'] === (int)$stat['ino']
            && (int)$etat['device_id'] === (int)$stat['dev'];

        if ($memeFichier) {

            $position = (int)$etat['position_lecture'];

            if ($stat['size'] < $position) {

                echo "Journal tronqué : reprise au début\n";

                $position = 0;
            }

        } else {

            echo "Rotation du journal détectée\n";

            $archives = listerArchives($fichier);

            if (empty($archives)) {

                throw new RuntimeException(
                    'Rotation détectée mais aucune archive disponible'
                );
            }

            foreach ($archives as $ancien) {

                echo "Récupération archive : $ancien\n";

                $archive = ouvrirJournal($ancien);

                try {

                    lireJournal(
                        $pdo,
                        $archive,
                        0,
                        $stmt,
                        $compteurs
                    );

                } finally {

                    fclose($archive);
                    $archive = null;
                }
            }

            $position = 0;

                    }
                }

                // Lecture du journal courant

                $position = lireJournal(
                    $pdo,
                    $handle,
                    $position,
                    $stmt,
                    $compteurs
                );

                $statFinal = fstat($handle);

                if ($statFinal === false) {
                    throw new RuntimeException(
                        'Impossible de vérifier le journal'
                    );
                }

                // --------------------------------------------------
                // Sauvegarde de la position de lecture
                // --------------------------------------------------

                $stmtEtat = $pdo->prepare("
                    INSERT INTO collecte_etat (
                        fichier,
                        device_id,
                        inode,
                        position_lecture,
                        taille_fichier,
                        derniere_collecte,
                        lignes_traitees,
                        derniere_erreur
                    ) VALUES (?, ?, ?, ?, ?, UTC_TIMESTAMP(6), ?, NULL)
                    ON DUPLICATE KEY UPDATE
                        device_id = VALUES(device_id),
                        inode = VALUES(inode),
                        position_lecture = VALUES(position_lecture),
                        taille_fichier = VALUES(taille_fichier),
                        derniere_collecte = VALUES(derniere_collecte),
                        lignes_traitees =
                            lignes_traitees + VALUES(lignes_traitees),
                        derniere_erreur = NULL
                ");

    $stmtEtat->execute([
        $fichier,
        $statFinal['dev'],
        $statFinal['ino'],
        $position,
        $statFinal['size'],
        $compteurs['lignes']
    ]);

    $pdo->commit();

    // --------------------------------------------------
    // Compte rendu
    // --------------------------------------------------

    echo "\nCollecte Postfix terminée\n";
    echo "-------------------------\n";
    echo "Lignes lues       : {$compteurs['lignes']}\n";
    echo "Événements ajoutés: {$compteurs['insertions']}\n";
    echo "Doublons ignorés  : {$compteurs['doublons']}\n";
    echo "Position lecture  : $position octets\n\n";

    ksort($compteurs['types']);

    foreach ($compteurs['types'] as $type => $nombre) {

        printf("%-30s : %d\n", $type, $nombre);
    }
    echo "\nCollecte SpamAssassin\n";
    echo "-------------------------\n";

    printf(
        "Analyses ajoutées   : %d\n",
        $compteurs['spam_analyses']
    );

    printf(
        "Messages légitimes  : %d\n",
        $compteurs['spam_legitimes']
    );

    printf(
        "Spams détectés      : %d\n",
        $compteurs['spam_detectes']
    );

    printf(
        "Tests GTUBE         : %d\n",
        $compteurs['spam_gtube']
    );

    printf(
        "Analyses enrichies  : %d\n",
        $compteurs['spam_enrichis']
    );

    printf(
        "Doublons ignorés    : %d\n",
        $compteurs['spam_doublons']
    );

    printf(
        "Résultats orphelins : %d\n",
        $compteurs['spam_orphelins']
    );

} catch (Throwable $e) {

    if ($pdo !== null && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    fwrite(
        STDERR,
        "ERREUR : " . $e->getMessage() . PHP_EOL
    );

    exit(1);

} finally {

    if (is_resource($handle)) {
        fclose($handle);
    }

    if (is_resource($archive)) {
        fclose($archive);
    }

    if ($pdo !== null && $verrou) {
        $pdo->query(
            "SELECT RELEASE_LOCK('frontmail_journaux')"
        );
    }
}
