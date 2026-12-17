<?php

declare(strict_types=1);

// --------------------------------------------------
// RASPIFRONTMAIL
// Administration SMTP sortante
// Version 1.1 - Interface multilingue
// --------------------------------------------------

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';
require_once __DIR__ . '/../includes/smtp_sortant.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('smtp_sortant.titre');
$actualisationAuto = false;

$erreur = '';
$confirmation = '';
$resultat = null;
$etat = null;


// --------------------------------------------------
// Lecture securisee des champs du formulaire
// --------------------------------------------------

function champSMTP(
    string $nom,
    int $maximum,
    bool $conserverEspaces = false
): string {

    $valeur = $_POST[$nom] ?? '';

    if (
        !is_string($valeur)
        || strlen($valeur) > $maximum
    ) {

        throw new InvalidArgumentException(
            t('smtp_sortant.parametre_invalide', ['nom' => $nom])
        );
    }

    return $conserverEspaces
        ? $valeur
        : trim($valeur);
}


// --------------------------------------------------
// Traitement des demandes
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

        http_response_code(403);

        exit(t('smtp_sortant.csrf'));
    }

    try {

        $action = champSMTP('action', 32);

        if (!in_array(
            $action,
            [
                'simuler',
                'modifier',
                'diagnostiquer',
                'envoyer'
            ],
            true
        )) {

            throw new InvalidArgumentException(
                t('smtp_sortant.action_invalide')
            );
        }

        openlog(
            'frontmail-web',
            LOG_PID,
            LOG_AUTH
        );

        syslog(
            LOG_INFO,
            sprintf(
                'Demande SMTP sortante - action=%s'
                . ' - utilisateur ID %d - IP %s',
                $action,
                (int)$_SESSION['utilisateur_id'],
                adresseIP()
            )
        );

        if (in_array(
            $action,
            ['simuler', 'modifier'],
            true
        )) {

            if (
                $action === 'modifier'
                && ($_POST['confirmation'] ?? '') !== '1'
            ) {

                throw new InvalidArgumentException(
                    t('smtp_sortant.confirmation_requise')
                );
            }

            $serveur = champSMTP('serveur', 253);

            $port = champSMTP('port', 5);

            if (
                !ctype_digit($port)
                || (int)$port < 1
                || (int)$port > 65535
            ) {

                throw new InvalidArgumentException(
                    t('smtp_sortant.port_invalide')
                );
            }

            $chiffrement = champSMTP(
                'chiffrement',
                16
            );

            if (!in_array(
                $chiffrement,
                ['aucun', 'starttls', 'tls'],
                true
            )) {

                throw new InvalidArgumentException(
                    t('smtp_sortant.chiffrement_invalide')
                );
            }

            $authentification =
                ($_POST['authentification'] ?? '') === '1';

            if (
                $authentification
                && $chiffrement === 'aucun'
            ) {

                throw new InvalidArgumentException(
                    t('smtp_sortant.auth_sans_tls')
                );
            }

            $identifiant = champSMTP(
                'identifiant',
                254
            );

            $motDePasse = champSMTP(
                'mot_de_passe',
                4096,
                true
            );

            if (!$authentification) {

                $identifiant = '';
                $motDePasse = '';
            }

            $donnees = [

                'serveur' => $serveur,

                'port' => (int)$port,

                'chiffrement' => $chiffrement,

                'authentification' =>
                    $authentification,

                'identifiant' => $identifiant,

                'mot_de_passe' => $motDePasse,

                'adresse_expediteur' =>
                    champSMTP(
                        'adresse_expediteur',
                        254
                    ),

                'nom_expediteur' =>
                    champSMTP(
                        'nom_expediteur',
                        512
                    ),

                'destinataire_notifications' =>
                    champSMTP(
                        'destinataire_notifications',
                        254
                    )
            ];

            try {

                $resultat = gererConfigurationSMTP(
                    $action,
                    $donnees
                );

            } finally {

                unset(
                    $donnees,
                    $motDePasse,
                    $_POST['mot_de_passe']
                );
            }

        } else {

            $resultat = testerConfigurationSMTP(
                $action,
                langueCourante()
            );
        }

        if ($resultat['ok']) {

            $confirmation =
                traduireResultatSMTPSortant($resultat, in_array($action, ['diagnostiquer', 'envoyer'], true));

            syslog(
                LOG_INFO,
                'Operation SMTP reussie : ' . $action
            );

        } else {

            $erreur =
                traduireResultatSMTPSortant($resultat, in_array($action, ['diagnostiquer', 'envoyer'], true));

            syslog(
                LOG_WARNING,
                'Operation SMTP refusee : ' . $action
            );
        }

    } catch (InvalidArgumentException $e) {

        $erreur = match ($e->getMessage()) {
            'Demande SMTP trop volumineuse.' => t('smtp_sortant.demande_volumineuse'),
            'Action SMTP non autorisee.' => t('smtp_sortant.action_moteur_invalide'),
            'Action de test SMTP non autorisee.' => t('smtp_sortant.action_test_invalide'),
            default => $e->getMessage()
        };

    } catch (Throwable $e) {

        $erreur =
            t('smtp_sortant.erreur_operation');

        error_log(
            'RASPIFRONTMAIL : erreur administration SMTP.'
        );

    } finally {

        closelog();
    }

    // Aucun mot de passe conserve dans la session.

    $_SESSION['smtp_sortant_resultat'] = [

        'confirmation' => $confirmation,

        'erreur' => $erreur,

        'resultat' => $resultat
    ];

    header(
        'Location: /smtp_sortant.php',
        true,
        303
    );

    exit;
}


