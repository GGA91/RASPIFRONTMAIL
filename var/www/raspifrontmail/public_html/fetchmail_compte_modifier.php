<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/fetchmail.php';
require_once __DIR__ . '/../includes/fetchmail_traduction.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('fetchmail.titre_modifier');

$actualisationAuto = false;

$erreur = '';
$compte = [];
$formulaire = [];

$methodePOST = $_SERVER['REQUEST_METHOD'] === 'POST';

// --------------------------------------------------
// Identification du compte
// --------------------------------------------------

$pollname = $methodePOST
    ? ($_POST['pollname'] ?? '')
    : ($_GET['pollname'] ?? '');

if (
    !is_string($pollname)
    || !preg_match('/^[A-Za-z0-9._-]{1,253}$/D', $pollname)
) {
    http_response_code(400);
    exit(t('fetchmail.id_invalide'));
}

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
// Recuperation du compte existant
// --------------------------------------------------

try {

    $compte = rechercherCompteFetchmail($pollname);

    $destinataires = $compte['destinataires'] ?? [];

    if (
        count($destinataires) !== 1
        || !is_string($destinataires[0])
    ) {
        throw new RuntimeException(
            t('fetchmail.destination_non_prise')
        );
    }

    $formulaire = [
        'port' => (string)($compte['service'] ?? ''),
        'destinataire' => $destinataires[0],
        'conserver_messages' =>
            ($compte['conserver_messages'] ?? false) === true
    ];

} catch (Throwable) {

    $erreur =
        t('fetchmail.compte_non_modifiable');

    $compte = [];
}

// --------------------------------------------------
// Traitement de la modification
// --------------------------------------------------

