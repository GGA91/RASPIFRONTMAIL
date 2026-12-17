<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

exigerConnexion();

// Etat RBL publie en lecture seule par le service systemd.
function postfixLireEtatRbl(): ?array
{
    $brut = @file_get_contents(
        '/var/lib/frontmail/rbl-web/etat.json',
        false,
        null,
        0,
        262145
    );

    if ($brut === false || strlen($brut) > 262144) {
        return null;
    }

    try {
        $etat = json_decode($brut, true, 512, JSON_THROW_ON_ERROR);

        if (!is_array($etat)
            || ($etat['version'] ?? null) !== 1
            || !is_int($etat['date_collecte'] ?? null)
            || !is_bool($etat['initialise'] ?? null)
            || !is_bool($etat['transaction_presente'] ?? null)
            || !is_bool($etat['brouillon'] ?? null)
        ) {
            return null;
        }

        if ($etat['initialise'] && !$etat['transaction_presente']) {
            if (!is_array($etat['configuration'] ?? null)
                || !is_bool($etat['configuration']['actif'] ?? null)
                || !is_array($etat['configuration']['fournisseurs'] ?? null)
                || !is_bool($etat['postfix_conforme'] ?? null)
            ) {
                return null;
            }
        }

        return $etat;
    } catch (Throwable $e) {
        error_log('Etat RBL illisible : ' . $e->getMessage());
        return null;
    }
}

function postfixEtatRblRecent(array $etat): bool
{
    $age = time() - $etat['date_collecte'];
    return $age >= 0 && $age <= 180;
}

function postfixLibelleEtatRbl(string $etat): string
{
    $libelles = [
        'repertorie' => 'postfix.rbl_repertorie',
        'non_repertorie' => 'postfix.rbl_non_repertorie',
        'reponse_vide' => 'postfix.rbl_reponse_vide',
        'erreur_dns' => 'postfix.rbl_erreur_dns',
        'erreur_fournisseur' => 'postfix.rbl_erreur_fournisseur',
        'codes_inattendus' => 'postfix.rbl_codes_inattendus'
    ];
    return t($libelles[$etat] ?? 'postfix.inconnu');
}

function postfixExecuterDiagnosticRbl(string $action, string $valeur): ?array
{
    // Execution non privilegiee : aucun sudo, aucun acces en ecriture a Postfix.
    $sortie = [];
    $code = 2;
    exec(
        '/usr/bin/timeout --kill-after=2s 25s /usr/local/sbin/frontmail-etat-rbl '
            . escapeshellarg($action) . ' ' . escapeshellarg($valeur) . ' 2>&1',
        $sortie,
        $code
    );

    if (!in_array($code, [0, 1], true)) {
        error_log('Diagnostic RBL non disponible (code ' . $code . ')');
        return null;
    }

    try {
        $resultat = json_decode(implode("\n", $sortie), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($resultat)
            || ($resultat['action'] ?? null) !== $action
            || ($resultat['valeur'] ?? null) !== $valeur
            || !is_bool($resultat['conforme'] ?? null)
            || !is_array($resultat['fournisseurs'] ?? null)
        ) {
            return null;
        }
        return $resultat;
    } catch (Throwable $e) {
        error_log('Reponse diagnostic RBL invalide : ' . $e->getMessage());
        return null;
    }
}

