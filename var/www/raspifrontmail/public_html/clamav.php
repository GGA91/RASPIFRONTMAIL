<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';

exigerConnexion();

$titre = t('antivirus.texte_001');
$actualisationAuto = true;

$erreurs = [];
$services = [];
$statistiques = [];
$evenements = [];
$etatAntivirus = null;

$version = null;
$versionRecommandee = null;

// --------------------------------------------------
// Lecture des configurations ClamAV
// --------------------------------------------------

function lireConfigurationClamav(string $fichier): array
{
    $contenu = @file($fichier, FILE_IGNORE_NEW_LINES);

    if ($contenu === false) {
        throw new RuntimeException(
            t('antivirus.texte_003') . basename($fichier)
        );
    }

    $configuration = [];

    foreach ($contenu as $ligne) {

        $ligne = trim($ligne);

        if ($ligne === '' || str_starts_with($ligne, '#')) {
            continue;
        }

        $elements = preg_split('/\s+/', $ligne, 2);

        if (count($elements) === 2) {
            $configuration[$elements[0]] = trim($elements[1]);
        }
    }

    return $configuration;
}

$configClamd = [];
$configMilter = [];
$configFreshclam = [];

try {

    $configClamd = lireConfigurationClamav(
        '/etc/clamav/clamd.conf'
    );

    $configMilter = lireConfigurationClamav(
        '/etc/clamav/clamav-milter.conf'
    );

    $configFreshclam = lireConfigurationClamav(
        '/etc/clamav/freshclam.conf'
    );

} catch (Throwable $e) {

    $erreurs[] = $e->getMessage();
}

// --------------------------------------------------
// Version installee
// --------------------------------------------------

try {

    $sortie = [];
    $codeRetour = 1;

    exec(
        '/usr/bin/timeout 10s /usr/bin/dpkg-query '
        . "-W -f='\${Version}' clamav-daemon 2>&1",
        $sortie,
        $codeRetour
    );

    if (
        $codeRetour === 0
        && preg_match(
            '/^(\d+\.\d+\.\d+)/',
            implode("\n", $sortie),
            $m
        )
    ) {
        $version = $m[1];
    }

} catch (Throwable $e) {

    error_log($e->getMessage());
}

// --------------------------------------------------
// Lecture des donnees MariaDB
// --------------------------------------------------