if ($methodePOST && $compte !== []) {

    $donnees = [];

    try {

        if (($_POST['confirmation'] ?? '') !== '1') {

            throw new InvalidArgumentException(
                t('fetchmail.confirmer_modification')
            );
        }

        $donnees['pollname'] = $pollname;

        // ------------------------------------------
        // Port de connexion
        // ------------------------------------------

        if (($compte['actif'] ?? false) === false) {

            if (!is_string($_POST['port'] ?? null)) {

                throw new InvalidArgumentException(
                    t('fetchmail.port_invalide')
                );
            }

            $formulaire['port'] = trim($_POST['port']);

            $port = filter_var(
                $formulaire['port'],
                FILTER_VALIDATE_INT,
                [
                    'options' => [
                        'min_range' => 1,
                        'max_range' => 65535
                    ]
                ]
            );

            if ($port === false) {

                throw new InvalidArgumentException(
                    t('fetchmail.port_invalide')
                );
            }

            if ((string)$port !== (string)$compte['service']) {

                $donnees['port'] = $port;
            }
        }

        // ------------------------------------------
        // Destinataire local
        // ------------------------------------------

        if (!is_string($_POST['destinataire'] ?? null)) {

            throw new InvalidArgumentException(
                t('fetchmail.destinataire_invalide')
            );
        }

        $formulaire['destinataire'] =
            trim($_POST['destinataire']);

        if (
            mb_strlen($formulaire['destinataire']) > 254
            || !filter_var(
                $formulaire['destinataire'],
                FILTER_VALIDATE_EMAIL
            )
        ) {
            throw new InvalidArgumentException(
                t('fetchmail.adresse_invalide')
            );
        }

        if (
            $formulaire['destinataire']
            !== $destinataires[0]
        ) {

            $donnees['destinataire'] =
                $formulaire['destinataire'];
        }

        // ------------------------------------------
        // Mot de passe
        // ------------------------------------------

        if (!is_string($_POST['mot_de_passe'] ?? null)) {

            throw new InvalidArgumentException(
                t('fetchmail.mdp_invalide')
            );
        }

        if ($_POST['mot_de_passe'] !== '') {

            if (mb_strlen($_POST['mot_de_passe']) > 1024) {

                throw new InvalidArgumentException(
                    t('fetchmail.mdp_long')
                );
            }

            $donnees['mot_de_passe'] =
                $_POST['mot_de_passe'];
        }

        unset($_POST['mot_de_passe']);

        // ------------------------------------------
        // Conservation des messages
        // ------------------------------------------

        $formulaire['conserver_messages'] =
            ($_POST['conserver_messages'] ?? '') === '1';

        if (
            $formulaire['conserver_messages']
            !== ($compte['conserver_messages'] ?? false)
        ) {

            $donnees['conserver_messages'] =
                $formulaire['conserver_messages'];
        }

        // ------------------------------------------
        // Absence de modification
        // ------------------------------------------

        if (count($donnees) === 1) {

            $_SESSION['fetchmail_confirmation'] =
                t('fetchmail.aucune_modification');

            header(
                'Location: /fetchmail_comptes.php',
                true,
                303
            );

            exit;
        }

        // ------------------------------------------
        // Journalisation
        // ------------------------------------------

        openlog(
            'frontmail-web',
            LOG_PID,
            LOG_AUTH
        );

        try {

            syslog(
                LOG_INFO,
                sprintf(
                    'Demande modification compte Fetchmail'
                    . ' - utilisateur ID %d'
                    . ' - IP %s'
                    . ' - compte %s',
                    (int)$_SESSION['utilisateur_id'],
                    adresseIP(),
                    $pollname
                )
            );

            // --------------------------------------
            // Simulation obligatoire
            // --------------------------------------

            $simulation = gererCompteFetchmail(
                'simuler-modification',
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
                'Simulation modification Fetchmail réussie'
                . ' - compte ' . $pollname
            );

            // --------------------------------------
            // Application
            // --------------------------------------

            $resultat = gererCompteFetchmail(
                'modifier',
                $donnees
            );

            if (
                $resultat['ok'] !== true
                || ($resultat['simulation'] ?? null)
                    !== false
            ) {
                throw new RuntimeException(
                    traduireResultatGestionFetchmail($resultat, 'fetchmail.modification_non_confirmee')
                );
            }

            $modifie =
                ($resultat['configuration_installee']
                    ?? null) === true;

            syslog(
                LOG_INFO,
                ($modifie
                    ? 'Modification compte Fetchmail réussie'
                    : 'Aucune modification Fetchmail nécessaire')
                . ' - compte ' . $pollname
            );

            $_SESSION['fetchmail_confirmation'] =
                $modifie
                ? t('fetchmail.modification_ok')
                : t('fetchmail.aucune_modification');

            header(
                'Location: /fetchmail_comptes.php',
                true,
                303
            );

        } finally {

            unset($donnees['mot_de_passe']);

            closelog();
        }

        exit;

    } catch (InvalidArgumentException $e) {

        $erreur = traduireErreurFetchmailPresentation($e->getMessage());

    } catch (RuntimeException $e) {

        $erreur = traduireErreurFetchmailPresentation($e->getMessage());

    } catch (Throwable) {

        $erreur =
            t('fetchmail.erreur_interne_compte');
    }

    unset(
        $_POST['mot_de_passe'],
        $donnees['mot_de_passe']
    );

    openlog(
        'frontmail-web',
        LOG_PID,
        LOG_AUTH
    );

    syslog(
        LOG_WARNING,
        'Modification compte Fetchmail non confirmée'
        . ' - utilisateur ID '
        . (int)$_SESSION['utilisateur_id']
        . ' - compte ' . $pollname
    );

    closelog();
}

// --------------------------------------------------
// Affichage
// --------------------------------------------------

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('fetchmail.modifier_titre')) ?></h2>

<div class="information">

    <?= h(t('fetchmail.modifier_info')) ?>

