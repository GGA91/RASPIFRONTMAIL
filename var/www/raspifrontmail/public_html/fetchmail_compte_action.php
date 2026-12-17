<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/fetchmail.php';
require_once __DIR__ . '/../includes/fetchmail_traduction.php';

exigerAdministrateur();

$actualisationAuto = false;

$erreur = '';
$compte = [];

$actions = [

    'activer' => [
        'titre' => t('fetchmail.activer_titre'),
        'simulation' => 'simuler-activation',
        'bouton' => t('fetchmail.activer_bouton'),
        'message' => t('fetchmail.activer_ok'),
        'description' =>
            t('fetchmail.activer_description')
    ],

    'desactiver' => [
        'titre' => t('fetchmail.desactiver_titre'),
        'simulation' => 'simuler-desactivation',
        'bouton' => t('fetchmail.desactiver_bouton'),
        'message' => t('fetchmail.desactiver_ok'),
        'description' =>
            t('fetchmail.desactiver_description')
    ],

    'supprimer' => [
        'titre' => t('fetchmail.supprimer_titre'),
        'simulation' => 'simuler-suppression',
        'bouton' => t('fetchmail.supprimer_definitif'),
        'message' => t('fetchmail.supprimer_ok'),
        'description' =>
            t('fetchmail.supprimer_description')
    ]
];

$methodePOST =
    $_SERVER['REQUEST_METHOD'] === 'POST';

$parametres = $methodePOST ? $_POST : $_GET;

$action = $parametres['action'] ?? '';
$pollname = $parametres['pollname'] ?? '';

// --------------------------------------------------
// Validation de la demande
// --------------------------------------------------

if (
    !is_string($action)
    || !isset($actions[$action])
) {
    http_response_code(400);
    exit(t('fetchmail.action_interdite'));
}

if (
    !is_string($pollname)
    || !preg_match(
        '/^[A-Za-z0-9._-]{1,253}$/D',
        $pollname
    )
) {
    http_response_code(400);
    exit(t('fetchmail.id_invalide'));
}

$titre = 'RASPIFRONTMAIL - '
    . $actions[$action]['titre'];

// --------------------------------------------------
// Protection CSRF
// --------------------------------------------------

if ($methodePOST) {

    if (
        !is_string($_POST['csrf_token'] ?? null)
        || !verifierCSRF($_POST['csrf_token'])
    ) {
        http_response_code(403);
        exit(t('fetchmail.csrf'));
    }
}

// --------------------------------------------------
// Recuperation du compte
// --------------------------------------------------

try {

    $compte = rechercherCompteFetchmail($pollname);

    if (
        $action === 'activer'
        && $compte['actif'] === true
    ) {
        throw new RuntimeException(
            t('fetchmail.deja_actif')
        );
    }

    if (
        $action === 'desactiver'
        && $compte['actif'] === false
    ) {
        throw new RuntimeException(
            t('fetchmail.deja_desactive')
        );
    }

    // Un compte doit etre desactive avant suppression.

    if (
        $action === 'supprimer'
        && $compte['actif'] === true
    ) {
        throw new RuntimeException(
            t('fetchmail.desactiver_avant_supprimer')
        );
    }

} catch (RuntimeException $e) {

    $erreur = traduireErreurFetchmailPresentation($e->getMessage());

    $compte = [];

} catch (Throwable) {

    $erreur = t('fetchmail.compte_inaccessible');

    $compte = [];
}

// --------------------------------------------------
// Traitement de la demande POST
// --------------------------------------------------

