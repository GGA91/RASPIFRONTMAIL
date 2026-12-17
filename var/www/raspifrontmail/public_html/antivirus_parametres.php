<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/antivirus_traduction.php';

exigerAdministrateur();

$titre = t('antivirus.texte_060');
$actualisationAuto = false;

// Activer uniquement apres validation finale du script
// et des autorisations sudoers.

$modificationAutorisee = true;

$erreur = '';
$confirmation = '';
$parametres = null;

const MIO_ANTIVIRUS = 1048576;

// --------------------------------------------------
// Definition des parametres administrables
// --------------------------------------------------

$champs = [

    'taille_fichier' => [
        'libelle' => t('antivirus.texte_061'),
        'min' => 110,
        'max' => 250,
        'source' => 'taille_fichier_octets',
        'diviseur' => MIO_ANTIVIRUS,
        'description' =>
            t('antivirus.texte_062')
    ],

    'taille_analyse' => [
        'libelle' => t('antivirus.texte_063'),
        'min' => 110,
        'max' => 800,
        'source' => 'taille_analyse_octets',
        'diviseur' => MIO_ANTIVIRUS,
        'description' =>
            t('antivirus.texte_064')
    ],

    'threads' => [
        'libelle' => t('antivirus.texte_048'),
        'min' => 1,
        'max' => 8,
        'source' => 'threads',
        'diviseur' => 1,
        'description' =>
            t('antivirus.texte_065')
    ],

    'recursion' => [
        'libelle' => t('antivirus.texte_066'),
        'min' => 10,
        'max' => 30,
        'source' => 'recursion',
        'diviseur' => 1,
        'description' =>
            t('antivirus.texte_067')
    ],

    'fichiers' => [
        'libelle' => t('antivirus.texte_050'),
        'min' => 1000,
        'max' => 20000,
        'source' => 'fichiers',
        'diviseur' => 1,
        'description' =>
            t('antivirus.texte_068')
    ],

    'temps_analyse' => [
        'libelle' => t('antivirus.texte_069'),
        'min' => 30,
        'max' => 180,
        'source' => 'temps_analyse_ms',
        'diviseur' => 1000,
        'description' =>
            t('antivirus.texte_070')
    ]
];

// --------------------------------------------------
// Execution du script d'administration
// --------------------------------------------------

