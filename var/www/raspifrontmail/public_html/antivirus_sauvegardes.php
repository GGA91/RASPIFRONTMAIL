<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/antivirus_traduction.php';

exigerAdministrateur();

$titre = t('antivirus.texte_111');
$actualisationAuto = false;

// Activer uniquement apres validation de sudoers
// et des tests de restauration depuis Apache.

$restaurationAutorisee = true;

$erreur = '';
$confirmation = '';
$avertissement = '';

$inventaire = null;
$comparaison = null;
$jetonRestauration = '';

const DUREE_COMPARAISON_ANTIVIRUS = 900;
const MIO_SAUVEGARDE_ANTIVIRUS = 1048576;


// ==================================================
// Parametres administrables
// ==================================================

$champs = [

    'taille_fichier_octets' => [
        'directive' => 'MaxFileSize',
        'libelle' => t('antivirus.texte_112'),
        'diviseur' => MIO_SAUVEGARDE_ANTIVIRUS,
        'unite' => t('antivirus.texte_010')
    ],

    'taille_analyse_octets' => [
        'directive' => 'MaxScanSize',
        'libelle' => t('antivirus.texte_045'),
        'diviseur' => MIO_SAUVEGARDE_ANTIVIRUS,
        'unite' => t('antivirus.texte_010')
    ],

    'threads' => [
        'directive' => 'MaxThreads',
        'libelle' => t('antivirus.texte_048'),
        'diviseur' => 1,
        'unite' => ''
    ],

    'recursion' => [
        'directive' => 'MaxRecursion',
        'libelle' => t('antivirus.texte_049'),
        'diviseur' => 1,
        'unite' => ''
    ],

    'fichiers' => [
        'directive' => 'MaxFiles',
        'libelle' => t('antivirus.texte_050'),
        'diviseur' => 1,
        'unite' => ''
    ],

    'temps_analyse_ms' => [
        'directive' => 'MaxScanTime',
        'libelle' => t('antivirus.texte_051'),
        'diviseur' => 1000,
        'unite' => ' s'
    ]
];


// ==================================================
// Validation des identifiants
// ==================================================

function identifiantSauvegardeValide(
    mixed $identifiant
): bool {

    return is_string($identifiant)

        && preg_match(
            '/^[0-9]{8}-[0-9]{6}-[a-z0-9_]{8}$/D',
            $identifiant
        ) === 1;
}


function empreinteSauvegardeValide(
    mixed $empreinte
): bool {

    return is_string($empreinte)

        && preg_match(
            '/^[a-f0-9]{64}$/D',
            $empreinte
        ) === 1;
}


// ==================================================
// Execution du gestionnaire Python
// ==================================================