if ($methodePOST && $compte !== []) {

    try {

        if (($_POST['confirmation'] ?? '') !== '1') {

            throw new InvalidArgumentException(
                t('fetchmail.confirmer_operation')
            );
        }

        $donnees = [
            'pollname' => $pollname
        ];

        openlog(
            'frontmail-web',
            LOG_PID,
            LOG_AUTH
        );

        try {

            syslog(
                LOG_INFO,
                sprintf(
                    'Demande gestion compte Fetchmail'
                    . ' - utilisateur ID %d'
                    . ' - IP %s'
                    . ' - action %s'
                    . ' - compte %s',
                    (int)$_SESSION['utilisateur_id'],
                    adresseIP(),
                    $action,
                    $pollname
                )
            );

            // --------------------------------------
            // Simulation obligatoire
            // --------------------------------------

            $simulation = gererCompteFetchmail(
                $actions[$action]['simulation'],
                $donnees
            );

            if (
                $simulation['ok'] !== true
                || ($simulation['simulation'] ?? null)
                    !== true
                || ($simulation['configuration_installee']
                    ?? null) !== false
            ) {
                throw new RuntimeException(
                    traduireResultatGestionFetchmail($simulation, 'fetchmail.simulation_echec')
                );
            }

            syslog(
                LOG_INFO,
                'Simulation Fetchmail réussie'
                . ' - action ' . $action
                . ' - compte ' . $pollname
            );

            // --------------------------------------
            // Application
            // --------------------------------------

            $resultat = gererCompteFetchmail(
                $action,
                $donnees
            );

            if (
                $resultat['ok'] !== true
                || ($resultat['simulation'] ?? null)
                    !== false
                || ($resultat['configuration_installee']
                    ?? null) !== true
            ) {
                throw new RuntimeException(
                    traduireResultatGestionFetchmail($resultat, 'fetchmail.application_non_confirmee')
                );
            }

            syslog(
                LOG_INFO,
                'Gestion compte Fetchmail réussie'
                . ' - action ' . $action
                . ' - compte ' . $pollname
            );

            $_SESSION['fetchmail_confirmation'] =
                $actions[$action]['message'];

            header(
                'Location: /fetchmail_comptes.php',
                true,
                303
            );

        } finally {

            closelog();
        }

        exit;

    } catch (InvalidArgumentException $e) {

        $erreur = traduireErreurFetchmailPresentation($e->getMessage());

    } catch (RuntimeException $e) {

        $erreur = traduireErreurFetchmailPresentation($e->getMessage());

    } catch (Throwable) {

        $erreur =
            t('fetchmail.erreur_interne_comptes');
    }

    openlog(
        'frontmail-web',
        LOG_PID,
        LOG_AUTH
    );

    syslog(
        LOG_WARNING,
        'Gestion compte Fetchmail non confirmée'
        . ' - utilisateur ID '
        . (int)$_SESSION['utilisateur_id']
        . ' - action ' . $action
        . ' - compte ' . $pollname
    );

    closelog();

    // En cas d'echec, ne pas proposer une nouvelle
    // execution avec un etat potentiellement ancien.

    $compte = [];
}

// --------------------------------------------------
// Affichage
// --------------------------------------------------

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h($actions[$action]['titre']) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<?php if ($compte !== []): ?>

    <div class="<?= $action === 'supprimer'
        ? 'alerte'
        : 'information' ?>">

        <?= h($actions[$action]['description']) ?>

    </div>

    <div class="carte">

        <h3>
            <?= h($compte['identifiant']) ?>
        </h3>

        <table>

            <tbody>

                <tr>

                    <th><?= h(t('fetchmail.permanent')) ?></th>

                    <td>
                        <code><?= h($pollname) ?></code>
                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.serveur')) ?></th>

                    <td>
                        <?= h($compte['serveur']) ?>
                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.identifiant')) ?></th>

                    <td>
                        <?= h($compte['identifiant']) ?>
                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.protocole')) ?></th>

                    <td>
                        <?= h($compte['protocole']) ?>
                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.port')) ?></th>

                    <td>
                        <?= h($compte['service']) ?>
                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.etat_actuel')) ?></th>

                    <td>

                        <?php if ($compte['actif']): ?>

                            <strong style="color:#15803d">
                                <?= h(t('fetchmail.active')) ?>
                            </strong>

                        <?php else: ?>

                            <strong style="color:#64748b">
                                <?= h(t('fetchmail.desactive')) ?>
                            </strong>

                        <?php endif; ?>

                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.conservation')) ?></th>

                    <td>

                        <?= $compte['conserver_messages']
                            ? t('fetchmail.oui')
                            : t('fetchmail.non') ?>

                    </td>

                </tr>

            </tbody>

        </table>

        <?php if (
            $action === 'activer'
            && !$compte['conserver_messages']
        ): ?>

            <div class="alerte">

                <?= h(t('fetchmail.avertissement_activation')) ?>

            </div>

        <?php endif; ?>

        <form method="post"
              action="/fetchmail_compte_action.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="action"
                   value="<?= h($action) ?>">

            <input type="hidden"
                   name="pollname"
                   value="<?= h($pollname) ?>">

            <p>

                <label class="confirmation-suppression">

                    <input type="checkbox"
                           name="confirmation"
                           value="1"
                           required>

                    <?= h(t('fetchmail.confirmation_operation')) ?>

                </label>

            </p>

            <div class="actions-domaines">

                <button type="submit"
                        class="bouton-domaine"
                        <?= $action === 'supprimer'
                            ? 'style="background:#b91c1c"'
                            : '' ?>>

                    <?= h($actions[$action]['bouton']) ?>

                </button>

                <a href="/fetchmail_comptes.php"
                   class="bouton-annuler">

                    <?= h(t('fetchmail.annuler')) ?>

                </a>

            </div>

        </form>

    </div>

<?php else: ?>

    <div class="actions-domaines">

        <a href="/fetchmail_comptes.php"
           class="bouton-annuler">

            <?= h(t('fetchmail.retour_comptes')) ?>

        </a>

    </div>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