function executerAntivirus(array $arguments): array
{
    $action = $arguments[0] ?? '';

    $script = match ($action) {

        'consulter' =>
            '/usr/local/sbin/frontmail-parametres-antivirus',

        'modifier' =>
            '/usr/local/sbin/frontmail-execution-antivirus',

        default =>
            throw new InvalidArgumentException(
                t('antivirus.texte_071')
            )
    };

    $commande = '/usr/bin/sudo -n '
        . escapeshellarg($script);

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

// --------------------------------------------------
// Lecture des parametres
// --------------------------------------------------

function lireParametresAntivirus(): array
{
    $resultat = executerAntivirus(['consulter']);

    if (!$resultat['ok']) {

        throw new RuntimeException(
            t('antivirus.texte_072')
        );
    }

    $parametres = json_decode(
        $resultat['sortie'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($parametres)
        || !isset(
            $parametres['taille_fichier_octets'],
            $parametres['taille_analyse_octets'],
            $parametres['threads'],
            $parametres['recursion'],
            $parametres['fichiers'],
            $parametres['temps_analyse_ms'],
            $parametres['taille_flux_octets'],
            $parametres['permissions_socket']
        )
    ) {

        throw new RuntimeException(
            t('antivirus.texte_073')
        );
    }

    return $parametres;
}

// --------------------------------------------------
// Validation d'un entier
// --------------------------------------------------

function entierAntivirus(
    mixed $valeur,
    int $minimum,
    int $maximum,
    string $libelle
): int {

    if (
        !is_string($valeur)
        || !preg_match('/^[0-9]{1,6}$/D', $valeur)
        || (int)$valeur < $minimum
        || (int)$valeur > $maximum
    ) {

        throw new InvalidArgumentException(
            t('antivirus.texte_223', ['libelle' => $libelle, 'min' => nombre($minimum), 'max' => nombre($maximum)])
        );
    }

    return (int)$valeur;
}

// --------------------------------------------------
// Traitement du formulaire
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!$modificationAutorisee) {

        http_response_code(403);

        exit(
            t('antivirus.texte_074')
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

        if (($_POST['confirmation'] ?? '') !== '1') {

            throw new InvalidArgumentException(
                t('antivirus.texte_076')
            );
        }

        $valeurs = [];

        foreach ($champs as $nom => $champ) {

            $valeurs[$nom] = entierAntivirus(
                $_POST[$nom] ?? null,
                $champ['min'],
                $champ['max'],
                $champ['libelle']
            );
        }

        if (
            $valeurs['taille_analyse']
            < $valeurs['taille_fichier']
        ) {

            throw new InvalidArgumentException(
                t('antivirus.texte_077')
            );
        }

        $actuels = lireParametresAntivirus();

        if (
            $valeurs['taille_fichier'] * MIO_ANTIVIRUS
            < (int)$actuels['taille_flux_octets']
        ) {

            throw new InvalidArgumentException(
                t('antivirus.texte_078')
            );
        }

        // Journalisation de la demande

        openlog(
            'frontmail-web',
            LOG_PID,
            LOG_AUTH
        );

        try {

            syslog(
                LOG_INFO,
                sprintf(
                    'Demande modification antivirus'
                    . ' - utilisateur ID %d - IP %s'
                    . ' - fichier=%d Mio analyse=%d Mio'
                    . ' threads=%d recursion=%d'
                    . ' fichiers=%d temps=%d s',

                    (int)$_SESSION['utilisateur_id'],
                    adresseIP(),

                    $valeurs['taille_fichier'],
                    $valeurs['taille_analyse'],
                    $valeurs['threads'],
                    $valeurs['recursion'],
                    $valeurs['fichiers'],
                    $valeurs['temps_analyse']
                )
            );

            ignore_user_abort(true);
            set_time_limit(0);

            $resultat = executerAntivirus([

                'modifier',

                $valeurs['taille_fichier'],
                $valeurs['taille_analyse'],
                $valeurs['threads'],
                $valeurs['recursion'],
                $valeurs['fichiers'],
                $valeurs['temps_analyse']
            ]);

            if ($resultat['ok']) {

                if (codeAntivirusPresent($resultat['sortie'], 'aucun_changement')) {

                    $confirmation =
                        t('antivirus.texte_079');

                } else {

                    $confirmation =
                        t('antivirus.texte_080');
                }

                syslog(
                    LOG_INFO,
                    'Modification antivirus : '
                    . $resultat['sortie']
                );

            } elseif ($resultat['code'] === 2) {
                $erreur = t('antivirus.texte_129');
            } else {

                syslog(
                    LOG_ERR,
                    'Echec modification antivirus : '
                    . $resultat['sortie']
                );

                if (codeAntivirusPresent($resultat['sortie'], 'restauration_non_confirmee')) {

                    $erreur =
                        t('antivirus.texte_081');

                } elseif (codeAntivirusPresent($resultat['sortie'], 'restauration_ok')) {

                    $erreur =
                        t('antivirus.texte_082');

                } else {

                    $erreur =
                        traduireErreurAntivirus($resultat['sortie'], 'texte_083');
                }
            }

        } finally {

            closelog();
        }

    } catch (InvalidArgumentException $e) {

        $erreur = $e->getMessage();

    } catch (Throwable $e) {

        error_log(
            'Paramètres antivirus : '
            . $e->getMessage()
        );

        $erreur =
            t('antivirus.texte_084');
    }

    // Eviter une nouvelle soumission lors d'un F5

    $_SESSION['antivirus_resultat'] = [
        'confirmation' => $confirmation,
        'erreur' => $erreur
    ];

    header(
        'Location: /antivirus_parametres.php',
        true,
        303
    );

    exit;
}

// --------------------------------------------------
// Recuperation du resultat precedent
// --------------------------------------------------

if (isset($_SESSION['antivirus_resultat'])) {

    $confirmation =
        $_SESSION['antivirus_resultat']['confirmation'];

    $erreur =
        $_SESSION['antivirus_resultat']['erreur'];

    unset($_SESSION['antivirus_resultat']);
}

// --------------------------------------------------
// Lecture de la configuration
// --------------------------------------------------

try {

    $parametres = lireParametresAntivirus();

} catch (Throwable $e) {

    error_log($e->getMessage());

    $erreur .= ($erreur !== '' ? ' ' : '')
        . t('antivirus.texte_085');
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('antivirus.texte_176')) ?></h2>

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

<?php if (!$modificationAutorisee): ?>

    <div class="information">

        <?= h(t('antivirus.texte_177')) ?>

    </div>

<?php endif; ?>

<?php if ($parametres !== null): ?>

    <div class="carte formulaire-domaine">

        <form method="post"
              id="formulaire-antivirus"
                  data-saving="<?= h(t('antivirus.texte_229')) ?>"
                  data-ok="<?= h(t('antivirus.texte_228')) ?>"
                  data-size="<?= h(t('antivirus.texte_227')) ?>"
                  data-range="<?= h(t('antivirus.texte_226')) ?>"
                  data-missing="<?= h(t('antivirus.texte_225')) ?>"
              action="/antivirus_parametres.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <h3><?= h(t('antivirus.texte_178')) ?></h3>

            <div class="parametres-antispam">

                <?php foreach (
                    $champs as $nom => $champ
                ): ?>

                    <div>

                        <label for="<?= h($nom) ?>">

                            <?= h($champ['libelle']) ?>

                        </label>

                        <input type="number"
                               id="<?= h($nom) ?>"
                               name="<?= h($nom) ?>"
                               min="<?= $champ['min'] ?>"
                               max="<?= $champ['max'] ?>"
                               step="1"
                               value="<?= h((string)(
                                   $parametres[$champ['source']]
                                   / $champ['diviseur']
                               )) ?>"
                               <?= !$modificationAutorisee
                                   ? 'readonly'
                                   : '' ?>
                               required>

                        <div class="detail">

                            <?= h($champ['description']) ?>

                            <br>

                            <?= h(t('antivirus.texte_224', ['min' => nombre($champ['min']), 'max' => nombre($champ['max'])])) ?>

                        </div>

                    </div>

                <?php endforeach; ?>

            </div>

            <h3><?= h(t('antivirus.texte_179')) ?></h3>

            <div class="grille">

                <div class="carte">

                    <div class="libelle">
                        <?= h(t('antivirus.texte_046')) ?>
                    </div>

                    <div class="valeur">

                        <?= h(tailleOctets(
                            (int)$parametres['taille_flux_octets']
                        )) ?>

                    </div>

                    <div class="detail">
                        <?= h(t('antivirus.texte_180')) ?>
                    </div>

                </div>

                <div class="carte">

                    <div class="libelle">
                        <?= h(t('antivirus.texte_181')) ?>
                    </div>

                    <div class="valeur">

                        <?= h(
                            $parametres['permissions_socket']
                        ) ?>

                    </div>

                    <div class="detail">
                        <?= h(t('antivirus.texte_180')) ?>
                    </div>

                </div>

            </div>

            <div id="coherence-antivirus"
                 class="coherence-antispam"
                 aria-live="polite">
            </div>

            <div class="avertissement-domaine">

                <strong>
                    <?= h(t('antivirus.texte_182')) ?>
                </strong>

                <p>

                    <?= h(t('antivirus.texte_183')) ?>

                </p>

                <p>

                    <?= h(t('antivirus.texte_184')) ?>

                </p>

                <p>

                    <?= h(t('antivirus.texte_185')) ?>

                </p>

            </div>

            <?php if ($modificationAutorisee): ?>

                <label class="confirmation-suppression">

                    <input type="checkbox"
                           name="confirmation"
                           id="confirmation-antivirus"
                           value="1"
                           required>

                    <?= h(t('antivirus.texte_186')) ?>

                </label>

            <?php endif; ?>

            <div class="actions-domaines">

                <?php if ($modificationAutorisee): ?>

                    <button type="submit"
                            id="enregistrer-antivirus"
                            class="bouton-domaine">

                        <?= h(t('antivirus.texte_187')) ?>

                    </button>

                <?php endif; ?>

                <a href="/clamav.php"
                   class="bouton-annuler">

                    <?= h(t('antivirus.texte_188')) ?>

                </a>

            </div>

        </form>

    </div>

    <script src="/js/antivirus_parametres.js"
            defer></script>

<?php else: ?>

    <div class="actions-domaines">

        <a href="/clamav.php"
           class="bouton-annuler">

            <?= h(t('antivirus.texte_188')) ?>

        </a>

    </div>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