// --------------------------------------------------
// Recuperation du resultat de la derniere demande
// --------------------------------------------------

if (isset($_SESSION['smtp_sortant_resultat'])) {

    $donnees =
        $_SESSION['smtp_sortant_resultat'];

    unset($_SESSION['smtp_sortant_resultat']);

    $confirmation =
        $donnees['confirmation'] ?? '';

    $erreur =
        $donnees['erreur'] ?? '';

    $resultat =
        $donnees['resultat'] ?? null;
}


// --------------------------------------------------
// Consultation de la configuration actuelle
// --------------------------------------------------

try {

    $etat = consulterEtatSMTP();

} catch (Throwable $e) {

    $erreur .= ($erreur !== '' ? ' ' : '')
        . t('smtp_sortant.lecture_impossible');
}


// --------------------------------------------------
// Libelles des etapes de diagnostic
// --------------------------------------------------

$libellesDiagnostic = [

    'configuration' =>
        t('smtp_sortant.diag_configuration'),

    'dns' =>
        t('smtp_sortant.diag_dns'),

    'connexion_tcp' =>
        t('smtp_sortant.diag_tcp'),

    'accueil_smtp' =>
        t('smtp_sortant.diag_accueil'),

    'ehlo' =>
        t('smtp_sortant.diag_ehlo'),

    'tls' =>
        t('smtp_sortant.diag_tls'),

    'ehlo_apres_tls' =>
        t('smtp_sortant.diag_ehlo_tls'),

    'authentification' =>
        t('smtp_sortant.diag_auth'),

    'expediteur' =>
        t('smtp_sortant.diag_expediteur'),

    'destinataire' =>
        t('smtp_sortant.diag_destinataire'),

    'annulation_smtp' =>
        t('smtp_sortant.diag_annulation'),

    'message' =>
        t('smtp_sortant.diag_message')
];

$libellesModifications = [

    'serveur' => t('smtp_sortant.serveur'),

    'port' => t('smtp_sortant.port'),

    'chiffrement' => t('smtp_sortant.chiffrement'),

    'authentification' => t('smtp_sortant.authentification'),

    'identifiant' => t('smtp_sortant.identifiant'),

    'mot_de_passe' => t('smtp_sortant.mot_de_passe'),

    'adresse_expediteur' => t('smtp_sortant.adresse_expediteur_court'),

    'nom_expediteur' => t('smtp_sortant.nom_expediteur_court'),

    'destinataire_notifications' =>
        t('smtp_sortant.destinataire_notifications_court'),

    'activation' => t('smtp_sortant.activation'),
    'niveau_tls' => t('smtp_sortant.niveau_tls')
];

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('smtp_sortant.configuration')) ?></h2>