// Traitement des actions administratives Postfix

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    exigerAdministrateur();

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit(t('postfix.csrf'));
    }

    $action = $_POST['action'] ?? '';

    if (in_array($action, ['rbl_tester', 'rbl_rechercher'], true)) {

        $etatRbl = postfixLireEtatRbl();
        $valeur = $_POST['valeur_rbl'] ?? '';
        $commandeRbl = $action === 'rbl_tester' ? 'tester' : 'rechercher';
        $valide = is_string($valeur);

        if ($valide && $commandeRbl === 'tester') {
            $valide = preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $valeur) === 1;
        } elseif ($valide) {
            $valeur = trim($valeur);
            $valide = filter_var(
                $valeur,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) !== false;
        }

        unset($_SESSION['resultat_rbl'], $_SESSION['message_rbl']);

        if (!$valide) {
            $_SESSION['message_rbl'] = 'postfix.rbl_parametre_invalide';
        } elseif ($etatRbl === null
            || !postfixEtatRblRecent($etatRbl)
            || !$etatRbl['initialise']
            || $etatRbl['transaction_presente']
            || !$etatRbl['postfix_conforme']
        ) {
            $_SESSION['message_rbl'] = 'postfix.rbl_indisponible';
        } else {
            $resultatRbl = postfixExecuterDiagnosticRbl($commandeRbl, $valeur);
            if ($resultatRbl === null) {
                $_SESSION['message_rbl'] = 'postfix.rbl_diagnostic_erreur';
            } else {
                $_SESSION['resultat_rbl'] = $resultatRbl;
            }
        }

        header('Location: /postfix.php#gestion-rbl', true, 303);
        exit;
    }

    if ($action !== 'relancer') {
        http_response_code(400);
        exit(t('postfix.action_interdite'));
    }

    openlog('frontmail-web', LOG_PID, LOG_AUTH);

    syslog(
        LOG_INFO,
        sprintf(
            'Demande relance file Postfix - utilisateur ID %d - IP %s',
            (int) $_SESSION['utilisateur_id'],
            adresseIP()
        )
    );

    $sortie = [];
    $codeRetour = 1;

    exec(
        '/usr/bin/timeout 15s /usr/sbin/postqueue -f 2>&1',
        $sortie,
        $codeRetour
    );

    if ($codeRetour === 0) {

        $_SESSION['message_postfix'] =
            t('postfix.relance_ok');

        $_SESSION['succes_postfix'] = true;

        syslog(
            LOG_INFO,
            'Relance de la file Postfix réussie.'
        );

    } else {

        $_SESSION['message_postfix'] =
            t('postfix.relance_erreur');

        $_SESSION['succes_postfix'] = false;

        syslog(
            LOG_ERR,
            'Echec relance Postfix : '
                . implode(' ', $sortie)
        );
    }

    closelog();

    header('Location: /postfix.php', true, 303);
    exit;
}

$titre = 'RASPIFRONTMAIL - ' . t('postfix.titre');

$actualisationAuto = true;

$messages = [];
$erreur = '';
$tailleTotale = 0;

$compteurs = [
    'active'   => 0,
    'deferred' => 0,
    'hold'     => 0,
    'incoming' => 0,
    'autres'   => 0
];

$libellesFiles = [
    'active'   => t('postfix.actif'),
    'deferred' => t('postfix.differe'),
    'hold'     => t('postfix.retenu'),
    'incoming' => t('postfix.entrant')
];

$classesFiles = [
    'active'   => 'vert',
    'deferred' => 'orange',
    'hold'     => 'rouge',
    'incoming' => ''
];

// Lecture directe de la file Postfix