</div>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<?php if ($compte !== []): ?>

    <div class="carte">

        <form method="post"
              action="/fetchmail_compte_modifier.php"
              autocomplete="off">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="pollname"
                   value="<?= h($pollname) ?>">

            <table>

                <tbody>

                    <tr>

                        <th><?= h(t('fetchmail.permanent')) ?></th>

                        <td>
                            <code><?= h($pollname) ?></code>
                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('fetchmail.etat_compte')) ?></th>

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

                        <th><?= h(t('fetchmail.serveur')) ?></th>

                        <td><?= h($compte['serveur']) ?></td>

                    </tr>

                    <tr>

                        <th><?= h(t('fetchmail.protocole')) ?></th>

                        <td><?= h($compte['protocole']) ?></td>

                    </tr>

                    <tr>

                        <th>
                            <label for="port">
                                <?= h(t('fetchmail.port')) ?>
                            </label>
                        </th>

                        <td>

                            <input type="number"
                                   name="port"
                                   id="port"
                                   min="1"
                                   max="65535"
                                   value="<?= h(
                                       $formulaire['port']
                                   ) ?>"
                                   <?= $compte['actif']
                                       ? 'disabled'
                                       : 'required' ?>>

                            <?php if ($compte['actif']): ?>

                                <div class="detail">
                                    <?= h(t('fetchmail.desactiver_port')) ?>
                                </div>

                            <?php endif; ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('fetchmail.identifiant')) ?></th>

                        <td>
                            <?= h($compte['identifiant']) ?>
                        </td>

                    </tr>

                    <tr>

                        <th>
                            <label for="mot_de_passe">
                                <?= h(t('fetchmail.nouveau_mdp')) ?>
                            </label>
                        </th>

                        <td>

                            <input type="password"
                                   name="mot_de_passe"
                                   id="mot_de_passe"
                                   maxlength="1024"
                                   autocomplete="new-password"
                                   style="width: min(100%, 400px)">

                            <div class="detail">
                                <?= h(t('fetchmail.conserver_mdp')) ?>
                            </div>

                        </td>

                    </tr>

                    <tr>

                        <th>
                            <label for="destinataire">
                                <?= h(t('fetchmail.destinataire')) ?>
                            </label>
                        </th>

                        <td>

                            <input type="email"
                                   name="destinataire"
                                   id="destinataire"
                                   maxlength="254"
                                   style="width: min(100%, 400px)"
                                   value="<?= h(
                                       $formulaire['destinataire']
                                   ) ?>"
                                   required>

                            <div class="detail">
                                <?= h(t('fetchmail.adresse_postfix')) ?>
                            </div>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('fetchmail.conservation')) ?></th>

                        <td>

                            <label>

                                <input type="checkbox"
                                       name="conserver_messages"
                                       value="1"
                                       <?= $formulaire[
                                           'conserver_messages'
                                       ] ? 'checked' : '' ?>>

                                <?= h(t('fetchmail.conserver')) ?>

                            </label>

                            <div class="detail">
                                <?= h(t('fetchmail.avertissement_conserver2')) ?>
                            </div>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('fetchmail.ssl')) ?></th>

                        <td>

                            <?= $compte['ssl']
                                ? t('fetchmail.active')
                                : t('fetchmail.attention_desactive') ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('fetchmail.certificat')) ?></th>

                        <td>

                            <?= $compte['verification_certificat']
                                ? t('fetchmail.active_f')
                                : t('fetchmail.attention_desactive_f') ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('fetchmail.routage')) ?></th>

                        <td>

                            <?php foreach (
                                $compte['serveurs_smtp'] ?? []
                                as $serveur
                            ): ?>

                                <div>
                                    <code><?= h($serveur) ?></code>
                                </div>

                            <?php endforeach; ?>

                        </td>

                    </tr>

                </tbody>

            </table>

            <p>

                <label class="confirmation-suppression">

                    <input type="checkbox"
                           name="confirmation"
                           value="1"
                           required>

                    <?= h(t('fetchmail.confirmation_modification')) ?>

                </label>

            </p>

            <div class="actions-domaines">

                <button type="submit"
                        class="bouton-domaine">

                    <?= h(t('fetchmail.enregistrer')) ?>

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
