<?php
declare(strict_types=1);

require_once __DIR__ . '/connexion.php';
require_once __DIR__ . '/gestion_journaux.php';

// ==================================================
// RASPIFRONTMAIL
// Collecteur antivirus ClamAV
// Version 1.1
// ==================================================

const JOURNAUX_CLAMAV = [
    'clamav-daemon'    => '/var/log/clamav/clamav.log',
    'clamav-milter'    => '/var/log/clamav/clamav-milter.log',
    'clamav-freshclam' => '/var/log/clamav/freshclam.log'
];

// --------------------------------------------------
// Analyse de la date des journaux ClamAV
// --------------------------------------------------

function fuseauSourceClamav(): DateTimeZone
{
    static $fuseau = null;

    if ($fuseau === null) {
        $configuration = require __DIR__ . '/configuration.php';
        $identifiant = is_array($configuration)
            ? ($configuration['fuseau_horaire_journaux_clamav'] ?? null)
            : null;

        if (!is_string($identifiant) || trim($identifiant) === '') {
            throw new RuntimeException(
                'Fuseau horaire source des journaux ClamAV non configure.'
            );
        }

        $fuseau = new DateTimeZone(trim($identifiant));
    }

    return $fuseau;
}

function lireDateClamav(string $ligne): ?array
{
    if (!preg_match(
        '/^(.+?)\s+->\s+(.*)$/',
        $ligne,
        $m
    )) {
        return null;
    }

    $dateTexte = preg_replace(
        '/\s+/',
        ' ',
        trim($m[1])
    );

    $date = DateTimeImmutable::createFromFormat(
        '!D M j H:i:s Y',
        $dateTexte,
        fuseauSourceClamav()
    );

    $erreurs = DateTimeImmutable::getLastErrors();

    if ($date === false ||
        ($erreurs !== false &&
         ($erreurs['warning_count'] > 0 ||
          $erreurs['error_count'] > 0))) {
        return null;
    }

    return [
        'date' => $date
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s.u'),

        'message' => $m[2]
    ];
}

// --------------------------------------------------
// Analyse des événements antivirus
// --------------------------------------------------

function analyserClamav(
    string $source,
    string $ligne,
    array $info
): ?array {

    $message = $info['message'];

    $e = [
        'date_evenement' => $info['date'],
        'source'         => $source,
        'type_evenement' => null,
        'nom_virus'      => null,
        'est_test'       => null,
        'expediteur'     => null,
        'destinataire'   => null,
        'message_log'   => $ligne,
        'empreinte'     => hash(
            'sha256',
            $source . "\0" . $ligne,
            true
        )
    ];

    // Message sain

    if ($source === 'clamav-milter' &&
        preg_match(
            '/^Clean message from <([^>]*)> to <([^>]*)>/i',
            $message,
            $r
        )) {

        $e['type_evenement'] = 'message_sain';
        $e['expediteur'] = $r[1];
        $e['destinataire'] = $r[2];
    }

    // Message infecté

    elseif ($source === 'clamav-milter' &&
        preg_match(
            '/^Message from <([^>]*)> to <([^>]*)> infected by (.+)$/i',
            $message,
            $r
        )) {

        $e['type_evenement'] = 'message_infecte';
        $e['expediteur'] = $r[1];
        $e['destinataire'] = $r[2];
        $e['nom_virus'] = trim($r[3]);
    }

    // Détection par le moteur ClamAV

    elseif ($source === 'clamav-daemon' &&
        preg_match(
            '/^(.+?):\s+([^\s(]+)(?:\([^)]*\))?\s+FOUND$/',
            $message,
            $r
        )) {

        $e['type_evenement'] = 'detection_moteur';
        $e['nom_virus'] = $r[2];
    }

    // Erreur de communication ou autre erreur

    elseif (str_starts_with($message, 'ERROR:')) {

        $e['type_evenement'] = 'erreur';
    }

    // Avertissement de version

    elseif (
        str_contains($message, 'installation is OUTDATED') ||
        str_contains($message, 'Recommended version:')
    ) {

        $e['type_evenement'] = 'version_obsolete';
    }

    // Autres avertissements

    elseif (str_starts_with($message, 'WARNING:')) {

        $e['type_evenement'] = 'warning';
    }

    // Démarrage du service

    elseif (str_starts_with($message, '+++ Started')) {

        $e['type_evenement'] = 'demarrage';
    }

    // Rechargement des signatures

    elseif (str_contains(
        $message,
        'Database correctly reloaded'
    )) {

        $e['type_evenement'] = 'rechargement_signatures';
    }

    else {
        return null;
    }

    // Identification des tests antivirus EICAR

    if ($e['nom_virus'] !== null) {

        $e['est_test'] = stripos(
            $e['nom_virus'],
            'Eicar'
        ) !== false ? 1 : 0;
    }

    return $e;
}


 // --------------------------------------------------
 // Récupération des informations antivirus
 // --------------------------------------------------

