<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/antivirus_traduction.php';

exigerAdministrateur();

$titre = t('antivirus.texte_086');

$actualisationAuto = false;

$erreur = '';
$confirmation = '';
$resultat = '';


// --------------------------------------------------
// Actions de maintenance autorisees
// --------------------------------------------------

$actions = [

    'verifier' => [

        'titre' => t('antivirus.texte_087'),

        'description' =>
            t('antivirus.texte_088'),

        'bouton' => t('antivirus.texte_089'),

        'sensible' => false
    ],

    'eicar' => [

        'titre' => t('antivirus.texte_090'),

        'description' =>
            t('antivirus.texte_091'),

        'bouton' => t('antivirus.texte_092'),

        'sensible' => false
    ],

    'actualiser' => [

        'titre' => t('antivirus.texte_093'),

        'description' =>
            t('antivirus.texte_094'),

        'bouton' => t('antivirus.texte_095'),

        'sensible' => true
    ],

    'recharger' => [

        'titre' => t('antivirus.texte_022'),

        'description' =>
            t('antivirus.texte_096'),

        'bouton' => t('antivirus.texte_097'),

        'sensible' => true
    ],

    'redemarrer' => [

        'titre' => t('antivirus.texte_098'),

        'description' =>
            t('antivirus.texte_099'),

        'bouton' => t('antivirus.texte_100'),

        'sensible' => true
    ]
];


// --------------------------------------------------
// Execution securisee
// --------------------------------------------------

function executerMaintenanceAntivirus(
    string $action
): array {

    $commande =

        '/usr/bin/sudo -n '

        . '/usr/local/sbin/'
        . 'frontmail-execution-maintenance '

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

        exit(t('antivirus.texte_075'));
    }

    try {

        $action = $_POST['action'] ?? '';

        if (

            !is_string($action)

            || !isset($actions[$action])

        ) {

            throw new InvalidArgumentException(

                t('antivirus.texte_101')

            );
        }

        if (

            $actions[$action]['sensible']

            && ($_POST['confirmation'] ?? '') !== '1'

        ) {

            throw new InvalidArgumentException(

                t('antivirus.texte_102')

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

                    'Demande maintenance antivirus'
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

                executerMaintenanceAntivirus(
                    $action
                );

            $resultat = traduireSortieAntivirus($execution['sortie']);

            if ($execution['ok']) {

                $confirmation = match ($action) {

                    'verifier' =>
                        t('antivirus.texte_103'),

                    'eicar' =>
                        t('antivirus.texte_104'),

                    'actualiser' =>
                        t('antivirus.texte_105'),

                    'recharger' =>
                        t('antivirus.texte_106'),

                    'redemarrer' =>
                        t('antivirus.texte_107'),

                    default =>
                        t('antivirus.texte_108')
                };

                syslog(

                    LOG_INFO,

                    'Maintenance antivirus réussie'
                    . ' - action ' . $action
                );

            } elseif ($execution['code'] === 2) {

                $erreur =

                    t('antivirus.texte_109');

                syslog(

                    LOG_WARNING,

                    'Résultat maintenance indisponible'
                    . ' - action ' . $action
                );

            } else {

                $erreur =

                    t('antivirus.texte_110');

                syslog(

                    LOG_ERR,

                    'Échec maintenance antivirus'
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

            'Maintenance antivirus : '

            . $e->getMessage()
        );

        $erreur =

            t('antivirus.texte_084');
    }

    // Eviter une nouvelle execution lors d'un F5.

    $_SESSION['maintenance_antivirus_resultat'] = [

        'erreur' => $erreur,

        'confirmation' => $confirmation,

        'resultat' => $resultat
    ];

    header(

        'Location: /antivirus_maintenance.php',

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
        $_SESSION['maintenance_antivirus_resultat']
    )

) {

    $message =

        $_SESSION['maintenance_antivirus_resultat'];

    $erreur = $message['erreur'];

    $confirmation = $message['confirmation'];

    $resultat = $message['resultat'];

    unset(

        $_SESSION[
            'maintenance_antivirus_resultat'
        ]
    );
}


require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('antivirus.texte_189')) ?></h2>

<div class="information">

    <?= h(t('antivirus.texte_190')) ?>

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

        <h3><?= h(t('antivirus.texte_191')) ?></h3>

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
                  data-working="<?= h(t('antivirus.texte_230')) ?>"
                  action="/antivirus_maintenance.php">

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

                        <?= h(t('antivirus.texte_192')) ?>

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

    <a href="/clamav.php"
       class="bouton-annuler">

        <?= h(t('antivirus.texte_188')) ?>

    </a>

</div>

<script src="/js/antivirus_maintenance.js"
        defer></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
