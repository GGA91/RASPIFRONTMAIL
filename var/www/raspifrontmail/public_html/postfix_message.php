<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

exigerAdministrateur();

$actualisationAuto = false;
$titre = 'RASPIFRONTMAIL - ' . t('postfix.titre_messages');

$erreur = '';
$entetes = '';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit(t('postfix.methode_interdite'));
}

if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit(t('postfix.csrf'));
}

$actions = [
    'consulter' => t('postfix.consulter_entetes'),
    'relancer'  => t('postfix.relancer_message'),
    'retenir'   => t('postfix.retenir_message'),
    'liberer'   => t('postfix.liberer_message'),
    'supprimer' => t('postfix.supprimer_message')
];

$action = $_POST['action'] ?? '';
$queueId = $_POST['queue_id'] ?? '';
$expediteur = $_POST['expediteur'] ?? null;

$arrivee = filter_var(
    $_POST['arrivee'] ?? null,
    FILTER_VALIDATE_INT
);

$taille = filter_var(
    $_POST['taille'] ?? null,
    FILTER_VALIDATE_INT
);

// Validation des paramètres

if (
    !is_string($action)
    || !isset($actions[$action])
    || !is_string($queueId)
    || !preg_match('/^[A-Za-z0-9]{5,64}$/D', $queueId)
    || strtoupper($queueId) === 'ALL'
    || $arrivee === false
    || $arrivee <= 0
    || $taille === false
    || $taille < 0
    || !is_string($expediteur)
    || strlen($expediteur) > 1024
    || preg_match('/[\x00-\x1F\x7F]/', $expediteur)
) {
    http_response_code(400);
    exit(t('postfix.parametres_invalides'));
}

$confirmation =
    ($_POST['confirmation'] ?? '') === '1';

// Consultation immédiate ou opération confirmée

if ($action === 'consulter' || $confirmation) {

    openlog('frontmail-web', LOG_PID, LOG_AUTH);

    syslog(
        LOG_INFO,
        sprintf(
            'Demande %s message %s - utilisateur ID %d - IP %s',
            $action,
            $queueId,
            (int) $_SESSION['utilisateur_id'],
            adresseIP()
        )
    );

    $commande =
        '/usr/bin/sudo -n ' .
        '/usr/local/sbin/frontmail-gestion-file ' .
        escapeshellarg($action) . ' ' .
        escapeshellarg($queueId) . ' ' .
        escapeshellarg((string) $arrivee) . ' ' .
        escapeshellarg((string) $taille) . ' ' .
        escapeshellarg($expediteur) .
        ' 2>&1';

    $sortie = [];
    $codeRetour = 1;

    exec($commande, $sortie, $codeRetour);

    if ($codeRetour === 0) {

        syslog(
            LOG_INFO,
            "Operation $action reussie : $queueId"
        );

        closelog();

        if ($action === 'consulter') {

            $entetes = implode("\n", $sortie);

        } else {

            $messagesConfirmation = [
                'relancer' =>
                    t('postfix.message_relance_ok'),
                'retenir' =>
                    t('postfix.message_retenu_ok'),
                'liberer' =>
                    t('postfix.message_libere_ok'),
                'supprimer' =>
                    t('postfix.message_supprime_ok')
            ];

            $_SESSION['message_postfix'] =
                $messagesConfirmation[$action]
                . ' — ' . $queueId;

            $_SESSION['succes_postfix'] = true;

            header('Location: /postfix.php', true, 303);
            exit;
        }

    } else {

        syslog(
            LOG_ERR,
            "Echec operation $action : $queueId"
        );

        closelog();

        $messageErreur = implode("\n", $sortie);

        $codesAutorises = [
            'message_absent',
            'message_identite',
            'message_incompatible',
            'operation_erreur'
        ];

        $code = 'operation_erreur';

        // Le moteur ajoute le code sur sa derniere ligne en cas d'echec.
        if (preg_match('/(?:^|\n)FRONTMAIL_CODE_ERREUR=([a-z_]+)\z/',
                $messageErreur, $correspondance)
            && in_array($correspondance[1], $codesAutorises, true)) {
            $code = $correspondance[1];
        }

        $erreur = t('postfix.' . $code);
    }
}

$reception = new DateTimeImmutable('@' . $arrivee);

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h($actions[$action]) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="carte formulaire-domaine">

    <label><?= h(t('postfix.identifiant_message')) ?></label>

    <input type="text"
           value="<?= h($queueId) ?>"
           readonly>

    <label><?= h(t('postfix.expediteur')) ?></label>

    <input type="text"
           value="<?= h($expediteur ?: t('postfix.expediteur_nul')) ?>"
           readonly>

    <label><?= h(t('postfix.date_reception')) ?></label>

    <input type="text"
           value="<?= h(dateLocale($reception->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'))) ?>"
           readonly>

    <label><?= h(t('postfix.taille_message')) ?></label>

    <input type="text"
           value="<?= h(tailleOctets($taille)) ?>"
           readonly>

    <?php if ($action === 'consulter' && $erreur === ''): ?>

        <h2><?= h(t('postfix.entetes')) ?></h2>

        <pre class="entetes-postfix"><?= h($entetes) ?></pre>

    <?php elseif ($erreur === ''): ?>

        <?php

        $avertissements = [
            'relancer' =>
                t('postfix.avertissement_relance'),
            'retenir' =>
                t('postfix.avertissement_retenir'),
            'liberer' =>
                t('postfix.avertissement_liberer'),
            'supprimer' =>
                t('postfix.avertissement_supprimer')
        ];

        ?>

        <div class="avertissement-domaine">

            <strong><?= h($actions[$action]) ?></strong>

            <p><?= h($avertissements[$action]) ?></p>

        </div>

        <form method="post" action="/postfix_message.php">

            <?php

            $champs = [
                'csrf_token' => jetonCSRF(),
                'action'     => $action,
                'queue_id'   => $queueId,
                'arrivee'    => (string) $arrivee,
                'taille'     => (string) $taille,
                'expediteur' => $expediteur
            ];

            ?>

            <?php foreach ($champs as $nom => $valeur): ?>

                <input type="hidden"
                       name="<?= h($nom) ?>"
                       value="<?= h($valeur) ?>">

            <?php endforeach; ?>

            <label class="confirmation-suppression">

                <input type="checkbox"
                       name="confirmation"
                       value="1"
                       required>

                <?= h(t('postfix.confirmer')) ?>

            </label>

            <div class="actions-domaines">

                <button type="submit"
                        class="<?= $action === 'supprimer'
                            ? 'bouton-supprimer'
                            : 'bouton-domaine' ?>">

                    <?= h($actions[$action]) ?>

                </button>

                <a href="/postfix.php"
                   class="bouton-annuler">

                    <?= h(t('postfix.annuler')) ?>

                </a>

            </div>

        </form>

    <?php endif; ?>

    <?php if ($action === 'consulter' || $erreur !== ''): ?>

        <div class="actions-domaines">

            <a href="/postfix.php"
               class="bouton-domaine">

                <?= h(t('postfix.retour')) ?>

            </a>

        </div>

    <?php endif; ?>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