function analyserEtatAntivirus(
    string $source,
    array $info,
    array &$etat
): void {

    $message = $info['message'];
    $date = $info['date'];

    // ==================================================
    // CLAMAV-DAEMON
    // ==================================================

    if ($source === 'clamav-daemon') {

        // Nombre de signatures chargées

        if (preg_match(
            '/Database correctly reloaded \((\d+) signatures\)/',
            $message,
            $r
        )) {

            if (
                $etat['dernier_rechargement'] === null ||
                $date >= $etat['dernier_rechargement']
            ) {

                $etat['nombre_signatures'] = (int)$r[1];
                $etat['dernier_rechargement'] = $date;
            }
        }

        // Dernier autocontrôle de la base antivirus

        if (str_contains(
            $message,
            'SelfCheck: Database status OK'
        )) {

            if (
                $etat['dernier_autocontrole'] === null ||
                $date >= $etat['dernier_autocontrole']
            ) {

                $etat['dernier_autocontrole'] = $date;
            }
        }
    }

    // ==================================================
    // CLAMAV-FRESHCLAM
    // ==================================================

    if ($source === 'clamav-freshclam') {

        // --------------------------------------------------
        // Initialisation du suivi chronologique
        // --------------------------------------------------

        $etat['date_cycle'] ??= null;
        $etat['date_version_moteur'] ??= null;
        $etat['dates_bases'] ??= [];
        $etat['bases_verifiees'] ??= [];
        $etat['erreur_mise_a_jour'] ??= false;

        // --------------------------------------------------
        // Versions du moteur antivirus
        // --------------------------------------------------

        if (preg_match(
            '/Local version:\s+(\S+)\s+Recommended version:\s+(\S+)/',
            $message,
            $r
        )) {

            if (
                $etat['date_version_moteur'] === null ||
                $date >= $etat['date_version_moteur']
            ) {

                $etat['version_installee'] = $r[1];
                $etat['version_recommandee'] = $r[2];
                $etat['date_version_moteur'] = $date;
            }
        }

        // --------------------------------------------------
        // Début d'un nouveau cycle de vérification
        // --------------------------------------------------

        if (str_contains(
            $message,
            'ClamAV update process started'
        )) {

            if (
                $etat['date_cycle'] === null ||
                $date >= $etat['date_cycle']
            ) {

                $etat['date_cycle'] = $date;
                $etat['bases_verifiees'] = [];
                $etat['erreur_mise_a_jour'] = false;

                if (
                    $etat['derniere_verification'] === null ||
                    $date >= $etat['derniere_verification']
                ) {

                    $etat['signatures_a_jour'] = null;
                }
            }
        }

        // --------------------------------------------------
        // Ignorer les événements antérieurs au cycle courant
        // --------------------------------------------------

        if (
            $etat['date_cycle'] !== null &&
            $date < $etat['date_cycle']
        ) {
            return;
        }

        // --------------------------------------------------
        // Versions des bases de signatures
        // --------------------------------------------------

        if (preg_match(
            '/^(daily|main|bytecode)\.(?:cld|cvd)\s+' .
            '(?:database is up-to-date|updated)' .
            '\s+\(version:\s*(\d+)/i',
            $message,
            $r
        )) {

            $base = strtolower($r[1]);
            $version = (int)$r[2];

            // Empêcher une ancienne version de remplacer
            // une version plus récente déjà connue

            if (
                !isset($etat['dates_bases'][$base]) ||
                $date >= $etat['dates_bases'][$base]
            ) {

                $cle = 'version_' . $base;

                if (
                    $etat[$cle] === null ||
                    $version >= (int)$etat[$cle]
                ) {

                    $etat[$cle] = $version;
                }

                $etat['dates_bases'][$base] = $date;
            }

            // Base vérifiée pendant le cycle courant

            $etat['bases_verifiees'][$base] = true;

            // Les trois bases doivent avoir été vérifiées
            // avant de considérer le cycle comme réussi

            if (
                $etat['date_cycle'] !== null &&
                count($etat['bases_verifiees']) === 3 &&
                !$etat['erreur_mise_a_jour']
            ) {

                if (
                    $etat['derniere_verification'] === null ||
                    $date >= $etat['derniere_verification']
                ) {

                    $etat['derniere_verification'] = $date;
                    $etat['signatures_a_jour'] = 1;
                }
            }
        }

        // --------------------------------------------------
        // Erreur pendant la mise à jour
        // --------------------------------------------------

        if (str_starts_with($message, 'ERROR:')) {

            $etat['erreur_mise_a_jour'] = true;

            if (
                $etat['derniere_verification'] === null ||
                $date >= $etat['derniere_verification']
            ) {

                // Impossible de garantir que les bases
                // sont actuellement à jour

                $etat['signatures_a_jour'] = null;
            }
        }
    }
}

// ==================================================
// Programme principal
// ==================================================

$pdo = null;
$verrou = false;

