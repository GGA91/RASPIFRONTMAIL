<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/fetchmail_traduction.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('fetchmail.titre_maintenance');

$actualisationAuto = false;

$erreur = '';
$confirmation = '';
$resultat = '';


// --------------------------------------------------
// Actions de maintenance autorisees
// --------------------------------------------------

$actions = [

    'demarrer' => [

        'titre' => t('fetchmail.start_titre'),

        'description' =>
            t('fetchmail.start_description'),

        'bouton' => t('fetchmail.start_bouton'),

        'sensible' => true
    ],

    'arreter' => [

        'titre' => t('fetchmail.arret_admin'),

        'description' =>
            t('fetchmail.stop_description'),

        'bouton' => t('fetchmail.stop_bouton'),

        'sensible' => true
    ],

    'redemarrer' => [

        'titre' => t('fetchmail.restart_titre'),

        'description' =>
            t('fetchmail.restart_description'),

        'bouton' => t('fetchmail.restart_bouton'),

        'sensible' => true
    ],

    'relever' => [

        'titre' => t('fetchmail.poll_titre'),

        'description' =>
            t('fetchmail.poll_description'),

        'bouton' => t('fetchmail.poll_bouton'),

        'sensible' => false
    ],

    'watchdog' => [

        'titre' => t('fetchmail.watchdog_titre'),

        'description' =>
            t('fetchmail.watchdog_description'),

        'bouton' => t('fetchmail.watchdog_bouton'),

        'sensible' => false
    ]
];


// --------------------------------------------------
// Execution securisee
// --------------------------------------------------

function executerMaintenanceFetchmail(
    string $action
): array {

    $commande =

        '/usr/bin/sudo -n '

        . '/usr/local/sbin/'
        . 'frontmail-maintenance-fetchmail '

        . escapeshellarg($action);

    $sortie = [];

    $codeRetour = 1;

    exec(

        $commande . ' 2>&1',

        $sortie,

        $codeRetour
    );

    return [

        'ok' => $codeRetour === 0,

        'code' => $codeRetour,

        'sortie' => implode("\n", $sortie)
    ];
}


// --------------------------------------------------
// Traitement des demandes POST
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

        $action = $_POST['action'] ?? '';

        if (

            !is_string($action)

            || !isset($actions[$action])

        ) {

            throw new InvalidArgumentException(

                t('fetchmail.maintenance_interdite')
            );
        }

        if (

            $actions[$action]['sensible']

            && ($_POST['confirmation'] ?? '') !== '1'

        ) {

            throw new InvalidArgumentException(

                t('fetchmail.confirmer_operation')
            );
        }

        openlog(

            'frontmail-web',

            LOG_PID,

            LOG_AUTH
        );

        try {

            syslog(

                LOG_INFO,

                sprintf(

                    'Demande maintenance Fetchmail'
                    . ' - utilisateur ID %d'
                    . ' - IP %s'
                    . ' - action %s',

                    (int)$_SESSION['utilisateur_id'],

                    adresseIP(),

                    $action
                )
            );

            ignore_user_abort(true);

            set_time_limit(0);

            $execution =

                executerMaintenanceFetchmail(
                    $action
                );

            $detail = traduireMaintenanceFetchmail($execution['sortie']);
            $resultat = $detail['sortie'];

            if ($execution['ok']) {

                $confirmation = match ($action) {

                    'demarrer' =>
                        $detail['attente']
                            ? t('fetchmail.maint_start_attente')
                            : t('fetchmail.start_ok'),

                    'arreter' =>
                        t('fetchmail.stop_ok'),

                    'redemarrer' =>
                        t('fetchmail.restart_ok'),

                    'relever' =>
                        t('fetchmail.poll_ok'),

                    'watchdog' =>
                        t('fetchmail.watchdog_ok'),

                    default =>
                        t('fetchmail.operation_ok')
                };

                syslog(

                    LOG_INFO,

                    'Maintenance Fetchmail réussie'
                    . ' - action ' . $action
                );

            } else {

                $erreur =

                    t('fetchmail.maintenance_echec');

                syslog(

                    LOG_ERR,

                    'Échec maintenance Fetchmail'
                    . ' - action ' . $action
                    . ' - code '
                    . $execution['code']
                );
            }

        } finally {

            closelog();
        }

    } catch (InvalidArgumentException $e) {

        $erreur = $e->getMessage();

    } catch (Throwable $e) {

        error_log(

            'Maintenance Fetchmail : '

            . $e->getMessage()
        );

        $erreur =

            t('fetchmail.maintenance_erreur');
    }


    // Eviter une nouvelle execution lors d'un F5.

    $_SESSION['maintenance_fetchmail_resultat'] = [

        'erreur' => $erreur,

        'confirmation' => $confirmation,

        'resultat' => $resultat
    ];

    header(

        'Location: /fetchmail_maintenance.php',

        true,

        303
    );

    exit;
}


// --------------------------------------------------
// Recuperation du dernier resultat
// --------------------------------------------------

if (

    isset(
        $_SESSION['maintenance_fetchmail_resultat']
    )

) {

    $message =

        $_SESSION['maintenance_fetchmail_resultat'];

    $erreur = $message['erreur'];

    $confirmation = $message['confirmation'];

    $resultat = $message['resultat'];

    unset(

        $_SESSION[
            'maintenance_fetchmail_resultat'
        ]
    );
}


// --------------------------------------------------
// Affichage
// --------------------------------------------------

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('fetchmail.maintenance')) ?></h2>

<div class="information">

    <?= h(t('fetchmail.maintenance_info')) ?>

</div>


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


<?php if ($resultat !== ''): ?>

    <div class="carte">

        <h3><?= h(t('fetchmail.resultat')) ?></h3>

        <pre class="resultat-maintenance"><?= h($resultat) ?></pre>

    </div>

<?php endif; ?>


<div class="grille grille-maintenance">

    <?php foreach ($actions as $nom => $action): ?>

        <div class="carte carte-maintenance">

            <h3>

                <?= h($action['titre']) ?>

            </h3>

            <p class="description-maintenance">

                <?= h($action['description']) ?>

            </p>

            <form method="post"
                  class="formulaire-maintenance"
                  data-operation-cours="<?= h(t('fetchmail.operation_cours')) ?>"
                  action="/fetchmail_maintenance.php">

                <input type="hidden"
                       name="csrf_token"
                       value="<?= h(jetonCSRF()) ?>">

                <input type="hidden"
                       name="action"
                       value="<?= h($nom) ?>">

                <?php if ($action['sensible']): ?>

                    <label class="confirmation-suppression">

                        <input type="checkbox"
                               name="confirmation"
                               value="1"
                               required>

                        <?= h(t('fetchmail.confirmation_operation')) ?>

                    </label>

                <?php endif; ?>

                <div class="actions-domaines">

                    <button type="submit"
                            class="bouton-domaine">

                        <?= h($action['bouton']) ?>

                    </button>

                </div>

            </form>

        </div>

    <?php endforeach; ?>

</div>


<div class="actions-domaines">

    <a href="/fetchmail.php"
       class="bouton-annuler">

        <?= h(t('fetchmail.retour')) ?>

    </a>

</div>

<script src="/js/fetchmail_maintenance.js"
        defer></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
