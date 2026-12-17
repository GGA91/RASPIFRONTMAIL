<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
exigerConnexion();

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/fonctions.php';

$titre = t('tableau_de_bord.titre_page');

try {

    $pdo = connexionDB();

    // Dernier relevé système

    $systeme = $pdo->query("
        SELECT *
        FROM etat_systeme
        ORDER BY id DESC
        LIMIT 1
    ")->fetch();

    // Dernier état de chaque service

    $services = $pdo->query("
        SELECT service, etat, date_releve
        FROM etat_services
        WHERE date_releve = (
            SELECT MAX(date_releve)
            FROM etat_services
        )
        ORDER BY id
    ")->fetchAll();

    // Dernier état de la file Postfix

    $queue = $pdo->query("
        SELECT *
        FROM file_attente
        ORDER BY id DESC
        LIMIT 1
    ")->fetch();

    // Dernier état antivirus

    $antivirus = $pdo->query("
        SELECT *
        FROM etat_antivirus
        ORDER BY id DESC
        LIMIT 1
    ")->fetch();

    // Dernière collecte des journaux SMTP

    $collecte = $pdo->query("
        SELECT *
        FROM collecte_etat
        WHERE fichier = '/var/log/mail.log'
    ")->fetch();

    // Début de journée locale converti en UTC

    $debutJour = new DateTimeImmutable(
        'today',
        fuseauHoraire()
    );

    $debutUTC = $debutJour
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s');

    // Statistiques SMTP du jour

    $stmt = $pdo->prepare("
        SELECT type_evenement, COUNT(*) AS nombre
        FROM evenements_smtp
        WHERE date_evenement >= ?
        GROUP BY type_evenement
    ");

    $stmt->execute([$debutUTC]);

    $smtp = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

    // Statistiques SpamAssassin

    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS analyses,
            COALESCE(SUM(est_spam = 0), 0) AS legitimes,
            COALESCE(SUM(
                est_spam = 1 AND est_test = 0
            ), 0) AS spams,
            COALESCE(SUM(est_test = 1), 0) AS tests,
            COALESCE(SUM(est_test IS NULL), 0) AS inconnus
        FROM evenements_spam
        WHERE date_evenement >= ?
    ");

    $stmt->execute([$debutUTC]);

    $spam = $stmt->fetch();

    // Statistiques antivirus

    $stmt = $pdo->prepare("
        SELECT
            COALESCE(SUM(
                type_evenement = 'message_sain'
            ), 0) AS sains,

            COALESCE(SUM(
                type_evenement = 'message_infecte'
                AND est_test = 0
            ), 0) AS infectes,

            COALESCE(SUM(
                type_evenement = 'message_infecte'
                AND est_test = 1
            ), 0) AS tests

        FROM evenements_virus
        WHERE date_evenement >= ?
    ");

    $stmt->execute([$debutUTC]);

    $virus = $stmt->fetch();

} catch (Throwable $e) {

    error_log($e->getMessage());

    http_response_code(500);

    exit(t('tableau_de_bord.erreur_donnees'));
}

// Libellés des services

$libelles = [
    'postfix'         => 'Postfix',
    'spamd'           => 'SpamAssassin',
    'spamass-milter'  => 'SpamAssassin Milter',
    'clamav-daemon'   => 'ClamAV',
    'clamav-freshclam'=> 'FreshClam',
    'clamav-milter'   => 'ClamAV Milter',
    'frontmail-fetchmail' => t('tableau_de_bord.recupmail'),
    'frontmail-fetchmail-watchdog.timer' => t('tableau_de_bord.watchdog'),
    'apache2'         => 'Apache2',
    'mariadb'         => 'MariaDB'
];

// Calcul des ressources

$ramUtilisee = $systeme
    ? $systeme['ram_totale'] - $systeme['ram_disponible']
    : null;

$ramPct = pourcentage(
    $ramUtilisee,
    $systeme['ram_totale'] ?? null
);

$disquePct = pourcentage(
    $systeme['disque_utilise'] ?? null,
    $systeme['disque_total'] ?? null
);

// Contrôle de fraîcheur des données

$ageSysteme = ageReleve(
    $systeme['date_releve'] ?? null
);

$ageSMTP = ageReleve(
    $collecte['derniere_collecte'] ?? null
);

$ageAntivirus = ageReleve(
    $antivirus['date_releve'] ?? null
);

$ageSignatures = ageReleve(
    $antivirus['derniere_verification'] ?? null
);

$signaturesOK =
    (int)($antivirus['signatures_a_jour'] ?? 0) === 1
    && $ageSignatures !== null
    && $ageSignatures >= 0
    && $ageSignatures <= 7200
    && $ageAntivirus !== null
    && $ageAntivirus >= 0
    && $ageAntivirus <= 180;

require __DIR__ . '/../includes/header.php';

?>

<?php foreach ([
    t('tableau_de_bord.alerte_systeme') => $ageSysteme,
    t('tableau_de_bord.alerte_smtp') => $ageSMTP,
    t('tableau_de_bord.alerte_antivirus') => $ageAntivirus
] as $source => $age): ?>

    <?php if ($age === null || $age < 0 || $age > 180): ?>

        <div class="alerte">
            <?= h($source) ?>
        </div>

    <?php endif; ?>

<?php endforeach; ?>

<div class="information">
    <?= h(t('tableau_de_bord.dernier_releve')) ?>
    <strong>
        <?= h(dateLocale($systeme['date_releve'] ?? null)) ?>
    </strong>
    — <?= h(t('tableau_de_bord.actualisation')) ?>
</div>

<h2><?= h(t('tableau_de_bord.services')) ?></h2>

    <div class="grille">

    <?php foreach ($services as $service): ?>

        <?php
        $ageService = ageReleve($service['date_releve']);

        $frais = $ageService !== null
            && $ageService >= 0
            && $ageService <= 180;

        $etat = $service['etat'];

        $classe = !$frais ? '' : match ($etat) {

            'active' => 'actif',

            'attente_compte_actif',
            'arret_administratif' => '',

            'unknown' => 'inconnu',

            default => 'inactif'
        };

        $libelleEtat = match ($etat) {

            'attente_compte_actif' =>
                t('tableau_de_bord.attente_compte'),

            'arret_administratif' =>
                t('tableau_de_bord.arret_administratif'),

            'degrade' =>
                t('tableau_de_bord.degrade'),

            'unknown' =>
                t('tableau_de_bord.etat_inconnu'),

            'active' => t('tableau_de_bord.etat_actif'),
            'inactive' => t('tableau_de_bord.etat_inactif'),
            'failed' => t('tableau_de_bord.etat_echec'),
            'activating' => t('tableau_de_bord.etat_demarrage'),
            'deactivating' => t('tableau_de_bord.etat_arret'),
            'reloading' => t('tableau_de_bord.etat_rechargement'),
            default => $etat
        };
        ?>

        <div class="carte service">

            <span class="voyant <?= h($classe) ?>"></span>

            <div>
                <strong>
                    <?= h($libelles[$service['service']]
                        ?? $service['service']) ?>
                </strong>

                <div class="detail">
                    <?= $frais
                        ? h($libelleEtat)
                        : h(t('tableau_de_bord.etat_ancien')) ?>
                </div>
            </div>

        </div>

    <?php endforeach; ?>

</div>

<h2><?= h(t('tableau_de_bord.activite')) ?></h2>

<?php

$indicateurs = [
    [t('tableau_de_bord.smtp_connexions'), $smtp['connexion'] ?? 0, ''],
    [t('tableau_de_bord.tls_connexions'), $smtp['connexion_tls'] ?? 0, ''],
    [t('tableau_de_bord.distribution_ok'), $smtp['distribution_ok'] ?? 0, 'vert'],
    [t('tableau_de_bord.distribution_differee'), $smtp['distribution_differee'] ?? 0, 'orange'],
    [t('tableau_de_bord.destinataire_inconnu'), $smtp['destinataire_inconnu'] ?? 0, 'rouge'],
    [t('tableau_de_bord.relais_interdit'), $smtp['relais_interdit'] ?? 0, 'rouge'],
    [t('tableau_de_bord.rejet_milter'), $smtp['rejet_milter'] ?? 0, 'orange'],
    [t('tableau_de_bord.analyses_antispam'), $spam['analyses'], ''],
    [t('tableau_de_bord.spams'), $spam['spams'], 'orange'],
    [t('tableau_de_bord.analyses_non_enrichies'), $spam['inconnus'], 'orange'],
    [t('tableau_de_bord.infections'), $virus['infectes'], 'rouge']
];

?>

<div class="grille">

    <?php foreach ($indicateurs as [$libelle, $valeur, $classe]): ?>

        <div class="carte">
            <div class="libelle"><?= h($libelle) ?></div>

            <div class="valeur <?= h($classe) ?>">
                <?= nombre($valeur) ?>
            </div>
        </div>

    <?php endforeach; ?>

</div>

<h2><?= h(t('tableau_de_bord.queue')) ?></h2>

<div class="grille">

    <?php foreach ([
        t('tableau_de_bord.queue_total') => 'messages_total',
        t('tableau_de_bord.queue_actifs') => 'messages_actifs',
        t('tableau_de_bord.queue_differes') => 'messages_differes',
        t('tableau_de_bord.queue_retenus') => 'messages_hold',
        t('tableau_de_bord.queue_entrants') => 'messages_incoming'
    ] as $libelle => $champ): ?>

        <div class="carte">
            <div class="libelle"><?= h($libelle) ?></div>
            <div class="valeur">
                <?= nombre($queue[$champ] ?? null) ?>
            </div>
        </div>

    <?php endforeach; ?>

</div>

<h2><?= h(t('tableau_de_bord.ressources')) ?></h2>

<div class="grille">

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.cpu')) ?></div>

        <div class="valeur">
            <?= nombre($systeme['cpu_utilisation'] ?? null, 2) ?> %
        </div>

        <div class="barre">
            <div class="barre-remplissage"
                 style="width:<?= (float)($systeme['cpu_utilisation'] ?? 0) ?>%">
            </div>
        </div>
    </div>

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.temperature')) ?></div>

        <div class="valeur">
            <?= nombre($systeme['temperature_cpu'] ?? null, 2) ?> °C
        </div>
    </div>

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.ram')) ?></div>

        <div class="valeur">
            <?= nombre($ramPct, 2) ?> %
        </div>

        <div class="detail">
            <?= tailleOctets($ramUtilisee) ?>
            /
            <?= tailleOctets($systeme['ram_totale'] ?? null) ?>
        </div>

        <div class="barre">
            <div class="barre-remplissage"
                 style="width:<?= (float)$ramPct ?>%">
            </div>
        </div>
    </div>

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.disque')) ?></div>

        <div class="valeur">
            <?= nombre($disquePct, 2) ?> %
        </div>

        <div class="detail">
            <?= h(t('tableau_de_bord.espace_disponible', ['taille' => tailleOctets($systeme['disque_disponible'] ?? null)])) ?>
        </div>

        <div class="barre">
            <div class="barre-remplissage"
                 style="width:<?= (float)$disquePct ?>%">
            </div>
        </div>
    </div>

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.uptime')) ?></div>

        <div class="valeur">
            <?= h(duree($systeme['uptime_secondes'] ?? null)) ?>
        </div>
    </div>

</div>

<h2><?= h(t('tableau_de_bord.antivirus')) ?></h2>

<div class="grille">

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.signatures')) ?></div>

        <div class="valeur">
            <?= nombre($antivirus['nombre_signatures'] ?? null) ?>
        </div>
    </div>

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.etat_signatures')) ?></div>

        <div class="valeur <?= $signaturesOK ? 'vert' : 'orange' ?>">
            <?= h($signaturesOK ? t('tableau_de_bord.signatures_ok') : t('tableau_de_bord.signatures_verifier')) ?>
        </div>

        <div class="detail">
            <?= h(dateLocale(
                $antivirus['derniere_verification'] ?? null
            )) ?>
        </div>
    </div>

    <div class="carte">
        <div class="libelle"><?= h(t('tableau_de_bord.version_clamav')) ?></div>

        <div class="valeur">
            <?= h($antivirus['version_installee'] ?? t('commun.inconnue')) ?>
        </div>

        <div class="detail">
            <?= h(t('tableau_de_bord.version_recommandee')) ?>
            <?= h($antivirus['version_recommandee'] ?? t('commun.inconnue')) ?>
        </div>
    </div>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