function executerSauvegardesAntivirus(
    array $arguments
): array {

    $action = $arguments[0] ?? '';

    $autorise = match ($action) {

        'lister' =>
            count($arguments) === 1,

        'comparer' =>
            count($arguments) === 2
            && identifiantSauvegardeValide(
                $arguments[1]
            ),

        'restaurer' =>
            count($arguments) === 3
            && identifiantSauvegardeValide(
                $arguments[1]
            )
            && empreinteSauvegardeValide(
                $arguments[2]
            ),

        default => false
    };

    if (!$autorise) {

        throw new InvalidArgumentException(
            t('antivirus.texte_113')
        );
    }

    $commande = '/usr/bin/sudo -n '

        . escapeshellarg(
            '/usr/local/sbin/frontmail-sauvegardes-antivirus'
        );

    foreach ($arguments as $argument) {

        $commande .= ' '
            . escapeshellarg((string)$argument);
    }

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


// ==================================================
// Lecture JSON
// ==================================================

function lireJSONSauvegardesAntivirus(
    array $arguments
): array {

    $resultat = executerSauvegardesAntivirus(
        $arguments
    );

    if (!$resultat['ok']) {

        error_log(
            'Sauvegardes antivirus : '
            . $resultat['sortie']
        );

        throw new RuntimeException(
            t('antivirus.texte_114')
        );
    }

    $donnees = json_decode(

        $resultat['sortie'],

        true,

        512,

        JSON_THROW_ON_ERROR
    );

    if (!is_array($donnees)) {

        throw new RuntimeException(
            t('antivirus.texte_115')
        );
    }

    return $donnees;
}


// ==================================================
// Validation des parametres JSON
// ==================================================

function validerParametresSauvegarde(
    mixed $parametres
): void {

    $cles = [

        'taille_fichier_octets',

        'taille_analyse_octets',

        'threads',

        'recursion',

        'fichiers',

        'temps_analyse_ms'
    ];

    if (!is_array($parametres)) {

        throw new RuntimeException(
            t('antivirus.texte_116')
        );
    }

    foreach ($cles as $cle) {

        if (

            !isset($parametres[$cle])

            || !is_int($parametres[$cle])

            || $parametres[$cle] < 0

        ) {

            throw new RuntimeException(
                t('antivirus.texte_117')
            );
        }
    }
}


// ==================================================
// Lecture de l'inventaire
// ==================================================

function lireInventaireSauvegardes(): array
{

    $donnees = lireJSONSauvegardesAntivirus(
        ['lister']
    );

    validerParametresSauvegarde(
        $donnees['configuration_actuelle'] ?? null
    );

    if (

        !isset(
            $donnees['nombre_sauvegardes'],
            $donnees['sauvegardes']
        )

        || !is_int($donnees['nombre_sauvegardes'])

        || !is_array($donnees['sauvegardes'])

        || $donnees['nombre_sauvegardes']
            !== count($donnees['sauvegardes'])

        || !empreinteSauvegardeValide(
            $donnees['empreinte_actuelle'] ?? null
        )

    ) {

        throw new RuntimeException(
            t('antivirus.texte_118')
        );
    }

    foreach ($donnees['sauvegardes'] as $sauvegarde) {

        if (

            !is_array($sauvegarde)

            || !identifiantSauvegardeValide(
                $sauvegarde['identifiant'] ?? null
            )

            || !is_bool($sauvegarde['valide'] ?? null)

        ) {

            throw new RuntimeException(
                t('antivirus.texte_119')
            );
        }

        if ($sauvegarde['valide']) {

            validerParametresSauvegarde(
                $sauvegarde['parametres'] ?? null
            );

            if (

                !is_bool($sauvegarde['identique'] ?? null)

                || !is_string(
                    $sauvegarde['date_creation'] ?? null
                )

                || !is_int(
                    $sauvegarde['taille_octets'] ?? null
                )

            ) {

                throw new RuntimeException(
                    t('antivirus.texte_120')
                );
            }
        }
    }

    return $donnees;
}


// ==================================================
// Comparaison d'une sauvegarde
// ==================================================

function lireComparaisonSauvegarde(
    string $identifiant
): array {

    $donnees = lireJSONSauvegardesAntivirus([

        'comparer',

        $identifiant
    ]);

    validerParametresSauvegarde(
        $donnees['configuration_actuelle'] ?? null
    );

    validerParametresSauvegarde(
        $donnees['configuration_sauvegardee'] ?? null
    );

    if (

        ($donnees['identifiant'] ?? null)
            !== $identifiant

        || !empreinteSauvegardeValide(
            $donnees['empreinte_actuelle'] ?? null
        )

        || !is_bool($donnees['identique'] ?? null)

        || !is_array($donnees['differences'] ?? null)

        || !is_string($donnees['date_creation'] ?? null)

    ) {

        throw new RuntimeException(
            t('antivirus.texte_121')
        );
    }

    return $donnees;
}


// ==================================================
// Affichage des valeurs
// ==================================================

function valeurSauvegardeAntivirus(
    int $valeur,
    array $champ
): string {

    $diviseur = $champ['diviseur'];

    if ($valeur % $diviseur === 0) {

        return nombre(
            intdiv($valeur, $diviseur)
        ) . $champ['unite'];
    }

    return nombre($valeur / $diviseur, 3) . $champ['unite'];
}


// ==================================================
// Date des sauvegardes
//
// Les dates proviennent du nom des repertoires.
// Elles sont exprimees dans le fuseau local du producteur.
// Ce fuseau source est independant du fuseau de presentation.
// Conversion en UTC avant appel a dateLocale().
// ==================================================

function dateSauvegardeAntivirus(
    string $date
): string {

    $configuration = configurationApplication();
    $identifiant = $configuration['fuseau_horaire_sauvegardes'] ?? null;

    if (!is_string($identifiant) || trim($identifiant) === '') {
        throw new RuntimeException(
            'Fuseau horaire des sauvegardes non configure.'
        );
    }

    $objet = DateTimeImmutable::createFromFormat(

        '!Y-m-d H:i:s',

        $date,

        new DateTimeZone(trim($identifiant))
    );

    if (

        $objet === false

        || $objet->format('Y-m-d H:i:s') !== $date

    ) {

        return $date;
    }

    return dateLocale($objet->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
}


// ==================================================
// Gestion des comparaisons en session
// ==================================================

if (

    !isset($_SESSION['antivirus_comparaisons'])

    || !is_array($_SESSION['antivirus_comparaisons'])

) {

    $_SESSION['antivirus_comparaisons'] = [];
}

foreach (

    $_SESSION['antivirus_comparaisons']

    as $jeton => $entree

) {

    if (

        !is_array($entree)

        || ($entree['expiration'] ?? 0) <= time()

    ) {

        unset(
            $_SESSION['antivirus_comparaisons'][$jeton]
        );
    }
}


// ==================================================
// Traitement de la restauration
// ==================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!$restaurationAutorisee) {

        http_response_code(403);

        exit(
            t('antivirus.texte_122')
        );
    }

    if (

        !is_string($_POST['csrf_token'] ?? null)

        || !verifierCSRF($_POST['csrf_token'])

    ) {

        http_response_code(403);

        exit(t('antivirus.texte_075'));
    }

    try {

        if (($_POST['action'] ?? '') !== 'restaurer') {

            throw new InvalidArgumentException(
                t('antivirus.texte_123')
            );
        }

        if (($_POST['confirmation'] ?? '') !== '1') {

            throw new InvalidArgumentException(
                t('antivirus.texte_124')
            );
        }

        $jeton = $_POST['jeton_restauration'] ?? null;

        if (!empreinteSauvegardeValide($jeton)) {

            throw new InvalidArgumentException(
                t('antivirus.texte_125')
            );
        }

        $entree =

            $_SESSION['antivirus_comparaisons'][$jeton]

            ?? null;

        // Jeton a usage unique.

        unset(
            $_SESSION['antivirus_comparaisons'][$jeton]
        );

        if (

            !is_array($entree)

            || ($entree['expiration'] ?? 0) <= time()

            || ($entree['utilisateur_id'] ?? 0)
                !== (int)$_SESSION['utilisateur_id']

            || !identifiantSauvegardeValide(
                $entree['identifiant'] ?? null
            )

            || !empreinteSauvegardeValide(
                $entree['empreinte'] ?? null
            )

        ) {

            throw new InvalidArgumentException(

                t('antivirus.texte_126')
            );
        }

        $identifiant = $entree['identifiant'];

        $empreinte = $entree['empreinte'];

        openlog(
            'frontmail-web',
            LOG_PID,
            LOG_AUTH
        );

        try {

            syslog(

                LOG_INFO,

                sprintf(

                    'Demande restauration antivirus'

                    . ' - utilisateur ID %d - IP %s'

                    . ' - sauvegarde %s'

                    . ' - empreinte %s',

                    (int)$_SESSION['utilisateur_id'],

                    adresseIP(),

                    $identifiant,

                    $empreinte
                )
            );

            ignore_user_abort(true);

            set_time_limit(0);

            $resultat = executerSauvegardesAntivirus([

                'restaurer',

                $identifiant,

                $empreinte
            ]);

            if ($resultat['ok']) {

                if (codeAntivirusPresent($resultat['sortie'], 'aucun_changement')) {

                    $confirmation =

                        t('antivirus.texte_127');

                } else {

                    $confirmation =

                        t('antivirus.texte_128');
                }

                syslog(

                    LOG_INFO,

                    'Restauration antivirus réussie : '

                    . $identifiant
                );

            } elseif ($resultat['code'] === 2) {

                $avertissement =

                    t('antivirus.texte_129');

                syslog(

                    LOG_WARNING,

                    'Résultat détaillé indisponible : '

                    . $identifiant
                );

            } elseif (codeAntivirusPresent($resultat['sortie'], 'comparaison_obsolete')) {

                $avertissement =

                    t('antivirus.texte_130');

                syslog(

                    LOG_WARNING,

                    'Restauration antivirus refusée : '

                    . 'comparaison obsolète - '

                    . $identifiant
                );

            } elseif (codeAntivirusPresent($resultat['sortie'], 'restauration_non_confirmee')) {

                $erreur =

                    t('antivirus.texte_081');

            } elseif (codeAntivirusPresent($resultat['sortie'], 'restauration_ok')) {

                $erreur =

                    t('antivirus.texte_131');

            } else {

                $erreur =

                    traduireErreurAntivirus($resultat['sortie'], 'texte_132');
            }

            if ($erreur !== '') {

                syslog(

                    LOG_ERR,

                    'Echec restauration antivirus : '

                    . $resultat['sortie']
                );
            }

        } finally {

            closelog();
        }

    } catch (InvalidArgumentException $e) {

        $erreur = $e->getMessage();

    } catch (Throwable $e) {

        error_log(

            'Restauration antivirus : '

            . $e->getMessage()
        );

        $erreur =

            t('antivirus.texte_084');
    }

    // Post / Redirect / Get

    $_SESSION['antivirus_sauvegardes_resultat'] = [

        'confirmation' => $confirmation,

        'avertissement' => $avertissement,

        'erreur' => $erreur
    ];

    header(

        'Location: /antivirus_sauvegardes.php',

        true,

        303
    );

    exit;
}