try {

    $sortie = [];
    $codeRetour = 1;

    exec(
        '/usr/bin/timeout 15s /usr/sbin/postqueue -j 2>&1',
        $sortie,
        $codeRetour
    );

    if ($codeRetour !== 0) {

        error_log(implode("\n", $sortie));

        throw new RuntimeException(
            'Impossible de consulter la file Postfix.'
        );
    }

    foreach ($sortie as $ligne) {

        if (trim($ligne) === '') {
            continue;
        }

        $message = json_decode(
            $ligne,
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        if (
            !is_array($message)
            || !isset(
                $message['queue_id'],
                $message['queue_name'],
                $message['arrival_time'],
                $message['message_size'],
                $message['sender'],
                $message['recipients']
            )
            || !is_array($message['recipients'])
        ) {

            throw new RuntimeException(
                'Format de message Postfix inattendu.'
            );
        }

        // Eviter les doublons lors de la lecture

        $messages[$message['queue_id']] = $message;
    }

    // Calcul des indicateurs

    foreach ($messages as $message) {

        $file = $message['queue_name'];

        if (isset($compteurs[$file])) {
            $compteurs[$file]++;
        } else {
            $compteurs['autres']++;
        }

        $tailleTotale += (int) $message['message_size'];
    }

    // Messages les plus anciens en premier

    uasort(
        $messages,
        static fn($a, $b) =>
            $a['arrival_time'] <=> $b['arrival_time']
    );

} catch (Throwable $e) {

    error_log($e->getMessage());

    $erreur = t('postfix.erreur_file');

    $messages = [];
    $tailleTotale = 0;

    foreach ($compteurs as $cle => $valeur) {
        $compteurs[$cle] = 0;
    }
}

// Date locale de consultation

$maintenant = new DateTimeImmutable(
    'now',
    new DateTimeZone('UTC')
);

// Indicateurs de la file d'attente

$indicateurs = [
    [t('postfix.total'), count($messages), ''],
    [t('postfix.actifs'), $compteurs['active'], 'vert'],
    [t('postfix.differes'), $compteurs['deferred'], 'orange'],
    [t('postfix.retenus'), $compteurs['hold'], 'rouge'],
    [t('postfix.entrants'), $compteurs['incoming'], ''],
    [t('postfix.autres'), $compteurs['autres'], '']
];

$etatRbl = postfixLireEtatRbl();
$rblRecent = $etatRbl !== null && postfixEtatRblRecent($etatRbl);
$rblConfiguration = $etatRbl['configuration'] ?? null;
$rblAdmin = ($_SESSION['role'] ?? '') === 'administrateur';
$rblDiagnosticsDisponibles = $rblAdmin && $rblRecent
    && $etatRbl['initialise']
    && !$etatRbl['transaction_presente']
    && $etatRbl['postfix_conforme'] === true;
$resultatRbl = $_SESSION['resultat_rbl'] ?? null;
$messageRbl = $_SESSION['message_rbl'] ?? null;
unset($_SESSION['resultat_rbl'], $_SESSION['message_rbl']);

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('postfix.file_titre')) ?></h2>

<?php if (isset($_SESSION['message_postfix'])): ?>

    <div class="<?= !empty($_SESSION['succes_postfix'])
        ? 'confirmation-domaine'
        : 'alerte' ?>">

        <?= h($_SESSION['message_postfix']) ?>

    </div>

    <?php

    unset(
        $_SESSION['message_postfix'],
        $_SESSION['succes_postfix']
    );

    ?>

