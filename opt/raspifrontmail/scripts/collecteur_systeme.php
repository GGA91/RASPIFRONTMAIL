<?php
declare(strict_types=1);

require_once __DIR__ . '/connexion.php';

// --------------------------------------------------
// RASPIFRONTMAIL
// Collecteur des informations systeme
// Supervision fonctionnelle de Fetchmail
// --------------------------------------------------


// --------------------------------------------------
// Lecture des informations mémoire
// --------------------------------------------------

function lireMemoire(): array
{
    $mem = [];

    foreach (file('/proc/meminfo') as $ligne) {
        if (preg_match('/^(\w+):\s+(\d+)\s+kB/', $ligne, $m)) {
            $mem[$m[1]] = (int)$m[2] * 1024;
        }
    }

    return $mem;
}


// --------------------------------------------------
// Lecture des compteurs CPU
// --------------------------------------------------

function lireCPU(): array
{
    $ligne = file('/proc/stat')[0];

    $valeurs = preg_split('/\s+/', trim($ligne));

    array_shift($valeurs);

    $valeurs = array_map('intval', $valeurs);

    return [
        'total' => array_sum(array_slice($valeurs, 0, 8)),
        'idle'  => $valeurs[3] + $valeurs[4]
    ];
}


function utilisationCPU(): ?float
{
    $avant = lireCPU();

    usleep(1000000);

    $apres = lireCPU();

    $total = $apres['total'] - $avant['total'];
    $idle  = $apres['idle'] - $avant['idle'];

    return $total > 0
        ? round(100 * (1 - $idle / $total), 2)
        : null;
}


// --------------------------------------------------
// Température du Raspberry Pi
// --------------------------------------------------

function temperatureCPU(): ?float
{
    $fichier = '/sys/class/thermal/thermal_zone0/temp';

    if (!is_readable($fichier)) {
        return null;
    }

    return round(
        (float)file_get_contents($fichier) / 1000,
        2
    );
}


// --------------------------------------------------
// Etat fonctionnel de Fetchmail
// --------------------------------------------------

function lireEtatFetchmail(): string
{
    $sortie = [];
    $codeRetour = 1;

    exec(
        '/usr/bin/sudo -n '
        . '/usr/local/sbin/frontmail-etat-fetchmail '
        . '2>/dev/null',
        $sortie,
        $codeRetour
    );

    if ($codeRetour !== 0) {

        echo "Fetchmail : echec de la consultation"
            . " - code $codeRetour\n";

        return 'unknown';
    }

    try {

        $donnees = json_decode(
            implode("\n", $sortie),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            !is_array($donnees)
            || isset($donnees['erreur'])
        ) {
            return 'unknown';
        }

        // Verification des indicateurs fonctionnels.

        foreach ([
            'operationnel',
            'arret_administratif',
            'attente_compte_actif'
        ] as $champ) {

            if (
                !isset($donnees[$champ])
                || !is_bool($donnees[$champ])
            ) {
                return 'unknown';
            }
        }

        // Arret administratif volontaire.

        if ($donnees['arret_administratif']) {

            return 'arret_administratif';
        }

        // Verification de la lecture des comptes.

        if (
            !isset(
                $donnees['nombre_comptes'],
                $donnees['nombre_actifs']
            )
            || !is_int($donnees['nombre_comptes'])
            || !is_int($donnees['nombre_actifs'])
            || $donnees['nombre_comptes'] < 0
            || $donnees['nombre_actifs'] < 0
            || $donnees['nombre_actifs']
                > $donnees['nombre_comptes']
        ) {

            return 'unknown';
        }

        // Fonctionnement normal.

        if ($donnees['operationnel']) {

            return 'active';
        }

        // Aucun compte actif : arret normal.

        if ($donnees['attente_compte_actif']) {

            return 'attente_compte_actif';
        }

        // Anomalie fonctionnelle.

        return 'degrade';

    } catch (Throwable) {

        echo "Fetchmail : reponse JSON invalide\n";

        return 'unknown';
    }
}


// --------------------------------------------------
// Collecte des informations système
// --------------------------------------------------