// ==================================================
// Recuperation du resultat precedent
// ==================================================

if (

    isset(
        $_SESSION['antivirus_sauvegardes_resultat']
    )

) {

    $resultat =

        $_SESSION['antivirus_sauvegardes_resultat'];

    $confirmation = $resultat['confirmation'] ?? '';

    $avertissement = $resultat['avertissement'] ?? '';

    $erreur = $resultat['erreur'] ?? '';

    unset(

        $_SESSION['antivirus_sauvegardes_resultat']
    );
}


// ==================================================
// Lecture de l'inventaire
// ==================================================

try {

    $inventaire = lireInventaireSauvegardes();

} catch (Throwable $e) {

    error_log(

        'Inventaire antivirus : '

        . $e->getMessage()
    );

    $erreur .= ($erreur !== '' ? ' ' : '')

        . t('antivirus.texte_133');
}


// ==================================================
// Lecture de la sauvegarde selectionnee
// ==================================================

if (isset($_GET['comparer'])) {

    try {

        $identifiant = $_GET['comparer'];

        if (!identifiantSauvegardeValide($identifiant)) {

            throw new InvalidArgumentException(
                t('antivirus.texte_134')
            );
        }

        $comparaison = lireComparaisonSauvegarde(
            $identifiant
        );

        if (

            $restaurationAutorisee

            && !$comparaison['identique']

        ) {

            // Limiter les comparaisons ouvertes
            // simultanement dans une meme session.

            while (

                count(
                    $_SESSION['antivirus_comparaisons']
                ) >= 20

            ) {

                $ancien = array_key_first(

                    $_SESSION['antivirus_comparaisons']
                );

                unset(

                    $_SESSION['antivirus_comparaisons'][
                        $ancien
                    ]
                );
            }

            $jetonRestauration = bin2hex(
                random_bytes(32)
            );

            $_SESSION['antivirus_comparaisons'][
                $jetonRestauration
            ] = [

                'identifiant' => $identifiant,

                'empreinte' =>
                    $comparaison['empreinte_actuelle'],

                'utilisateur_id' =>
                    (int)$_SESSION['utilisateur_id'],

                'expiration' =>
                    time() + DUREE_COMPARAISON_ANTIVIRUS
            ];
        }

    } catch (InvalidArgumentException $e) {

        $erreur .= ($erreur !== '' ? ' ' : '')

            . $e->getMessage();

    } catch (Throwable $e) {

        error_log(

            'Comparaison antivirus : '

            . $e->getMessage()
        );

        $erreur .= ($erreur !== '' ? ' ' : '')

            . t('antivirus.texte_135');
    }
}