<?php endif; ?>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="information">

    <?= h(t('postfix.consultation')) ?>

    <strong>
        <?= h(dateLocale($maintenant->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'))) ?>
    </strong>

    <?= h(t('postfix.actualisation')) ?>

</div>

<div class="grille">

    <?php foreach (
        $indicateurs as [$libelle, $valeur, $classe]
    ): ?>

        <div class="carte">

            <div class="libelle">
                <?= h($libelle) ?>
            </div>

            <div class="valeur <?= h($classe) ?>">

                <?= $erreur === ''
                    ? nombre($valeur)
                    : '—' ?>

            </div>

        </div>

    <?php endforeach; ?>

    <div class="carte">

        <div class="libelle">
            <?= h(t('postfix.taille_totale')) ?>
        </div>

        <div class="valeur">

            <?= $erreur === ''
                ? h(tailleOctets($tailleTotale))
                : '—' ?>

        </div>

    </div>

</div>

<h2><?= h(t('postfix.liste')) ?></h2>

<div class="carte">

    <div class="actions-postfix">

        <a href="/postfix.php"
           class="bouton-domaine">

            <?= h(t('postfix.actualiser')) ?>

        </a>

        <?php if (
            ($_SESSION['role'] ?? '') === 'administrateur'
        ): ?>

        <form method="post" action="/postfix.php">

            <input type="hidden"
                name="csrf_token"
                value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                name="action"
                value="relancer">

            <button type="submit"
                    class="bouton-domaine"
                    <?= $erreur !== '' ? 'disabled' : '' ?>>

                <?= h(t('postfix.relancer_distribution')) ?>

            </button>

        </form>

        <?php endif; ?>

    </div>

    <?php if ($erreur !== ''): ?>

        <div class="alerte">
            <?= h(t('postfix.file_indisponible')) ?>
        </div>

    <?php elseif (empty($messages)): ?>

        <div class="file-postfix-vide">

            <span class="voyant actif"></span>

            <strong>
                <?= h(t('postfix.file_vide')) ?>
            </strong>

            <div class="detail">
                <?= h(t('postfix.aucun_message')) ?>
            </div>

        </div>

    <?php else: ?>

        <div style="overflow-x:auto">

            <table class="table-postfix">

                <thead>

                    <tr>
                        <th><?= h(t('postfix.queue_id')) ?></th>
                        <th><?= h(t('postfix.reception')) ?></th>
                        <th><?= h(t('postfix.expediteur')) ?></th>
                        <th><?= h(t('postfix.destinataires')) ?></th>
                        <th><?= h(t('postfix.taille')) ?></th>
                        <th><?= h(t('postfix.etat')) ?></th>
                        <th><?= h(t('postfix.actions')) ?></th>
                    </tr>

                </thead>

                <tbody>

                    <?php foreach ($messages as $message): ?>

                        <?php

                        $file = $message['queue_name'];

                        $reception = new DateTimeImmutable(
                            '@' . (int) $message['arrival_time']
                        );

                        ?>

                        <tr>

                            <td>

                                <strong class="queue-id">

                                    <?= h($message['queue_id']) ?>

                                </strong>

                            </td>

                            <td>

                                <?= h(dateLocale($reception->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'))) ?>

                            </td>

                            <td>

                                <?= h(
                                    $message['sender'] !== ''
                                        ? $message['sender']
                                        : t('postfix.expediteur_nul_detail')
                                ) ?>

                            </td>

                            <td>

                                <?php foreach (
                                    $message['recipients']
                                    as $destinataire
                                ): ?>

                                    <div class="destinataire-postfix">

                                        <strong>

                                            <?= h(
                                                $destinataire['address']
                                                ?? t('postfix.inconnu')
                                            ) ?>

                                        </strong>

                                        <?php if (!empty(
                                            $destinataire['delay_reason']
                                        )): ?>

                                            <div class="motif-postfix">

                                                <?= h(
                                                    $destinataire['delay_reason']
                                                ) ?>

                                            </div>

                                        <?php endif; ?>

                                    </div>

                                <?php endforeach; ?>

                            </td>

                            <td>

                                <?= h(tailleOctets(
                                    (int) $message['message_size']
                                )) ?>

                            </td>

                            <td>

                                <strong class="<?= h(
                                    $classesFiles[$file] ?? ''
                                ) ?>">

                                    <?= h(
                                        $libellesFiles[$file] ?? $file
                                    ) ?>

                                </strong>

                            </td>

                            <td>

                                <div class="boutons-postfix">

                                    <?php if (
                                        ($_SESSION['role'] ?? '') === 'administrateur'
                                    ): ?>

                                        <?php

                                        $operations = [
                                            ['consulter', t('postfix.consulter'), 'bouton-consulter']
                                        ];

                                        if ($file === 'deferred') {

                                            $operations[] = [
                                                'relancer',
                                                t('postfix.relancer'),
                                                'bouton-domaine'
                                            ];

                                            $operations[] = [
                                                'retenir',
                                                t('postfix.retenir'),
                                                'bouton-retenir'
                                            ];
                                        }

                                        if ($file === 'hold') {

                                            $operations[] = [
                                                'liberer',
                                                t('postfix.liberer'),
                                                'bouton-liberer'
                                            ];

                                            $operations[] = [
                                                'supprimer',
                                                t('postfix.supprimer'),
                                                'bouton-supprimer'
                                            ];
                                        }

                                        ?>

                                        <?php foreach (
                                            $operations as [$action, $libelle, $classe]
                                        ): ?>

                                            <form method="post"
                                                action="/postfix_message.php">

                                                <?php

                                                $champs = [
                                                    'csrf_token' => jetonCSRF(),
                                                    'action'     => $action,
                                                    'queue_id'   => $message['queue_id'],
                                                    'arrivee'    => (string) $message['arrival_time'],
                                                    'taille'     => (string) $message['message_size'],
                                                    'expediteur' => $message['sender']
                                                ];

                                                ?>

                                                <?php foreach ($champs as $nom => $valeur): ?>

                                                    <input type="hidden"
                                                        name="<?= h($nom) ?>"
                                                        value="<?= h($valeur) ?>">

                                                <?php endforeach; ?>

                                                <button type="submit"
                                                        class="<?= h($classe) ?>">

                                                    <?= h($libelle) ?>

                                                </button>

                                            </form>

                                        <?php endforeach; ?>

                                    <?php else: ?>

                                        <span class="detail">
                                            <?= h(t('postfix.reserve_admin')) ?>
                                        </span>

                                    <?php endif; ?>

                                </div>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

        </div>

    <?php endif; ?>

</div>

<div class="information">

    <?= h(t('postfix.source')) ?>

    <?= h(t('postfix.consultation_directe')) ?>

    <?= h(t(($_SESSION['role'] ?? '') === 'administrateur' ? 'postfix.mode_admin' : 'postfix.mode_consultation')) ?>

</div>

<h2 id="gestion-rbl"><?= h(t('postfix.rbl_titre')) ?></h2>

<?php if ($rblAdmin): ?>
    <div class="actions-postfix">
        <a class="bouton-domaine" href="/rbl.php"><?= h(t('postfix.rbl_admin_titre')) ?></a>
    </div>
<?php endif; ?>

<?php if ($messageRbl !== null && $rblAdmin): ?>
    <div class="alerte"><?= h(t($messageRbl)) ?></div>
<?php endif; ?>

<?php if ($etatRbl === null): ?>
    <div class="alerte"><?= h(t('postfix.rbl_indisponible')) ?></div>
<?php elseif (!$rblRecent): ?>
    <div class="alerte"><?= h(t('postfix.rbl_etat_ancien')) ?></div>
<?php elseif (!$etatRbl['initialise']): ?>
    <div class="information"><?= h(t('postfix.rbl_non_initialise')) ?></div>
<?php elseif ($etatRbl['transaction_presente']): ?>
    <div class="alerte"><?= h(t('postfix.rbl_transaction')) ?></div>
<?php elseif (is_array($rblConfiguration)): ?>

    <div class="grille">
        <div class="carte">
            <div class="libelle"><?= h(t('postfix.rbl_filtrage')) ?></div>
            <div class="valeur <?= $rblConfiguration['actif'] ? 'vert' : '' ?>">
                <?= h(t($rblConfiguration['actif'] ? 'postfix.rbl_active' : 'postfix.rbl_desactive')) ?>
            </div>
        </div>
        <div class="carte">
            <div class="libelle"><?= h(t('postfix.rbl_conformite')) ?></div>
            <div class="valeur <?= $etatRbl['postfix_conforme'] ? 'vert' : 'rouge' ?>">
                <?= h(t($etatRbl['postfix_conforme'] ? 'postfix.rbl_conforme' : 'postfix.rbl_non_conforme')) ?>
            </div>
        </div>
        <div class="carte">
            <div class="libelle"><?= h(t('postfix.rbl_fournisseurs')) ?></div>
            <div class="valeur"><?= nombre(count($rblConfiguration['fournisseurs'])) ?></div>
        </div>
    </div>

    <?php if ($etatRbl['brouillon']): ?>
        <div class="alerte"><?= h(t('postfix.rbl_brouillon')) ?></div>
    <?php endif; ?>

    <div class="information">
        <?= h(t('postfix.rbl_publie')) ?>
        <strong><?= h(dateLocale(gmdate('Y-m-d H:i:s', $etatRbl['date_collecte']))) ?></strong>
    </div>

    <div class="carte">
        <div class="actions-postfix">
            <a href="/postfix.php#gestion-rbl" class="bouton-domaine">
                <?= h(t('postfix.rbl_actualiser')) ?>
            </a>
        </div>

        <?php if (empty($rblConfiguration['fournisseurs'])): ?>
            <div class="information"><?= h(t('postfix.rbl_aucun')) ?></div>
        <?php else: ?>
            <div style="overflow-x:auto">
                <table class="table-postfix">
                    <thead>
                        <tr>
                            <th><?= h(t('postfix.rbl_fournisseur')) ?></th>
                            <th><?= h(t('postfix.rbl_zone')) ?></th>
                            <th><?= h(t('postfix.rbl_mode')) ?></th>
                            <th><?= h(t('postfix.actions')) ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($rblConfiguration['fournisseurs'] as $fournisseur): ?>
                            <?php
                            $modeRbl = !$fournisseur['actif'] ? 'desactive' : $fournisseur['mode'];
                            $modeRblCle = match ($modeRbl) {
                                'observation' => 'postfix.rbl_observation',
                                'protection' => 'postfix.rbl_protection',
                                default => 'postfix.rbl_desactive',
                            };
                            ?>
                            <tr>
                                <td><strong><?= h($fournisseur['nom']) ?></strong></td>
                                <td><?= h($fournisseur['zone']) ?></td>
                                <td><?= h(t($modeRblCle)) ?></td>
                                <td>
                                    <?php if ($rblDiagnosticsDisponibles): ?>
                                        <form method="post" action="/postfix.php#gestion-rbl">
                                            <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
                                            <input type="hidden" name="action" value="rbl_tester">
                                            <input type="hidden" name="valeur_rbl" value="<?= h($fournisseur['id']) ?>">
                                            <button type="submit" class="bouton-consulter"><?= h(t('postfix.rbl_tester')) ?></button>
                                        </form>
                                    <?php else: ?>
                                        <span class="detail">—</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>

        <?php if ($rblDiagnosticsDisponibles && array_filter($rblConfiguration['fournisseurs'], static fn($f) => $f['actif'])): ?>
            <form method="post" action="/postfix.php#gestion-rbl" class="actions-postfix" style="margin-top:1rem">
                <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
                <input type="hidden" name="action" value="rbl_rechercher">
                <label for="rbl-ip"><?= h(t('postfix.rbl_adresse_ip')) ?></label>
                <input type="text" name="valeur_rbl" id="rbl-ip" maxlength="15" required
                       inputmode="decimal" autocomplete="off">
                <button type="submit" class="bouton-domaine"><?= h(t('postfix.rbl_rechercher')) ?></button>
            </form>
        <?php endif; ?>

        <?php if (!$rblAdmin): ?>
            <div class="information"><?= h(t('postfix.rbl_diagnostics_admin')) ?></div>
        <?php endif; ?>
    </div>

<?php endif; ?>

<?php if ($rblAdmin && is_array($resultatRbl)): ?>
    <div class="carte" style="margin-top:1rem">
        <h3><?= h(t($resultatRbl['action'] === 'tester' ? 'postfix.rbl_resultats_test' : 'postfix.rbl_resultats_recherche')) ?>
            — <?= h($resultatRbl['valeur']) ?></h3>
        <div class="<?= $resultatRbl['conforme'] ? 'confirmation-domaine' : 'alerte' ?>">
            <?= h(t($resultatRbl['conforme'] ? 'postfix.rbl_diagnostic_ok' : 'postfix.rbl_diagnostic_non_conforme')) ?>
        </div>
        <div style="overflow-x:auto">
            <table class="table-postfix">
                <thead>
                    <tr>
                        <th><?= h(t('postfix.rbl_fournisseur')) ?></th>
                        <th><?= h(t('postfix.rbl_controle')) ?></th>
                        <th><?= h(t('postfix.etat')) ?></th>
                        <th><?= h(t('postfix.rbl_statut_dns')) ?></th>
                        <th><?= h(t('postfix.rbl_codes')) ?></th>
                        <th><?= h(t('postfix.rbl_duree')) ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($resultatRbl['fournisseurs'] as $fournisseur): ?>
                        <?php
                        $lignesRbl = $resultatRbl['action'] === 'tester'
                            ? [['postfix.rbl_positif', $fournisseur['positif']], ['postfix.rbl_negatif', $fournisseur['negatif']]]
                            : [['postfix.rbl_recherche', $fournisseur]];
                        ?>
                        <?php foreach ($lignesRbl as [$libelleRbl, $reponseRbl]): ?>
                            <tr>
                                <td><?= h($fournisseur['nom']) ?></td>
                                <td><?= h(t($libelleRbl)) ?></td>
                                <td><?= h(postfixLibelleEtatRbl($reponseRbl['etat'])) ?></td>
                                <td><?= h($reponseRbl['statut_dns']) ?></td>
                                <td><?= h(implode(', ', $reponseRbl['codes']) ?: '—') ?></td>
                                <td><?= $reponseRbl['duree_ms'] !== null ? h((string) $reponseRbl['duree_ms']) : '—' ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
