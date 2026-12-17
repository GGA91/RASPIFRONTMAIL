<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

exigerConnexion();

$titre = 'RASPIFRONTMAIL - ' . t('antispam.titre_supervision');
$actualisationAuto = true;

$erreurs = [];
$analyses = [];
$statistiques = [];
$services = [];

$version = t('antispam.indisponible');
$seuilSpam = null;
$seuilRejet = null;
$bayes = null;
$autoLearn = null;

$etatBayes = null;
$bayesDisponible = false;
$progressionSpam = 0;
$progressionHam = 0;

// Lecture de la configuration SpamAssassin

$config = @file_get_contents(
    '/etc/spamassassin/local.cf'
);

if ($config !== false) {

    if (preg_match(
        '/^\s*required_score\s+(-?\d+(?:\.\d+)?)/m',
        $config,
        $m
    )) {
        $seuilSpam = (float) $m[1];
    }

    if (preg_match(
        '/^\s*use_bayes\s+([01])\b/m',
        $config,
        $m
    )) {
        $bayes = (int) $m[1] === 1;
    }

    if (preg_match(
        '/^\s*bayes_auto_learn\s+([01])\b/m',
        $config,
        $m
    )) {
        $autoLearn = (int) $m[1] === 1;
    }

} else {

    $erreurs[] = t('antispam.config_inaccessible');
}

// Lecture de la configuration du milter

$configMilter = @file_get_contents(
    '/etc/default/spamass-milter'
);

if ($configMilter !== false) {

    if (preg_match(
        '/^\s*OPTIONS\s*=\s*"([^"]*)"/m',
        $configMilter,
        $m
    )) {

        if (preg_match(
            '/(?:^|\s)-r\s+(-?\d+(?:\.\d+)?)/',
            $m[1],
            $scoreMilter
        )) {
            $seuilRejet = (float) $scoreMilter[1];
        }
    }

} else {

    $erreurs[] = t('antispam.milter_inaccessible');
}

// Version installee

try {

    $sortie = [];
    $codeRetour = 1;

    exec(
        '/usr/bin/timeout 10s /usr/bin/spamassassin --version 2>&1',
        $sortie,
        $codeRetour
    );

    if (
        $codeRetour === 0
        && preg_match(
            '/SpamAssassin version\s+([\d.]+)/',
            implode("\n", $sortie),
            $m
        )
    ) {
        $version = $m[1];
    }

} catch (Throwable $e) {

    error_log($e->getMessage());
}

// Lecture des donnees MariaDB