// ==================================================
// Calcul des indicateurs
// ==================================================

$total = 0;
$identiques = 0;
$differentes = 0;
$invalides = 0;

if ($inventaire !== null) {

    $total = $inventaire['nombre_sauvegardes'];

    foreach ($inventaire['sauvegardes'] as $sauvegarde) {

        if (!$sauvegarde['valide']) {

            $invalides++;

        } elseif ($sauvegarde['identique']) {

            $identiques++;

        } else {

            $differentes++;
        }
    }
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('antivirus.texte_193')) ?></h2>

<?php if ($confirmation !== ''): ?>

    <div class="confirmation-domaine">
        <?= h($confirmation) ?>
    </div>

<?php endif; ?>

<?php if ($avertissement !== ''): ?>

    <div class="information">
        <?= h($avertissement) ?>
    </div>

<?php endif; ?>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>


<?php if (!$restaurationAutorisee): ?>

    <div class="information">

        <?= h(t('antivirus.texte_194')) ?>

    </div>

<?php endif; ?>


<?php if ($inventaire !== null): ?>

    <div class="grille grille-antispam">

        <?php

        $indicateurs = [

            [
                t('antivirus.texte_136'),
                $total,
                ''
            ],

            [
                t('antivirus.texte_137'),
                $identiques,
                'vert'
            ],

            [
                t('antivirus.texte_138'),
                $differentes,
                'orange'
            ],

            [
                t('antivirus.texte_139'),
                $invalides,
                $invalides > 0 ? 'rouge' : 'vert'
            ]
        ];

        ?>

        <?php foreach (
            $indicateurs as [$libelle, $valeur, $classe]
        ): ?>

            <div class="carte">

                <div class="libelle">
                    <?= h($libelle) ?>
                </div>

                <div class="valeur <?= h($classe) ?>">

                    <?= nombre($valeur) ?>

                </div>

            </div>

        <?php endforeach; ?>

    </div>


    <h2><?= h(t('antivirus.texte_195')) ?></h2>

    <div class="carte">

        <div class="actions-domaines">

            <a href="/antivirus_sauvegardes.php"
               class="bouton-domaine">

                <?= h(t('antivirus.texte_160')) ?>

            </a>

            <a href="/clamav.php"
               class="bouton-annuler">

                <?= h(t('antivirus.texte_188')) ?>

            </a>

        </div>

        <div style="overflow-x:auto">

            <table class="table-antispam">

                <thead>

                    <tr>

                        <th><?= h(t('antivirus.texte_196')) ?></th>

                        <th><?= h(t('antivirus.texte_197')) ?></th>

                        <th><?= h(t('antivirus.texte_045')) ?></th>

                        <th><?= h(t('antivirus.texte_198')) ?></th>

                        <th><?= h(t('antivirus.texte_199')) ?></th>

                        <th><?= h(t('antivirus.texte_200')) ?></th>

                    </tr>

                </thead>

                <tbody>

                    <?php foreach (
                        $inventaire['sauvegardes']
                        as $sauvegarde
                    ): ?>

                        <?php

                        $identifiant =
                            $sauvegarde['identifiant'];

                        $valide =
                            $sauvegarde['valide'];

                        $identique =

                            $valide

                            && $sauvegarde['identique'];

                        $selectionnee =

                            $comparaison !== null

                            && $comparaison['identifiant']
                                === $identifiant;

                        ?>

                        <tr>

                            <td>

                                <?= isset(
                                    $sauvegarde['date_creation']
                                )

                                    ? h(dateSauvegardeAntivirus(
                                        $sauvegarde['date_creation']
                                    ))

                                    : '—' ?>

                            </td>

                            <td>

                                <small>
                                    <?= h($identifiant) ?>
                                </small>

                            </td>

                            <td>

                                <?= $valide

                                    ? h(
                                        valeurSauvegardeAntivirus(

                                            $sauvegarde['parametres'][
                                                'taille_analyse_octets'
                                            ],

                                            $champs[
                                                'taille_analyse_octets'
                                            ]
                                        )
                                    )

                                    : '—' ?>

                            </td>

                            <td>

                                <?= $valide

                                    ? h(tailleOctets(
                                        $sauvegarde['taille_octets']
                                    ))

                                    : '—' ?>

                            </td>

                            <td>

                                <?php if (!$valide): ?>

                                    <strong class="rouge">
                                        <?= h(t('antivirus.texte_201')) ?>
                                    </strong>

                                <?php elseif ($identique): ?>

                                    <strong class="vert">
                                        <?= h(t('antivirus.texte_143')) ?>
                                    </strong>

                                <?php else: ?>

                                    <strong class="orange">
                                        <?= h(t('antivirus.texte_202')) ?>
                                    </strong>

                                <?php endif; ?>

                            </td>

                            <td>

                                <?php if ($valide): ?>

                                    <a class="bouton-domaine"
                                       href="/antivirus_sauvegardes.php?comparer=<?= h(rawurlencode(
                                           $identifiant
                                       )) ?>#comparaison-antivirus">

                                        <?= $selectionnee

                                            ? t('antivirus.texte_140')

                                            : t('antivirus.texte_141') ?>

                                    </a>

                                <?php else: ?>

                                    <span class="detail">
                                        <?= h(t('antivirus.texte_002')) ?>
                                    </span>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    <?php if (
                        empty($inventaire['sauvegardes'])
                    ): ?>

                        <tr>

                            <td colspan="6">

                                <?= h(t('antivirus.texte_203')) ?>

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