<?php if ($confirmation !== ''): ?>

    <div class="confirmation-domaine">
        <?= h($confirmation) ?>
    </div>

<?php endif; ?>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>


<?php if (is_array($resultat)): ?>

    <?php if (
        isset($resultat['modifications'])
        && is_array($resultat['modifications'])
    ): ?>

        <div class="carte">

            <h3><?= h(t('smtp_sortant.resultat_operation')) ?></h3>

            <?php if (!$resultat['modifications']): ?>

                <p><?= h(t('smtp_sortant.aucune_modification')) ?></p>

            <?php else: ?>

                <ul>

                    <?php foreach (
                        $resultat['modifications'] as $modification
                    ): ?>

                        <li>
                            <?= h(
                                $libellesModifications[$modification]
                                ?? $modification
                            ) ?>
                        </li>

                    <?php endforeach; ?>

                </ul>

            <?php endif; ?>

            <?php if (
                ($resultat['action'] ?? '') === 'simuler'
            ): ?>

                <p>
                    <strong>
                        <?= h(t('smtp_sortant.simulation_info')) ?>
                    </strong>
                </p>

            <?php endif; ?>

            <?php if (isset($resultat['sauvegarde'])): ?>

                <p>
                    <?= h(t('smtp_sortant.sauvegarde')) ?>
                    <?= h(basename(
                        $resultat['sauvegarde']
                    )) ?>
                </p>

            <?php endif; ?>

            <?php if (isset(
                $resultat['postfix_recharge']
            )): ?>

                <p>
                    <?= h(t('smtp_sortant.rechargement')) ?>

                    <strong>
                        <?= $resultat['postfix_recharge']
                            ? h(t('smtp_sortant.oui'))
                            : h(t('smtp_sortant.non')) ?>
                    </strong>
                </p>

            <?php endif; ?>

        </div>

    <?php endif; ?>


    <?php if (
        isset($resultat['etapes'])
        && is_array($resultat['etapes'])
    ): ?>

        <div class="carte">

            <h3><?= h(t('smtp_sortant.resultat_diagnostic')) ?></h3>

            <table>

                <thead>

                    <tr>
                        <th><?= h(t('smtp_sortant.etape')) ?></th>
                        <th><?= h(t('smtp_sortant.resultat')) ?></th>
                        <th><?= h(t('smtp_sortant.detail')) ?></th>
                    </tr>

                </thead>

                <tbody>

                    <?php foreach (
                        $resultat['etapes'] as $etape
                    ): ?>

                        <tr>

                            <td>
                                <?= h(
                                    $libellesDiagnostic[
                                        $etape['etape']
                                    ]
                                    ?? $etape['etape']
                                ) ?>
                            </td>

                            <td>

                                <?php if ($etape['ok']): ?>

                                    <strong style="color:#198754">
                                        OK
                                    </strong>

                                <?php else: ?>

                                    <strong style="color:#dc3545">
                                        <?= h(t('smtp_sortant.echec')) ?>
                                    </strong>

                                <?php endif; ?>

                            </td>

                            <td>

                                <?= h((string)(
                                    $etape['protocole']
                                    ?? (!$etape['ok'] ? traduireResultatSMTPSortant($etape, true) : (($etape['ignoree'] ?? false) ? t('smtp_sortant.etape_ignoree') : ''))
                                )) ?>

                                <?php if (
                                    isset($etape['code_smtp'])
                                ): ?>

                                    SMTP :
                                    <?= h((string)
                                        $etape['code_smtp']
                                    ) ?>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

            <?php if (
                $resultat['message_accepte'] ?? false
            ): ?>

                <p>
                    <?= h(t('smtp_sortant.message_accepte')) ?>
                </p>

            <?php endif; ?>

        </div>

    <?php endif; ?>