try {

    $pdo = connexionDB();

    // Dernier etat des services antivirus

    $stmt = $pdo->query("
        SELECT service, etat, date_releve
        FROM etat_services
        WHERE service IN (
            'clamav-daemon',
            'clamav-freshclam',
            'clamav-milter'
        )
        ORDER BY date_releve DESC, id DESC
    ");

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $service) {

        $nom = $service['service'];

        if (!isset($services[$nom])) {
            $services[$nom] = $service;
        }
    }

    // Debut et fin de la journee locale en UTC

    $debutJour = new DateTimeImmutable(
        'today',
        fuseauHoraire()
    );

    $debutUTC = $debutJour
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s');

    $finUTC = $debutJour
        ->modify('+1 day')
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s');

    // Statistiques antivirus du jour

    $stmt = $pdo->prepare("
        SELECT

            COALESCE(SUM(
                source = 'clamav-milter'
                AND type_evenement IN (
                    'message_sain',
                    'message_infecte'
                )
            ), 0) AS messages_analyses,

            COALESCE(SUM(
                source = 'clamav-milter'
                AND type_evenement = 'message_sain'
            ), 0) AS messages_sains,

            COALESCE(SUM(
                source = 'clamav-milter'
                AND type_evenement = 'message_infecte'
                AND est_test = 0
            ), 0) AS messages_infectes,

            COALESCE(SUM(
                source = 'clamav-milter'
                AND type_evenement = 'message_infecte'
                AND est_test = 1
            ), 0) AS messages_tests,

            COALESCE(SUM(
                source = 'clamav-milter'
                AND type_evenement = 'message_infecte'
                AND est_test IS NULL
            ), 0) AS infections_inconnues,

            COALESCE(SUM(
                source = 'clamav-daemon'
                AND type_evenement = 'detection_moteur'
            ), 0) AS detections_moteur,

            COALESCE(SUM(
                type_evenement = 'erreur'
            ), 0) AS erreurs,

            COALESCE(SUM(
                type_evenement = 'warning'
            ), 0) AS avertissements,

            COALESCE(SUM(
                type_evenement = 'rechargement_signatures'
            ), 0) AS rechargements

        FROM evenements_virus

        WHERE date_evenement >= ?
          AND date_evenement < ?
    ");

    $stmt->execute([$debutUTC, $finUTC]);

    $statistiques = $stmt->fetch(PDO::FETCH_ASSOC);

    // Dernier avertissement concernant la version

    $avertissementVersion = $pdo->query("
        SELECT message_log
        FROM evenements_virus
        WHERE source = 'clamav-freshclam'
          AND type_evenement = 'version_obsolete'
          AND message_log LIKE '%Recommended version:%'
        ORDER BY date_evenement DESC, id DESC
        LIMIT 1
    ")->fetchColumn();

    if (
        $avertissementVersion
        && preg_match(
            '/Recommended version:\s*([\d.]+)/',
            $avertissementVersion,
            $m
        )
    ) {
        $versionRecommandee = $m[1];
    }

    // Cinquante derniers evenements significatifs
    // Les avertissements de version repetitifs
    // sont presentes separement.

    $evenements = $pdo->query("
        SELECT
            id,
            date_evenement,
            source,
            type_evenement,
            nom_virus,
            est_test,
            expediteur,
            destinataire,
            message_log
        FROM evenements_virus
        WHERE type_evenement <> 'version_obsolete'
        ORDER BY date_evenement DESC, id DESC
        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log($e->getMessage());

    $erreurs[] = t('antivirus.texte_004');
}

// --------------------------------------------------
// Dernier releve antivirus
// --------------------------------------------------

try {

    if (isset($pdo)) {

        $etatAntivirus = $pdo->query("
            SELECT *
            FROM etat_antivirus
            ORDER BY id DESC
            LIMIT 1
        ")->fetch(PDO::FETCH_ASSOC) ?: null;
    }

} catch (Throwable $e) {

    error_log($e->getMessage());
}

// --------------------------------------------------
// Etat des services
// --------------------------------------------------

function etatServiceAntivirus(
    array $services,
    string $nom
): array {

    $service = $services[$nom] ?? null;

    if ($service === null) {
        return [t('antivirus.texte_005'), 'orange'];
    }

    $age = ageReleve($service['date_releve']);

    if (
        $age === null
        || $age < 0
        || $age > 180
    ) {
        return [t('antivirus.texte_006'), 'orange'];
    }

    return $service['etat'] === 'active'
        ? [t('antivirus.texte_007'), 'vert']
        : [t('antivirus.texte_008'), 'rouge'];
}

// --------------------------------------------------
// Affichage des valeurs de configuration
// --------------------------------------------------

function valeurAntivirus(
    array $configuration,
    string $cle
): string {

    return $configuration[$cle] ?? t('antivirus.texte_009');
}

function tailleAntivirus(
    array $configuration,
    string $cle
): string {

    $valeur = $configuration[$cle] ?? null;

    if ($valeur === null) {
        return t('antivirus.texte_009');
    }

    if (preg_match('/^(\d+)M$/i', $valeur, $m)) {
        return nombre((int)$m[1]) . t('antivirus.texte_010');
    }

    if (ctype_digit($valeur)) {
        return tailleOctets((int)$valeur);
    }

    return $valeur;
}

function optionAntivirus(
    array $configuration,
    string $cle
): string {

    if (!isset($configuration[$cle])) {
        return t('antivirus.texte_009');
    }

    $valeur = strtolower($configuration[$cle]);

    if (in_array($valeur, ['yes', 'true', '1'], true)) {
        return t('antivirus.texte_011');
    }

    if (in_array($valeur, ['no', 'false', '0'], true)) {
        return t('antivirus.texte_012');
    }

    return t('antivirus.texte_013');
}

// --------------------------------------------------
// Classification des evenements
// --------------------------------------------------

function classificationAntivirus(array $evenement): array
{
    $type = $evenement['type_evenement'];

    if (
        $evenement['est_test'] !== null
        && (int)$evenement['est_test'] === 1
    ) {

        return match ($type) {
            'message_infecte' =>
                [t('antivirus.texte_014'), 'orange'],

            'detection_moteur' =>
                [t('antivirus.texte_015'), 'orange'],

            default => [t('antivirus.texte_016'), 'orange']
        };
    }

    return match ($type) {

        'message_sain' =>
            [t('antivirus.texte_017'), 'vert'],

        'message_infecte' =>
            [
                $evenement['est_test'] === null
                    ? t('antivirus.texte_018')
                    : t('antivirus.texte_019'),
                'rouge'
            ],

        'detection_moteur' =>
            [t('antivirus.texte_020'), 'rouge'],

        'demarrage' =>
            [t('antivirus.texte_021'), ''],

        'rechargement_signatures' =>
            [t('antivirus.texte_022'), 'vert'],

        'erreur' =>
            [t('antivirus.texte_023'), 'rouge'],

        'warning' =>
            [t('antivirus.texte_024'), 'orange'],

        default =>
            [$type, '']
    };
}

// --------------------------------------------------
// Fraicheur des donnees antivirus
// --------------------------------------------------

$ageAntivirus = null;
$ageSignatures = null;

$collecteAntivirusOK = false;

$etatSignatures = t('antivirus.texte_005');
$classeSignatures = 'orange';

if ($etatAntivirus !== null) {

    $ageAntivirus = ageReleve(
        $etatAntivirus['date_releve']
    );

    $collecteAntivirusOK =
        $ageAntivirus !== null
        && $ageAntivirus >= 0
        && $ageAntivirus <= 180;

    if ($etatAntivirus['derniere_verification'] !== null) {

        $ageSignatures = ageReleve(
            $etatAntivirus['derniere_verification']
        );
    }

    if (!$collecteAntivirusOK) {

        $etatSignatures = t('antivirus.texte_025');

    } elseif (
        $etatAntivirus['signatures_a_jour'] === null
    ) {

        $etatSignatures = t('antivirus.texte_005');

    } elseif (
        (int)$etatAntivirus['signatures_a_jour'] === 0
    ) {

        $etatSignatures = t('antivirus.texte_026');
        $classeSignatures = 'rouge';

    } elseif (
        $ageSignatures === null
        || $ageSignatures < 0
        || $ageSignatures > 7200
    ) {

        $etatSignatures = t('antivirus.texte_027');

    } else {

        $etatSignatures = t('antivirus.texte_028');
        $classeSignatures = 'vert';
    }
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('antivirus.texte_144')) ?></h2>

<?php foreach ($erreurs as $erreur): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endforeach; ?>

<div class="grille">

    <?php foreach ([
        'clamav-daemon' => t('antivirus.texte_029'),
        'clamav-freshclam' => 'FreshClam',
        'clamav-milter' => 'ClamAV Milter'
    ] as $service => $libelle): ?>

        <?php

        [$etat, $classe] = etatServiceAntivirus(
            $services,
            $service
        );

        ?>

        <div class="carte">

            <div class="libelle">
                <?= h($libelle) ?>
            </div>

            <div class="valeur <?= h($classe) ?>">
                <?= h($etat) ?>
            </div>

            <?php if (isset($services[$service])): ?>

                <div class="detail">
                    <?= h(dateLocale(
                        $services[$service]['date_releve']
                    )) ?>
                </div>

            <?php endif; ?>

        </div>

    <?php endforeach; ?>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antivirus.texte_145')) ?>
        </div>

        <div class="valeur">
            <?= h($version === null ? t('antivirus.texte_002') : $version) ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antivirus.texte_146')) ?>
        </div>

        <div class="valeur <?= 
            $versionRecommandee !== null
            && $version !== null
            && version_compare(
                $version,
                $versionRecommandee,
                '<'
            )
                ? 'orange'
                : '' ?>">

            <?= h($versionRecommandee ?? '—') ?>

        </div>

    </div>

</div>

<?php if (
    $versionRecommandee !== null
    && $version !== null
    && version_compare($version, $versionRecommandee, '<')
): ?>

    <div class="information">

        <?= h(t('antivirus.texte_147')) ?>

    </div>

<?php endif; ?>

<h2><?= h(t('antivirus.texte_148')) ?></h2>

<div class="grille grille-antispam">

    <?php

        $indicateurs = [

            [t('antivirus.texte_030'),
                'messages_analyses', ''],

            [t('antivirus.texte_031'),
                'messages_sains', 'vert'],

            [t('antivirus.texte_032'),
                'messages_infectes', 'rouge'],

            [t('antivirus.texte_033'),
                'messages_tests', 'orange'],

            [t('antivirus.texte_034'),
                'infections_inconnues', 'orange'],

            [t('antivirus.texte_035'),
                'detections_moteur', ''],

            [t('antivirus.texte_036'),
                'erreurs', 'rouge'],

            [t('antivirus.texte_037'),
                'avertissements', 'orange']
        ];
    ?>

    <?php foreach (
        $indicateurs as [$libelle, $champ, $classe]
    ): ?>

        <div class="carte">

            <div class="libelle">
                <?= h($libelle) ?>
            </div>

            <?php

            $classeAffichage = $classe;

            if (!isset($statistiques[$champ])) {

                $classeAffichage = 'orange';

            } elseif (
                in_array($classe, ['rouge', 'orange'], true)
                && (int)$statistiques[$champ] === 0
            ) {

                $classeAffichage = 'vert';
            }

            ?>

            <div class="valeur <?= h($classeAffichage) ?>">

                <?= isset($statistiques[$champ])
                    ? nombre((int)$statistiques[$champ])
                    : '—' ?>

            </div>

        </div>

    <?php endforeach; ?>

</div>

<div class="information">

    <?= h(t('antivirus.texte_149')) ?>

</div>

<h2><?= h(t('antivirus.texte_150')) ?></h2>

<?php if ($etatAntivirus !== null): ?>

    <div class="grille grille-antispam">

        <div class="carte">

            <div class="libelle">
                <?= h(t('antivirus.texte_151')) ?>
            </div>

            <div class="valeur <?= h($classeSignatures) ?>">

                <?= h($etatSignatures) ?>

            </div>

        </div>

        <div class="carte">

            <div class="libelle">
                <?= h(t('antivirus.texte_152')) ?>
            </div>

            <div class="valeur">

                <?= $etatAntivirus['nombre_signatures'] !== null
                    ? nombre(
                        (int)$etatAntivirus['nombre_signatures']
                    )
                    : '—' ?>

            </div>

        </div>

        <?php

        $bases = [
            t('antivirus.texte_038') => 'version_daily',
            t('antivirus.texte_039') => 'version_main',
            t('antivirus.texte_040') => 'version_bytecode'
        ];

        ?>

        <?php foreach ($bases as $libelle => $champ): ?>

            <div class="carte">

                <div class="libelle">
                    <?= h($libelle) ?>
                </div>

                <div class="valeur">

                    <?= $etatAntivirus[$champ] !== null
                        ? h((string)$etatAntivirus[$champ])
                        : '—' ?>

                </div>

            </div>

        <?php endforeach; ?>

        <?php

        $datesSignatures = [

            t('antivirus.texte_041') =>
                'derniere_verification',

            t('antivirus.texte_042') =>
                'dernier_rechargement',

            t('antivirus.texte_043') =>
                'dernier_autocontrole'
        ];

        ?>

        <?php foreach (
            $datesSignatures as $libelle => $champ
        ): ?>

            <div class="carte">

                <div class="libelle">
                    <?= h($libelle) ?>
                </div>

                <div class="valeur"
                     style="font-size:1.15rem">

                    <?= $etatAntivirus[$champ] !== null
                        ? h(dateLocale(
                            $etatAntivirus[$champ]
                        ))
                        : '—' ?>

                </div>

            </div>

        <?php endforeach; ?>

    </div>

    <div class="carte">

        <div class="detail">

            <?= h(t('antivirus.texte_153')) ?>

            <strong class="<?= $collecteAntivirusOK
                ? 'vert'
                : 'orange' ?>">

                <?= $collecteAntivirusOK
                    ? 'OK'
                    : t('antivirus.texte_027') ?>

            </strong>

            <?= h(t('antivirus.texte_154')) ?>

            <?= h(dateLocale(
                $etatAntivirus['date_releve']
            )) ?>

            <?= h(t('antivirus.texte_155')) ?>

            <strong>

                <?= isset($statistiques['rechargements'])
                    ? nombre(
                        (int)$statistiques['rechargements']
                    )
                    : '—' ?>

            </strong>

        </div>

    </div>

    <?php if (!$collecteAntivirusOK): ?>

        <div class="alerte">

            <?= h(t('antivirus.texte_156')) ?>

        </div>

    <?php endif; ?>

<?php else: ?>

    <div class="alerte">
        <?= h(t('antivirus.texte_157')) ?>
    </div>

<?php endif; ?>

<h2><?= h(t('antivirus.texte_158')) ?></h2>

<div class="grille">

    <?php

    $parametres = [

        [
            t('antivirus.texte_044'),
            tailleAntivirus($configClamd, 'MaxFileSize')
        ],

        [
            t('antivirus.texte_045'),
            tailleAntivirus($configClamd, 'MaxScanSize')
        ],

        [
            t('antivirus.texte_046'),
            tailleAntivirus($configClamd, 'StreamMaxLength')
        ],

        [
            t('antivirus.texte_047'),
            tailleAntivirus($configMilter, 'MaxFileSize')
        ],

        [
            t('antivirus.texte_048'),
            valeurAntivirus($configClamd, 'MaxThreads')
        ],

        [
            t('antivirus.texte_049'),
            valeurAntivirus($configClamd, 'MaxRecursion')
        ],

        [
            t('antivirus.texte_050'),
            valeurAntivirus($configClamd, 'MaxFiles')
        ],

        [
            t('antivirus.texte_051'),
            isset($configClamd['MaxScanTime'])
                && ctype_digit($configClamd['MaxScanTime'])
                ? nombre(
                    (int)$configClamd['MaxScanTime'] / 1000
                ) . ' s'
                : t('antivirus.texte_009')
        ],

        [
            t('antivirus.texte_052'),
            optionAntivirus($configClamd, 'ScanMail')
        ],

        [
            t('antivirus.texte_053'),
            optionAntivirus($configClamd, 'ScanArchive')
        ],

        [
            t('antivirus.texte_054'),
            optionAntivirus($configClamd, 'AlertExceedsMax')
        ],

        [
            t('antivirus.texte_055'),
            valeurAntivirus($configClamd, 'LocalSocketMode')
        ],

        [
            t('antivirus.texte_056'),
            valeurAntivirus($configMilter, 'OnInfected')
        ],

        [
            t('antivirus.texte_057'),
            $configMilter['OnFail']
                ?? t('antivirus.texte_058')
        ],

        [
            t('antivirus.texte_059'),
            valeurAntivirus($configFreshclam, 'Checks')
        ]
    ];

    ?>

    <?php foreach ($parametres as [$libelle, $valeur]): ?>

        <div class="carte">

            <div class="libelle">
                <?= h($libelle) ?>
            </div>

            <div class="valeur">
                <?= h($valeur) ?>
            </div>

        </div>

    <?php endforeach; ?>

</div>

<h2><?= h(t('antivirus.texte_159')) ?></h2>

<div class="carte">

    <div class="actions-postfix">

        <a href="/clamav.php"
           class="bouton-domaine">

            <?= h(t('antivirus.texte_160')) ?>

        </a>

    </div>

    <div style="overflow-x:auto">

        <table class="table-antispam">

            <thead>

                <tr>
                    <th><?= h(t('antivirus.texte_161')) ?></th>
                    <th><?= h(t('antivirus.texte_162')) ?></th>
                    <th><?= h(t('antivirus.texte_163')) ?></th>
                    <th><?= h(t('antivirus.texte_164')) ?></th>
                    <th><?= h(t('antivirus.texte_165')) ?></th>
                    <th><?= h(t('antivirus.texte_166')) ?></th>
                    <th><?= h(t('antivirus.texte_167')) ?></th>
                </tr>

            </thead>

            <tbody>

                <?php foreach ($evenements as $evenement): ?>

                    <?php

                    [$classification, $classe] =
                        classificationAntivirus($evenement);

                    ?>

                    <tr>

                        <td>
                            <?= h(dateLocale(
                                $evenement['date_evenement']
                            )) ?>
                        </td>

                        <td>
                            <?= h($evenement['source']) ?>
                        </td>

                        <td>

                            <strong class="<?= h($classe) ?>">

                                <?= h($classification) ?>

                            </strong>

                        </td>

                        <td>
                            <?= h(
                                $evenement['nom_virus'] ?? '—'
                            ) ?>
                        </td>

                        <td>
                            <?= h(
                                $evenement['expediteur'] ?? '—'
                            ) ?>
                        </td>

                        <td>
                            <?= h(
                                $evenement['destinataire'] ?? '—'
                            ) ?>
                        </td>

                        <td>

                            <details class="details-antispam">

                                <summary>
                                    <?= h(t('antivirus.texte_168')) ?>
                                </summary>

                                <pre class="entetes-postfix"><?=
                                    h($evenement['message_log'] ?? '')
                                ?></pre>

                            </details>

                        </td>

                    </tr>

                <?php endforeach; ?>

                <?php if (empty($evenements)): ?>

                    <tr>
                        <td colspan="7">
                            <?= h(t('antivirus.texte_169')) ?>
                        </td>
                    </tr>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>

<div class="information">

    <?= h(t('antivirus.texte_170')) ?>

</div>

<?php if (
    ($_SESSION['role'] ?? '') === 'administrateur'
): ?>

    <h2><?= h(t('antivirus.texte_171')) ?></h2>

    <div class="carte">

        <div class="actions-antispam">

            <?php if (is_file(
                __DIR__ . '/antivirus_parametres.php'
            )): ?>

                <a href="/antivirus_parametres.php"
                   class="bouton-domaine">

                    <?= h(t('antivirus.texte_172')) ?>

                </a>

            <?php endif; ?>

            <?php if (is_file(
                __DIR__ . '/antivirus_maintenance.php'
            )): ?>

                <a href="/antivirus_maintenance.php"
                   class="bouton-domaine">

                    <?= h(t('antivirus.texte_173')) ?>

                </a>

            <?php endif; ?>

            <?php if (is_file(
                __DIR__ . '/antivirus_sauvegardes.php'
            )): ?>

                <a href="/antivirus_sauvegardes.php"
                   class="bouton-domaine">

                    <?= h(t('antivirus.texte_174')) ?>

                </a>

            <?php endif; ?>

        </div>

        <?php if (
            !is_file(__DIR__ . '/antivirus_parametres.php')
            && !is_file(__DIR__ . '/antivirus_maintenance.php')
            && !is_file(__DIR__ . '/antivirus_sauvegardes.php')
        ): ?>

            <div class="detail">

                <?= h(t('antivirus.texte_175')) ?>

            </div>

        <?php endif; ?>

    </div>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