<?php endif; ?>


<?php if ($comparaison !== null): ?>

    <h2 id="comparaison-antivirus">

        <?= h(t('antivirus.texte_204')) ?>

    </h2>

    <div class="carte">

        <h3>

            <?= h(t('antivirus.texte_205')) ?>

            <?= h(dateSauvegardeAntivirus(
                $comparaison['date_creation']
            )) ?>

        </h3>

        <div class="detail">

            <?= h(t('antivirus.texte_206')) ?>

            <?= h($comparaison['identifiant']) ?>

        </div>

        <?php if ($comparaison['identique']): ?>

            <div class="confirmation-domaine">

                <?= h(t('antivirus.texte_207')) ?>

            </div>

        <?php else: ?>

            <div class="information">

                <?= h(t('antivirus.texte_208')) ?>

                <strong>

                    <?= nombre(count(
                        $comparaison['differences']
                    )) ?>

                </strong>

            </div>

        <?php endif; ?>

        <div style="overflow-x:auto">

            <table class="table-antispam">

                <thead>

                    <tr>

                        <th><?= h(t('antivirus.texte_209')) ?></th>

                        <th><?= h(t('antivirus.texte_210')) ?></th>

                        <th><?= h(t('antivirus.texte_211')) ?></th>

                        <th><?= h(t('antivirus.texte_199')) ?></th>

                    </tr>

                </thead>

                <tbody>

                    <?php foreach (
                        $champs as $cle => $champ
                    ): ?>

                        <?php

                        $actuel =

                            $comparaison[
                                'configuration_actuelle'
                            ][$cle];

                        $sauvegarde =

                            $comparaison[
                                'configuration_sauvegardee'
                            ][$cle];

                        $different =

                            $actuel !== $sauvegarde;

                        ?>

                        <tr>

                            <td>

                                <strong>

                                    <?= h($champ['libelle']) ?>

                                </strong>

                                <div class="detail">

                                    <?= h($champ['directive']) ?>

                                </div>

                            </td>

                            <td>

                                <?= h(
                                    valeurSauvegardeAntivirus(
                                        $actuel,
                                        $champ
                                    )
                                ) ?>

                            </td>

                            <td>

                                <strong class="<?= $different

                                    ? 'orange'

                                    : '' ?>">

                                    <?= h(
                                        valeurSauvegardeAntivirus(
                                            $sauvegarde,
                                            $champ
                                        )
                                    ) ?>

                                </strong>

                            </td>

                            <td>

                                <strong class="<?= $different

                                    ? 'orange'

                                    : 'vert' ?>">

                                    <?= $different

                                        ? t('antivirus.texte_142')

                                        : t('antivirus.texte_143') ?>

                                </strong>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                </tbody>

            </table>

        </div>

        <details class="details-antispam">

            <summary>

                <?= h(t('antivirus.texte_212')) ?>

            </summary>

            <pre class="entetes-postfix"><?=
                h($comparaison['empreinte_actuelle'])
            ?></pre>

        </details>

    </div>


    <?php if (

        !$comparaison['identique']

        && $restaurationAutorisee

        && $jetonRestauration !== ''

    ): ?>

        <div class="carte formulaire-domaine">

            <h3><?= h(t('antivirus.texte_213')) ?></h3>

            <form method="post"

                  action="/antivirus_sauvegardes.php"

                  id="formulaire-restauration-antivirus"
                  data-restoring="<?= h(t('antivirus.texte_232')) ?>"
                  data-expired="<?= h(t('antivirus.texte_231')) ?>">

                <input type="hidden"

                       name="csrf_token"

                       value="<?= h(jetonCSRF()) ?>">

                <input type="hidden"

                       name="action"

                       value="restaurer">

                <input type="hidden"

                       name="jeton_restauration"

                       value="<?= h($jetonRestauration) ?>">


                <div class="avertissement-domaine">

                    <strong>

                        <?= h(t('antivirus.texte_214')) ?>

                    </strong>

                    <p>

                        <?= h(t('antivirus.texte_215')) ?>

                    </p>

                    <p>

                        <?= h(t('antivirus.texte_216')) ?>

                    </p>

                    <p>

                        <?= h(t('antivirus.texte_217')) ?>

                    </p>

                    <p>

                        <?= h(t('antivirus.texte_218')) ?>

                    </p>

                    <p>

                        <?= h(t('antivirus.texte_219')) ?>

                    </p>

                </div>

                <label class="confirmation-suppression">

                    <input type="checkbox"

                           name="confirmation"

                           id="confirmation-restauration-antivirus"

                           value="1"

                           required>

                    <?= h(t('antivirus.texte_220')) ?>

                </label>

                <div class="actions-domaines">

                    <button type="submit"

                            id="restaurer-antivirus"

                            class="bouton-domaine">

                        <?= h(t('antivirus.texte_213')) ?>

                    </button>

                    <a href="/antivirus_sauvegardes.php"

                       class="bouton-annuler">

                        <?= h(t('antivirus.texte_221')) ?>

                    </a>

                </div>

            </form>

        </div>

        <script

            src="/js/antivirus_sauvegardes.js"

            defer>

        </script>

    <?php endif; ?>

<?php endif; ?>


<div class="information">

    <?= h(t('antivirus.texte_222')) ?>

</div>

<div class="actions-domaines">

    <a href="/clamav.php"

       class="bouton-annuler">

        <?= h(t('antivirus.texte_188')) ?>

    </a>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
