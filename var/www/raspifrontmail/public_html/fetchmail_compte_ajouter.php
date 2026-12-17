<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/fetchmail.php';
require_once __DIR__ . '/../includes/fetchmail_traduction.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('fetchmail.titre_ajouter');

$actualisationAuto = false;

$erreur = '';

$formulaire = [
    'serveur'             => '',
    'protocole'           => 'POP3',
    'port'                => '995',
    'identifiant'         => '',
    'destinataire'        => '',
    'actif'               => false,
    'conserver_messages'  => true
];

// --------------------------------------------------
// Traitement du formulaire
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        !is_string($_POST['csrf_token'] ?? null)
        || !verifierCSRF($_POST['csrf_token'])
    ) {
        http_response_code(403);
        exit(t('fetchmail.csrf'));
    }

    try {

        foreach ([
            'serveur',
            'protocole',
            'port',
            'identifiant',
            'destinataire'
        ] as $champ) {

            if (!is_string($_POST[$champ] ?? null)) {
                throw new InvalidArgumentException(
                    t('fetchmail.champ_invalide') . $champ
                );
            }

            $formulaire[$champ] = trim($_POST[$champ]);
        }

        $formulaire['actif'] =
            ($_POST['actif'] ?? '') === '1';

        $formulaire['conserver_messages'] =
            ($_POST['conserver_messages'] ?? '') === '1';

        if (($_POST['confirmation'] ?? '') !== '1') {

            throw new InvalidArgumentException(
                t('fetchmail.confirmer_creation')
            );
        }

        // ------------------------------------------
        // Validation des parametres
        // ------------------------------------------

        if (!in_array(
            $formulaire['protocole'],
            ['POP3', 'IMAP'],
            true
        )) {
            throw new InvalidArgumentException(
                t('fetchmail.protocole_interdit')
            );
        }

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

        foreach ([
            'serveur'      => 253,
            'identifiant'  => 320,
            'destinataire' => 254
        ] as $champ => $maximum) {

            if (
                $formulaire[$champ] === ''
                || mb_strlen($formulaire[$champ]) > $maximum
            ) {
                throw new InvalidArgumentException(
                    t('fetchmail.champ_invalide') . $champ
                );
            }
        }

        if (!filter_var(
            $formulaire['destinataire'],
            FILTER_VALIDATE_EMAIL
        )) {
            throw new InvalidArgumentException(
                t('fetchmail.adresse_invalide')
            );
        }

        if (
            !is_string($_POST['mot_de_passe'] ?? null)
            || $_POST['mot_de_passe'] === ''
            || mb_strlen($_POST['mot_de_passe']) > 1024
        ) {
            throw new InvalidArgumentException(
                t('fetchmail.mdp_distant_invalide')
            );
        }

        // ------------------------------------------
        // Construction de la demande JSON
        // ------------------------------------------

        $donnees = $formulaire;

        $donnees['port'] = $port;

        $donnees['mot_de_passe'] =
            $_POST['mot_de_passe'];

        unset($_POST['mot_de_passe']);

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
                    'Demande ajout compte Fetchmail'
                    . ' - utilisateur ID %d'
                    . ' - IP %s',
                    (int)$_SESSION['utilisateur_id'],
                    adresseIP()
                )
            );

            // --------------------------------------
            // Simulation obligatoire
            // --------------------------------------

            $simulation = gererCompteFetchmail(
                'simuler-ajout',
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
                'Simulation ajout compte Fetchmail réussie.'
            );

            // --------------------------------------
            // Application de la configuration
            // --------------------------------------

            $resultat = gererCompteFetchmail(
                'ajouter',
                $donnees
            );

            if (
                $resultat['ok'] !== true
                || ($resultat['configuration_installee']
                    ?? null) !== true
                || ($resultat['simulation'] ?? null)
                    !== false
            ) {
                throw new RuntimeException(
                    traduireResultatGestionFetchmail($resultat, 'fetchmail.creation_non_confirmee')
                );
            }

            syslog(
                LOG_INFO,
                'Ajout compte Fetchmail réussi.'
            );

            $_SESSION['fetchmail_confirmation'] =
                t('fetchmail.ajout_ok');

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
            t('fetchmail.erreur_interne_comptes');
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
        'Ajout compte Fetchmail non confirmé'
        . ' - utilisateur ID '
        . (int)$_SESSION['utilisateur_id']
    );

    closelog();
}