try {

    fuseauSourceClamav();

    $pdo = connexionDB();

    $verrou = (int)$pdo->query(
        "SELECT GET_LOCK('frontmail_clamav', 0)"
    )->fetchColumn() === 1;

    if (!$verrou) {
        throw new RuntimeException(
            'Une collecte ClamAV est déjà en cours'
        );
    }

    $etat = [
        'version_installee'      => null,
        'version_recommandee'    => null,
        'nombre_signatures'      => null,
        'version_daily'          => null,
        'version_main'           => null,
        'version_bytecode'       => null,
        'derniere_verification'  => null,
        'dernier_rechargement'   => null,
        'dernier_autocontrole'   => null,
        'signatures_a_jour'      => null,
        'bases_verifiees'        => [],
        'erreur_mise_a_jour'     => false
    ];

    // --------------------------------------------------
    // Récupération du dernier état antivirus connu
    // --------------------------------------------------

    $dernierEtat = $pdo->query("
        SELECT
            version_installee,
            version_recommandee,
            nombre_signatures,
            version_daily,
            version_main,
            version_bytecode,
            derniere_verification,
            dernier_rechargement,
            dernier_autocontrole,
            signatures_a_jour
        FROM etat_antivirus
        ORDER BY id DESC
        LIMIT 1
    ")->fetch();

    if ($dernierEtat !== false) {

        foreach ($dernierEtat as $cle => $valeur) {

            $etat[$cle] = $valeur;
        }
    }    
    
    $compteurs = [
        'lignes'     => 0,
        'insertions' => 0,
        'doublons'   => 0,
        'types'      => []
    ];

    $pdo->beginTransaction();

    $stmt = $pdo->prepare("
        INSERT INTO evenements_virus (
            date_evenement,
            source,
            type_evenement,
            nom_virus,
            est_test,
            expediteur,
            destinataire,
            message_log,
            empreinte
        ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE id = id
    ");

    // --------------------------------------------------
    // Lecture des journaux ClamAV et de leurs archives
    // --------------------------------------------------

    foreach (JOURNAUX_CLAMAV as $source => $fichier) {

        // Archives anciennes, puis journal courant

        $journaux = listerArchives($fichier);
        $journaux[] = $fichier;

        foreach ($journaux as $journal) {

            echo "Lecture : $journal\n";

            $handle = ouvrirJournal($journal);

            try {

                while (($ligne = fgets($handle)) !== false) {

                    if (!str_ends_with($ligne, "\n")) {
                        break;
                    }

                    $ligne = rtrim($ligne, "\r\n");

                    $compteurs['lignes']++;

                    $info = lireDateClamav($ligne);

                    if ($info === null) {
                        continue;
                    }

                    analyserEtatAntivirus(
                        $source,
                        $info,
                        $etat
                    );

                    $evenement = analyserClamav(
                        $source,
                        $ligne,
                        $info
                    );

                    if ($evenement === null) {
                        continue;
                    }

                    $stmt->execute(
                        array_values($evenement)
                    );

                    if ($stmt->rowCount() === 1) {

                        $compteurs['insertions']++;

                        $type = $evenement['type_evenement'];

                        $compteurs['types'][$type] =
                            ($compteurs['types'][$type] ?? 0) + 1;

                    } else {

                        $compteurs['doublons']++;
                    }
                }

                if (!feof($handle)) {
                    throw new RuntimeException(
                        "Lecture interrompue : $journal"
                    );
                }

            } finally {

                fclose($handle);
            }
        }
    }

    // --------------------------------------------------
    // Enregistrement de l'état antivirus
    // --------------------------------------------------

    $stmt = $pdo->prepare("
        INSERT INTO etat_antivirus (
            date_releve,
            version_installee,
            version_recommandee,
            nombre_signatures,
            version_daily,
            version_main,
            version_bytecode,
            derniere_verification,
            dernier_rechargement,
            dernier_autocontrole,
            signatures_a_jour
        ) VALUES (
            UTC_TIMESTAMP(6),
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
        )
    ");

    $stmt->execute([
        $etat['version_installee'],
        $etat['version_recommandee'],
        $etat['nombre_signatures'],
        $etat['version_daily'],
        $etat['version_main'],
        $etat['version_bytecode'],
        $etat['derniere_verification'],
        $etat['dernier_rechargement'],
        $etat['dernier_autocontrole'],
        $etat['signatures_a_jour']
    ]);

    $pdo->commit();

    // --------------------------------------------------
    // Compte rendu
    // --------------------------------------------------

    echo "\nCollecte ClamAV terminée\n";
    echo "-------------------------\n";

    printf(
        "Lignes lues        : %d\n",
        $compteurs['lignes']
    );

    printf(
        "Événements ajoutés : %d\n",
        $compteurs['insertions']
    );

    printf(
        "Doublons ignorés   : %d\n",
        $compteurs['doublons']
    );

    echo "\n";

    ksort($compteurs['types']);

    foreach ($compteurs['types'] as $type => $nombre) {

        printf("%-30s : %d\n", $type, $nombre);
    }

    echo "\nÉtat antivirus\n";
    echo "-------------------------\n";

    foreach ($etat as $cle => $valeur) {

        if (is_array($valeur) || is_bool($valeur)) {
            continue;
        }

        printf(
            "%-25s : %s\n",
            $cle,
            $valeur ?? 'Inconnu'
        );
    }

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

    if ($pdo !== null && $verrou) {

        $pdo->query(
            "SELECT RELEASE_LOCK('frontmail_clamav')"
        );
    }
}