<?php endif; ?>


<?php if ($etat !== null): ?>

    <?php

    $application = $etat['application'];

    // Apres une simulation, conserver les valeurs
    // proposees, sauf le mot de passe.

    $configuration = array_merge(
        $etat,
        $application
    );

    if (
        ($resultat['action'] ?? '') === 'simuler'
        && ($resultat['ok'] ?? false)
        && isset($resultat['configuration'])
    ) {

        $configuration = array_merge(
            $configuration,
            $resultat['configuration']
        );
    }

    ?>

    <div class="carte">

        <h3><?= h(t('smtp_sortant.etat_routage')) ?></h3>

        <p>
            <?= h(t('smtp_sortant.transport')) ?>
            <strong>
                <?= h($etat['transport']) ?>
            </strong>
        </p>

        <p>
            <?= h(t('smtp_sortant.relais')) ?>
            <strong>
                <?= h($etat['relayhost']) ?>
            </strong>
        </p>

        <p>
            <?= h(t('smtp_sortant.routage_sortant')) ?>

            <?php if ($etat['actif']): ?>

                <strong style="color:#198754">
                    <?= h(t('smtp_sortant.configure')) ?>
                </strong>

            <?php else: ?>

                <strong style="color:#dc3545">
                    <?= h(t('smtp_sortant.non_configure')) ?>
                </strong>

            <?php endif; ?>

        </p>

        <p>
            <?= h(t('smtp_sortant.protection')) ?>

            <?php if ($etat['fichiers_securises']): ?>

                <strong style="color:#198754">
                    <?= h(t('smtp_sortant.conforme')) ?>
                </strong>

            <?php else: ?>

                <strong style="color:#dc3545">
                    <?= h(t('smtp_sortant.a_verifier')) ?>
                </strong>

            <?php endif; ?>

        </p>

    </div>


    <div class="carte formulaire-domaine">

        <form method="post"
              action="/smtp_sortant.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <h3><?= h(t('smtp_sortant.parametres_serveur')) ?></h3>

            <p>

                <label for="serveur">
                    <?= h(t('smtp_sortant.serveur')) ?>
                </label>

                <input type="text"
                       id="serveur"
                       name="serveur"
                       maxlength="253"
                       value="<?= h(
                           $configuration['serveur']
                       ) ?>"
                       required>

            </p>

            <p>

                <label for="port">
                    <?= h(t('smtp_sortant.port')) ?>
                </label>

                <input type="number"
                       id="port"
                       name="port"
                       min="1"
                       max="65535"
                       value="<?= h((string)
                           $configuration['port']
                       ) ?>"
                       required>

            </p>

            <p>

                <label for="chiffrement">
                    <?= h(t('smtp_sortant.chiffrement')) ?>
                </label>

                <select id="chiffrement"
                        name="chiffrement">

                    <?php foreach (
                        [
                            'aucun' => t('smtp_sortant.aucun'),
                            'starttls' => 'STARTTLS',
                            'tls' => t('smtp_sortant.tls_implicite')
                        ] as $valeur => $libelle
                    ): ?>

                        <option
                            value="<?= h($valeur) ?>"
                            <?= $configuration['chiffrement']
                                === $valeur
                                ? 'selected'
                                : '' ?>>

                            <?= h($libelle) ?>

                        </option>

                    <?php endforeach; ?>

                </select>

            </p>

            <label class="option-antispam">

                <input type="checkbox"
                       id="authentification"
                       name="authentification"
                       value="1"
                       <?= $configuration['authentification']
                           ? 'checked'
                           : '' ?>>

                <span>
                    <?= h(t('smtp_sortant.auth_requise')) ?>
                </span>

            </label>

            <p>

                <label for="identifiant">
                    <?= h(t('smtp_sortant.identifiant')) ?>
                </label>

                <input type="text"
                       id="identifiant"
                       name="identifiant"
                       maxlength="254"
                       autocomplete="off"
                       value="<?= h(
                           $configuration['identifiant']
                       ) ?>">

            </p>

            <p>

                <label for="mot_de_passe">
                    <?= h(t('smtp_sortant.mot_de_passe')) ?>
                </label>

                <input type="password"
                       id="mot_de_passe"
                       name="mot_de_passe"
                       maxlength="1024"
                       autocomplete="new-password">

            </p>

            <?php if (
                $etat['mot_de_passe_configure']
            ): ?>

                <div class="detail">

                    <?= h(t('smtp_sortant.mot_de_passe_existant')) ?>

                </div>

            <?php endif; ?>


            <h3><?= h(t('smtp_sortant.parametres_notifications')) ?></h3>

            <p>

                <label for="adresse_expediteur">
                    <?= h(t('smtp_sortant.adresse_expediteur')) ?>
                </label>

                <input type="email"
                       id="adresse_expediteur"
                       name="adresse_expediteur"
                       maxlength="254"
                       value="<?= h(
                           $configuration['adresse_expediteur']
                       ) ?>"
                       required>

            </p>

            <p>

                <label for="nom_expediteur">
                    <?= h(t('smtp_sortant.nom_expediteur')) ?>
                </label>

                <input type="text"
                       id="nom_expediteur"
                       name="nom_expediteur"
                       maxlength="128"
                       value="<?= h(
                           $configuration['nom_expediteur']
                       ) ?>"
                       required>

            </p>

            <p>

                <label for="destinataire_notifications">
                    <?= h(t('smtp_sortant.destinataire_notifications')) ?>
                </label>

                <input type="email"
                       id="destinataire_notifications"
                       name="destinataire_notifications"
                       maxlength="254"
                       value="<?= h(
                           $configuration[
                               'destinataire_notifications'
                           ]
                       ) ?>"
                       required>

            </p>

            <div class="avertissement-domaine">

                <strong>
                    <?= h(t('smtp_sortant.modification_systeme')) ?>
                </strong>

                <p>
                    <?= h(t('smtp_sortant.sauvegarde_info')) ?>
                </p>

                <p>
                    <?= h(t('smtp_sortant.restauration_info')) ?>
                </p>

            </div>

            <label class="confirmation-suppression">

                <input type="checkbox"
                       name="confirmation"
                       value="1">

                <?= h(t('smtp_sortant.confirmer_modification')) ?>

            </label>

            <div class="actions-domaines">

                <button type="submit"
                        name="action"
                        value="simuler"
                        class="bouton-domaine">

                    <?= h(t('smtp_sortant.simuler')) ?>

                </button>

                <button type="submit"
                        name="action"
                        value="modifier"
                        class="bouton-domaine">

                    <?= h(t('smtp_sortant.enregistrer')) ?>

                </button>

                <a href="/smtp_sortant.php"
                   class="bouton-annuler">

                    <?= h(t('smtp_sortant.annuler')) ?>

                </a>

            </div>

        </form>

    </div>


    <div class="carte">

        <h3><?= h(t('smtp_sortant.diagnostic_test')) ?></h3>

        <p>

            <?= h(t('smtp_sortant.diagnostic_info')) ?>

        </p>

        <p>

            <?= h(t('smtp_sortant.destinataire_test')) ?>

            <strong>

                <?= h(
                    $application[
                        'destinataire_notifications'
                    ]
                ) ?>

            </strong>

        </p>

        <form method="post"
              action="/smtp_sortant.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <div class="actions-domaines">

                <button type="submit"
                        name="action"
                        value="diagnostiquer"
                        class="bouton-domaine">

                    <?= h(t('smtp_sortant.diagnostiquer')) ?>

                </button>

                <button type="submit"
                        name="action"
                        value="envoyer"
                        class="bouton-domaine">

                    <?= h(t('smtp_sortant.envoyer_test')) ?>

                </button>

            </div>

        </form>

    </div>

<?php endif; ?>