try {

    $pdo = connexionDB();
    // Dernier releve de la base Bayes

    $etatBayes = $pdo->query("
        SELECT *
        FROM etat_bayes
        ORDER BY date_releve DESC, id DESC
        LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC) ?: null;

    if ($etatBayes !== null) {

        $ageBayes = ageReleve(
            $etatBayes['date_releve']
        );

        $bayesDisponible =
            (int) $etatBayes['collecte_ok'] === 1
            && $ageBayes !== null
            && $ageBayes >= 0
            && $ageBayes <= 600
            && (int) $etatBayes['minimum_spams'] > 0
            && (int) $etatBayes['minimum_hams'] > 0;

        if ($bayesDisponible) {

            $progressionSpam = min(
                100,
                100 * (int) $etatBayes['nb_spams']
                / (int) $etatBayes['minimum_spams']
            );

            $progressionHam = min(
                100,
                100 * (int) $etatBayes['nb_hams']
                / (int) $etatBayes['minimum_hams']
            );
        }
    }
    // Dernier etat des services antispam

    $stmt = $pdo->query("
        SELECT service, etat, date_releve
        FROM etat_services
        WHERE service IN ('spamd', 'spamass-milter')
        ORDER BY date_releve DESC, id DESC
    ");

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $service) {

        $nom = $service['service'];

        if (!isset($services[$nom])) {
            $services[$nom] = $service;
        }
    }

    // Debut de journee locale converti en UTC

    $debutJour = new DateTimeImmutable(
        'today',
        fuseauHoraire()
    );

    $debutUTC = $debutJour
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s');

    // Statistiques du jour

    $stmt = $pdo->prepare("
        SELECT
            COUNT(*) AS total,

            COALESCE(SUM(
                est_spam = 0 AND est_test = 0
            ), 0) AS legitimes,

            COALESCE(SUM(
                est_spam = 1 AND est_test = 0
            ), 0) AS spams,

            COALESCE(SUM(
                est_test = 1
            ), 0) AS tests,

            COALESCE(SUM(
                est_test IS NULL
            ), 0) AS inconnus,

            AVG(
                CASE WHEN est_test = 0
                THEN score END
            ) AS score_moyen,

            MAX(
                CASE WHEN est_test = 0
                THEN score END
            ) AS score_maximal,

            AVG(temps_analyse) AS temps_moyen

        FROM evenements_spam

        WHERE date_evenement >= ?
    ");

    $stmt->execute([$debutUTC]);

    $statistiques = $stmt->fetch(PDO::FETCH_ASSOC);

    // Cinquante dernieres analyses

    $analyses = $pdo->query("
        SELECT
            id,
            date_evenement,
            est_spam,
            est_test,
            score,
            seuil,
            temps_analyse,
            taille_message,
            utilisateur,
            message_id,
            regles,
            message_log

        FROM evenements_spam

        ORDER BY date_evenement DESC, id DESC

        LIMIT 50
    ")->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log($e->getMessage());

    $erreurs[] = t('antispam.supervision_indisponible');
}

// Etat des services

function etatServiceAntispam(
    array $services,
    string $nom
): array {

    $service = $services[$nom] ?? null;

    if ($service === null) {
        return [t('antispam.inconnu'), 'orange'];
    }

    $age = ageReleve($service['date_releve']);

    if ($age === null || $age < 0 || $age > 180) {
        return [t('antispam.etat_ancien'), 'orange'];
    }

    return $service['etat'] === 'active'
        ? [t('antispam.actif'), 'vert']
        : [t('antispam.inactif'), 'rouge'];
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('antispam.supervision')) ?></h2>

<?php foreach ($erreurs as $erreur): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endforeach; ?>

<div class="grille">

    <?php foreach ([
        'spamd' => 'SpamAssassin',
        'spamass-milter' => 'SpamAssassin Milter'
    ] as $service => $libelle): ?>

        <?php

        [$etat, $classe] = etatServiceAntispam(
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

        </div>

    <?php endforeach; ?>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.version')) ?>
        </div>

        <div class="valeur">
            <?= h($version) ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.seuil_classification')) ?>
        </div>

        <div class="valeur orange">
            <?= $seuilSpam !== null
                ? nombre($seuilSpam, 1)
                : '—' ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.seuil_rejet_configure')) ?>
        </div>

        <div class="valeur rouge">
            <?= $seuilRejet !== null
                ? nombre($seuilRejet, 1)
                : '—' ?>
        </div>

    </div>

</div>

<h2><?= h(t('antispam.activite')) ?></h2>

<div class="grille grille-antispam">

    <?php

    $indicateurs = [
        [t('antispam.analyses'), 'total', '', 0],
        [t('antispam.non_spam'), 'legitimes', 'vert', 0],
        [t('antispam.spams'), 'spams', 'orange', 0],
        [t('antispam.tests'), 'tests', '', 0],
        [t('antispam.non_enrichies'), 'inconnus', 'orange', 0],
        [t('antispam.score_moyen'), 'score_moyen', '', 2],
        [t('antispam.score_max'), 'score_maximal', 'orange', 2],
        [t('antispam.temps_moyen'), 'temps_moyen', '', 2]
    ];

    ?>

    <?php foreach (
        $indicateurs as [$libelle, $champ, $classe, $decimales]
    ): ?>

        <div class="carte">

            <div class="libelle">
                <?= h($libelle) ?>
            </div>

            <div class="valeur <?= h($classe) ?>">

                <?= isset($statistiques[$champ])
                    ? nombre(
                        $statistiques[$champ],
                        $decimales
                    )
                    : '—' ?>

            </div>

        </div>

    <?php endforeach; ?>

</div>

<h2><?= h(t('antispam.bayes_titre')) ?></h2>

<div class="grille grille-bayes">

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.analyse_bayes')) ?>
        </div>

        <div class="valeur <?= $bayes === true
            ? 'vert'
            : 'orange' ?>">

            <?= $bayes === null
                ? t('antispam.inconnu')
                : ($bayes ? t('antispam.active_f') : t('antispam.desactive_f')) ?>

        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.auto_learn')) ?>
        </div>

        <div class="valeur">

            <?= $autoLearn === null
                ? t('antispam.inconnu')
                : ($autoLearn ? t('antispam.active') : t('antispam.desactive')) ?>

        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.collecte_etat')) ?>
        </div>

        <div class="valeur <?= $bayesDisponible
            ? 'vert'
            : 'orange' ?>">

            <?= $bayesDisponible
                ? 'OK'
                : t('antispam.verifier') ?>

        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.spams_appris')) ?>
        </div>

        <div class="valeur orange">

            <?= $bayesDisponible
                ? nombre($etatBayes['nb_spams'])
                : '—' ?>

        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.hams_appris')) ?>
        </div>

        <div class="valeur vert">

            <?= $bayesDisponible
                ? nombre($etatBayes['nb_hams'])
                : '—' ?>

        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.tokens')) ?>
        </div>

        <div class="valeur">

            <?= $bayesDisponible
                ? nombre($etatBayes['nb_tokens'])
                : '—' ?>

        </div>

    </div>

</div>

<?php if ($bayesDisponible): ?>

    <div class="carte progression-bayes">

        <h3><?= h(t('antispam.progression')) ?></h3>

        <div class="bayes-ligne">

            <strong><?= h(t('antispam.progression_spam')) ?></strong>

            <span>
                <?= nombre($etatBayes['nb_spams']) ?>
                /
                <?= nombre($etatBayes['minimum_spams']) ?>
                —
                <?= nombre($progressionSpam, 1) ?> %
            </span>

        </div>

        <div class="bayes-barre"
             role="progressbar"
             aria-label="<?= h(t('antispam.progression_spam')) ?>"
             aria-valuemin="0"
             aria-valuemax="100"
             aria-valuenow="<?= h((string)$progressionSpam) ?>">

            <div class="bayes-remplissage bayes-spam"
                 style="width: <?= h((string)$progressionSpam) ?>%">
            </div>

        </div>

        <div class="bayes-ligne">

            <strong><?= h(t('antispam.progression_ham')) ?></strong>

            <span>
                <?= nombre($etatBayes['nb_hams']) ?>
                /
                <?= nombre($etatBayes['minimum_hams']) ?>
                —
                <?= nombre($progressionHam, 1) ?> %
            </span>

        </div>

        <div class="bayes-barre"
             role="progressbar"
             aria-label="<?= h(t('antispam.progression_ham')) ?>"
             aria-valuemin="0"
             aria-valuemax="100"
             aria-valuenow="<?= h((string)$progressionHam) ?>">

            <div class="bayes-remplissage bayes-ham"
                 style="width: <?= h((string)$progressionHam) ?>%">
            </div>

        </div>

        <?php if (
            $progressionSpam >= 100
            && $progressionHam >= 100
        ): ?>

            <div class="bayes-etat vert">
                <?= h(t('antispam.seuils_atteints')) ?>
            </div>

        <?php else: ?>

            <div class="bayes-etat orange">
                <?= h(t('antispam.base_apprentissage')) ?>
            </div>

        <?php endif; ?>

        <div class="detail">

            <?= h(t('antispam.version_base')) ?>
            <?= h((string)$etatBayes['version_bayes']) ?>

            <?= h(t('antispam.derniere_collecte')) ?>
            <?= h(dateLocale($etatBayes['date_releve'])) ?>

            <?= h(t('antispam.frequence')) ?>

        </div>

    </div>

<?php else: ?>

    <div class="alerte">

        <?= h(t('antispam.bayes_indisponible')) ?>

    </div>

<?php endif; ?>

<h2><?= h(t('antispam.dernieres_analyses')) ?></h2>

<div class="carte">

    <div class="actions-postfix">

        <a href="/spamassassin.php"
           class="bouton-domaine">
            <?= h(t('antispam.actualiser')) ?>
        </a>

    </div>

    <div style="overflow-x:auto">

        <table class="table-antispam">

            <thead>

                <tr>
                    <th><?= h(t('antispam.date_heure')) ?></th>
                    <th>Message-ID</th>
                    <th>Score</th>
                    <th><?= h(t('antispam.seuil')) ?></th>
                    <th><?= h(t('antispam.classification')) ?></th>
                    <th><?= h(t('antispam.taille')) ?></th>
                    <th><?= h(t('antispam.duree')) ?></th>
                    <th><?= h(t('antispam.details')) ?></th>
                </tr>

            </thead>

            <tbody>

                <?php foreach ($analyses as $analyse): ?>

                    <?php

                    $estSpam =
                        (int) $analyse['est_spam'] === 1;

                    $score = $analyse['score'] !== null
                        ? (float) $analyse['score']
                        : null;

                    $estTest =
                        (int) $analyse['est_test'] === 1;

                    if ($estTest) {

                        $classification = t('antispam.classification_test');
                        $classe = '';

                    } elseif ($estSpam) {

                        $classification = t('antispam.classification_spam');
                        $classe = 'orange';

                    } else {

                        $classification = t('antispam.classification_non_spam');
                        $classe = 'vert';
                    }

                    $classeScore = $classe;

                    if (
                        !$estTest
                        && $score !== null
                        && $seuilRejet !== null
                        && $score >= $seuilRejet
                    ) {
                        $classeScore = 'rouge';
                    }

                    ?>

                    <tr>

                        <td>

                            <?= h(dateLocale(
                                $analyse['date_evenement']
                            )) ?>

                        </td>

                        <td class="message-id-antispam">

                            <?= h(
                                $analyse['message_id']
                                ?? t('antispam.non_disponible')
                            ) ?>

                        </td>

                        <td>

                            <strong class="<?= h($classeScore) ?>">

                                <?= $score !== null
                                    ? nombre($score, 1)
                                    : '—' ?>

                            </strong>

                        </td>

                        <td>

                            <?= $analyse['seuil'] !== null
                                ? nombre($analyse['seuil'], 1)
                                : '—' ?>

                        </td>

                        <td>

                            <strong class="<?= h($classe) ?>">

                                <?= h($classification) ?>

                            </strong>

                            <?php if (
                                $analyse['est_test'] === null
                            ): ?>

                                <div class="detail">
                                    <?= h(t('antispam.non_enrichi')) ?>
                                </div>

                            <?php endif; ?>

                        </td>

                        <td>

                            <?= $analyse['taille_message'] !== null
                                ? h(tailleOctets(
                                    (int) $analyse['taille_message']
                                ))
                                : '—' ?>

                        </td>

                        <td>

                            <?= $analyse['temps_analyse'] !== null
                                ? nombre(
                                    $analyse['temps_analyse'],
                                    1
                                ) . ' s'
                                : '—' ?>

                        </td>

                        <td>

                            <details class="details-antispam">

                                <summary>
                                    <?= h(t('antispam.consulter')) ?>
                                </summary>

                                <h4><?= h(t('antispam.regles')) ?></h4>

                                <div class="regles-antispam">

                                    <?php

                                    $regles = array_filter(
                                        array_map(
                                            'trim',
                                            explode(
                                                ',',
                                                $analyse['regles'] ?? ''
                                            )
                                        )
                                    );

                                    ?>

                                    <?php foreach ($regles as $regle): ?>

                                        <span class="regle-antispam">
                                            <?= h($regle) ?>
                                        </span>

                                    <?php endforeach; ?>

                                    <?php if (empty($regles)): ?>

                                        <?= h(t('antispam.aucune_regle')) ?>

                                    <?php endif; ?>

                                </div>

                                <h4><?= h(t('antispam.journal')) ?></h4>

                                <pre class="entetes-postfix"><?=
                                    h($analyse['message_log'] ?? '')
                                ?></pre>

                            </details>

                        </td>

                    </tr>

                <?php endforeach; ?>

                <?php if (empty($analyses)): ?>

                    <tr>
                        <td colspan="8">
                            <?= h(t('antispam.aucune_analyse')) ?>
                        </td>
                    </tr>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>

<div class="information">

    <?= h(t('antispam.source_supervision')) ?>

    <?= h(t('antispam.score_rouge')) ?>

    <?= h(t('antispam.rejet_non_verifie')) ?>

</div>

<h2><?= h(t('antispam.administration')) ?></h2>

<div class="carte">

    <div class="actions-antispam">

        <?php if (
            ($_SESSION['role'] ?? '') === 'administrateur'
        ): ?>

            <a href="/antispam_parametres.php"
            class="bouton-domaine">

                <?= h(t('antispam.modifier_parametres')) ?>

            </a>

        <?php endif; ?>

        <?php if (
            ($_SESSION['role'] ?? '') === 'administrateur'
        ): ?>

            <a href="/listes_antispam.php?type=blanche"
            class="bouton-domaine">

                <?= h(t('antispam.liste_blanche')) ?>

            </a>

            <a href="/listes_antispam.php?type=noire"
            class="bouton-domaine">

                <?= h(t('antispam.liste_noire')) ?>

            </a>

        <?php endif; ?>

        <?php if (
            ($_SESSION['role'] ?? '') === 'administrateur'
        ): ?>

            <a href="/bayes_apprentissage.php"
            class="bouton-domaine">

                <?= h(t('antispam.apprentissage_bayes')) ?>

            </a>

        <?php endif; ?>

    </div>

    <div class="detail">

        <?= h(t('antispam.admin_seul')) ?>

    </div>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