try {

    $pdo = connexionDB();

    $cpu = utilisationCPU();
    $mem = lireMemoire();
    $load = sys_getloadavg();

    $uptime = (int)explode(
        ' ',
        file_get_contents('/proc/uptime')
    )[0];


    // ----------------------------------------------
    // Espace disque réel, hors blocs réservés
    // ----------------------------------------------

    $sortie = [];
    $codeRetour = 0;

    exec(
        'LC_ALL=C /usr/bin/df -B1 --output=size,used,avail /',
        $sortie,
        $codeRetour
    );

    if ($codeRetour !== 0 || count($sortie) !== 2) {
        throw new RuntimeException(
            'Impossible de récupérer les informations disque'
        );
    }

    $valeurs = preg_split('/\s+/', trim($sortie[1]));

    if (count($valeurs) !== 3) {
        throw new RuntimeException(
            'Format df inattendu'
        );
    }

    $disqueTotal      = (int)$valeurs[0];
    $disqueUtilise    = (int)$valeurs[1];
    $disqueDisponible = (int)$valeurs[2];


    // ----------------------------------------------
    // Collecte fonctionnelle de Fetchmail
    // Avant ouverture de la transaction MariaDB
    // ----------------------------------------------

    $etatFetchmail = lireEtatFetchmail();


    // ----------------------------------------------
    // Date commune des relevés en UTC
    // ----------------------------------------------

    $date = gmdate('Y-m-d H:i:s');

    $pdo->beginTransaction();


    // ----------------------------------------------
    // Enregistrement des informations système
    // ----------------------------------------------

    $sql = "
        INSERT INTO etat_systeme (
            date_releve,
            uptime_secondes,
            temperature_cpu,
            cpu_utilisation,
            load_1,
            load_5,
            load_15,
            ram_totale,
            ram_disponible,
            swap_total,
            swap_utilise,
            disque_total,
            disque_utilise,
            disque_disponible
        ) VALUES (
            ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
        )
    ";

    $stmt = $pdo->prepare($sql);

    $stmt->execute([
        $date,
        $uptime,
        temperatureCPU(),
        $cpu,
        $load[0],
        $load[1],
        $load[2],
        $mem['MemTotal'],
        $mem['MemAvailable'],
        $mem['SwapTotal'],
        $mem['SwapTotal'] - $mem['SwapFree'],
        $disqueTotal,
        $disqueUtilise,
        $disqueDisponible
    ]);


    // ----------------------------------------------
    // Vérification des services
    // ----------------------------------------------

    $services = [
        'postfix',
        'spamd',
        'spamass-milter',
        'clamav-daemon',
        'clamav-freshclam',
        'clamav-milter',
        'frontmail-fetchmail',
        'frontmail-fetchmail-watchdog.timer',
        'apache2',
        'mariadb'
    ];

    $stmt = $pdo->prepare("
        INSERT INTO etat_services (
            date_releve,
            service,
            etat
        ) VALUES (?, ?, ?)
    ");

    foreach ($services as $service) {

        // Fetchmail dispose d'un diagnostic fonctionnel
        // tenant compte du nombre de comptes actifs.

        if ($service === 'frontmail-fetchmail') {

            $etat = $etatFetchmail;

        } else {

            // Supervision systemd classique.

            $etat = trim((string)shell_exec(
                '/usr/bin/systemctl is-active ' .
                escapeshellarg($service) .
                ' 2>/dev/null'
            ));
        }

        if ($etat === '') {

            $etat = 'unknown';
        }

        $stmt->execute([
            $date,
            $service,
            $etat
        ]);

        echo "$service : $etat\n";
    }


    // ----------------------------------------------
    // Collecte de la file d'attente Postfix
    // ----------------------------------------------

    $sortieQueue = [];
    $codeRetourQueue = 0;

    exec(
        '/usr/sbin/postqueue -j',
        $sortieQueue,
        $codeRetourQueue
    );

    if ($codeRetourQueue !== 0) {
        throw new RuntimeException(
            'Impossible de consulter la file Postfix'
        );
    }

    $queue = [
        'total'    => 0,
        'active'   => 0,
        'deferred' => 0,
        'hold'     => 0,
        'incoming' => 0,
        'taille'   => 0
    ];

    foreach ($sortieQueue as $ligne) {

        if (trim($ligne) === '') {
            continue;
        }

        $message = json_decode(
            $ligne,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $queue['total']++;

        $queue['taille'] +=
            (int)($message['message_size'] ?? 0);

        $nomQueue = $message['queue_name'] ?? '';

        if (in_array(
            $nomQueue,
            ['active', 'deferred', 'hold', 'incoming'],
            true
        )) {
            $queue[$nomQueue]++;
        }
    }


    // ----------------------------------------------
    // Enregistrement de la file d'attente Postfix
    // ----------------------------------------------

    $stmt = $pdo->prepare("
        INSERT INTO file_attente (
            date_releve,
            messages_total,
            messages_actifs,
            messages_differes,
            messages_hold,
            messages_incoming,
            taille_totale
        ) VALUES (?, ?, ?, ?, ?, ?, ?)
    ");

    $stmt->execute([
        $date,
        $queue['total'],
        $queue['active'],
        $queue['deferred'],
        $queue['hold'],
        $queue['incoming'],
        $queue['taille']
    ]);

    echo "\nFile d'attente Postfix : "
        . $queue['total'] . " message(s)\n";


    // ----------------------------------------------
    // Validation de la transaction MariaDB
    // ----------------------------------------------

    $pdo->commit();

    echo "\nCollecte système terminée : $date UTC\n";

} catch (Throwable $e) {

    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }

    fwrite(
        STDERR,
        "ERREUR : " . $e->getMessage() . PHP_EOL
    );

    exit(1);
}