// --------------------------------------------------
// Affichage
// --------------------------------------------------

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('fetchmail.ajout_titre')) ?></h2>

<div class="information">

    <?= h(t('fetchmail.ajout_info')) ?>

</div>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="carte">

    <form method="post"
          action="/fetchmail_compte_ajouter.php"
          autocomplete="off">

        <input type="hidden"
               name="csrf_token"
               value="<?= h(jetonCSRF()) ?>">

        <table>

            <tbody>

                <tr>

                    <th>
                        <label for="serveur">
                            <?= h(t('fetchmail.serveur')) ?>
                        </label>
                    </th>

                    <td>

                        <input type="text"
                               id="serveur"
                               name="serveur"
                               maxlength="253"
                               placeholder="pop.free.fr"
                               value="<?= h(
                                   $formulaire['serveur']
                               ) ?>"
                               required>

                    </td>

                </tr>

                <tr>

                    <th>
                        <label for="protocole">
                            <?= h(t('fetchmail.protocole')) ?>
                        </label>
                    </th>

                    <td>

                        <select name="protocole"
                                id="protocole">

                            <?php foreach (
                                ['POP3', 'IMAP'] as $protocole
                            ): ?>

                                <option
                                    value="<?= h($protocole) ?>"
                                    <?= $formulaire['protocole']
                                        === $protocole
                                        ? 'selected'
                                        : '' ?>>

                                    <?= h($protocole) ?>

                                </option>

                            <?php endforeach; ?>

                        </select>

                    </td>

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
                               required>

                    </td>

                </tr>

                <tr>

                    <th>
                        <label for="identifiant">
                            <?= h(t('fetchmail.identifiant')) ?>
                        </label>
                    </th>

                    <td>

                        <input type="text"
                               name="identifiant"
                               id="identifiant"
                               maxlength="320"
                               value="<?= h(
                                   $formulaire['identifiant']
                               ) ?>"
                               required>

                    </td>

                </tr>

                <tr>

                    <th>
                        <label for="mot_de_passe">
                            <?= h(t('fetchmail.mdp_distant')) ?>
                        </label>
                    </th>

                    <td>

                        <input type="password"
                               name="mot_de_passe"
                               id="mot_de_passe"
                               maxlength="1024"
                               autocomplete="new-password"
                               required>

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
                            <?= h(t('fetchmail.avertissement_conserver')) ?>
                        </div>

                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.activation_compte')) ?></th>

                    <td>

                        <label>

                            <input type="checkbox"
                                   name="actif"
                                   value="1"
                                   <?= $formulaire['actif']
                                       ? 'checked' : '' ?>>

                            <?= h(t('fetchmail.activer_immediat')) ?>

                        </label>

                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.ssl')) ?></th>

                    <td>

                        <strong style="color:#15803d">
                            <?= h(t('fetchmail.obligatoire')) ?>
                        </strong>

                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.certificat')) ?></th>

                    <td>

                        <strong style="color:#15803d">
                            <?= h(t('fetchmail.obligatoire')) ?>
                        </strong>

                    </td>

                </tr>

                <tr>

                    <th><?= h(t('fetchmail.routage')) ?></th>

                    <td>
                        <code>127.0.0.1/2525</code>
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

                <?= h(t('fetchmail.confirmation_creation')) ?>

            </label>

        </p>

        <div class="actions-domaines">

            <button type="submit"
                    class="bouton-domaine">

                <?= h(t('fetchmail.ajouter_compte')) ?>

            </button>

            <a href="/fetchmail_comptes.php"
               class="bouton-annuler">

                <?= h(t('fetchmail.annuler')) ?>

            </a>

        </div>

    </form>

</div>

<script src="/js/fetchmail_compte_ajouter.js" defer></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
