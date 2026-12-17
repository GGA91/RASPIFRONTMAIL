<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';
require_once __DIR__ . '/../includes/antispam_traduction.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('antispam.titre_parametres');
$actualisationAuto = false;

$erreur = '';
$confirmation = '';

$parametres = null;

// --------------------------------------------------
// Execution du script d'administration
// --------------------------------------------------

function executerAntispam(array $arguments): array
{
    $commande =
        '/usr/bin/sudo -n ' .
        '/usr/local/sbin/frontmail-parametres-antispam';

    foreach ($arguments as $argument) {

        $commande .= ' ' .
            escapeshellarg((string)$argument);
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
// Lecture des parametres actuels
// --------------------------------------------------

function lireParametresAntispam(): array
{
    $resultat = executerAntispam(['consulter']);

    if (!$resultat['ok']) {

        throw new RuntimeException(
            t('antispam.parametres_inaccessibles')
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
            $parametres['seuil_spam'],
            $parametres['seuil_rejet'],
            $parametres['taille_octets'],
            $parametres['bayes'],
            $parametres['auto_learn']
        )
    ) {

        throw new RuntimeException(
            t('antispam.config_inattendue')
        );
    }

    return $parametres;
}

// --------------------------------------------------
// Traitement du formulaire
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

        http_response_code(403);

        exit(t('antispam.csrf'));
    }

    try {

        $seuilSpam = $_POST['seuil_spam'] ?? '';
        $seuilRejet = $_POST['seuil_rejet'] ?? '';
        $taille = $_POST['taille'] ?? '';

        $bayes = $_POST['bayes'] ?? '0';
        $autoLearn = $_POST['auto_learn'] ?? '0';

        // Verification de la confirmation

        if (
            ($_POST['confirmation'] ?? '') !== '1'
        ) {

            throw new InvalidArgumentException(
                t('antispam.confirmer_modifications')
            );
        }

        // Validation du seuil SPAM

        if (!is_string($seuilSpam)) {

            throw new InvalidArgumentException(
                t('antispam.spam_invalide')
            );
        }

        $seuilSpam = str_replace(
            ',',
            '.',
            trim($seuilSpam)
        );

        if (
            !preg_match(
                '/^\d{1,2}(?:\.\d)?$/D',
                $seuilSpam
            )
            || (float)$seuilSpam < 1
            || (float)$seuilSpam > 20
        ) {

            throw new InvalidArgumentException(
                t('antispam.spam_limites')
            );
        }

        // Validation du seuil de rejet

        if (
            !is_string($seuilRejet)
            || !preg_match(
                '/^\d{1,2}$/D',
                $seuilRejet
            )
            || (int)$seuilRejet < 1
            || (int)$seuilRejet > 50
        ) {

            throw new InvalidArgumentException(
                t('antispam.rejet_limites')
            );
        }

        if ((int)$seuilRejet < (float)$seuilSpam) {

            throw new InvalidArgumentException(
                t('antispam.rejet_inferieur')
            );
        }

        // Validation de la taille maximale

        if (
            !is_string($taille)
            || !preg_match('/^\d{1,2}$/D', $taille)
            || (int)$taille < 1
            || (int)$taille > 25
        ) {

            throw new InvalidArgumentException(
                t('antispam.taille_limites')
            );
        }

        // Validation des options Bayes

        if (
            !in_array($bayes, ['0', '1'], true)
            || !in_array($autoLearn, ['0', '1'], true)
        ) {

            throw new InvalidArgumentException(
                t('antispam.bayes_invalides')
            );
        }

        if ($bayes === '0' && $autoLearn === '1') {

            throw new InvalidArgumentException(
                t('antispam.auto_necessite_bayes')
            );
        }

        // Normalisation des valeurs

        $seuilSpam = number_format(
            (float)$seuilSpam,
            1,
            '.',
            ''
        );

        $seuilRejet = (string)(int)$seuilRejet;
        $taille = (string)(int)$taille;

        // Journalisation de la demande

        openlog(
            'frontmail-web',
            LOG_PID,
            LOG_AUTH
        );

        syslog(
            LOG_INFO,
            sprintf(
                'Demande modification antispam'
                . ' - utilisateur ID %d - IP %s'
                . ' - spam=%s rejet=%s taille=%s Mio'
                . ' bayes=%s auto_learn=%s',
                (int)$_SESSION['utilisateur_id'],
                adresseIP(),
                $seuilSpam,
                $seuilRejet,
                $taille,
                $bayes,
                $autoLearn
            )
        );

        // Ne pas interrompre la modification
        // en cas de fermeture du navigateur

        ignore_user_abort(true);
        set_time_limit(600);

        // Execution du script securise

        $resultat = executerAntispam([
            'modifier',
            $seuilSpam,
            $seuilRejet,
            $taille,
            $bayes,
            $autoLearn
        ]);

        if ($resultat['ok']) {

            if (codeAntispam($resultat['sortie'], true) === 'aucun_changement') {

                $confirmation =
                    t('antispam.aucun_changement');

            } else {

                $confirmation =
                    t('antispam.parametres_ok');

            }

            syslog(
                LOG_INFO,
                'Modification antispam : '
                . $resultat['sortie']
            );

        } else {

            syslog(
                LOG_ERR,
                'Echec modification antispam : '
                . $resultat['sortie']
            );

            $erreur = traduireErreurAntispam($resultat['sortie'], 'modification_non_confirmee');
        }

        closelog();

    } catch (InvalidArgumentException $e) {

        $erreur = $e->getMessage();

    } catch (Throwable $e) {

        error_log(
            'Paramètres antispam : '
            . $e->getMessage()
        );

        $erreur =
            t('antispam.erreur_generique');
    }

    // Eviter une nouvelle soumission lors d'un F5

    $_SESSION['antispam_resultat'] = [
        'confirmation' => $confirmation,
        'erreur' => $erreur
    ];

    header(
        'Location: /antispam_parametres.php',
        true,
        303
    );

    exit;
}

// --------------------------------------------------
// Recuperation du message de confirmation
// --------------------------------------------------

if (isset($_SESSION['antispam_resultat'])) {

    $confirmation =
        $_SESSION['antispam_resultat']['confirmation'];

    $erreur =
        $_SESSION['antispam_resultat']['erreur'];

    unset($_SESSION['antispam_resultat']);
}

// --------------------------------------------------
// Lecture de la configuration
// --------------------------------------------------

try {

    $parametres = lireParametresAntispam();

} catch (Throwable $e) {

    error_log($e->getMessage());

    $erreur .= ($erreur !== '' ? ' ' : '') .
        t('antispam.lecture_config_erreur');
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('antispam.parametres_titre')) ?></h2>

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

<?php if ($parametres !== null): ?>

    <div class="carte formulaire-domaine">

        <form method="post"
              action="/antispam_parametres.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <h3><?= h(t('antispam.filtrage')) ?></h3>

            <div class="parametres-antispam">

                <div>

                    <label for="seuil_spam">

                        <?= h(t('antispam.seuil_spam_label')) ?>

                    </label>

                    <input type="number"
                           id="seuil_spam"
                           name="seuil_spam"
                           min="1"
                           max="20"
                           step="0.1"
                           value="<?= h(
                               (string)$parametres['seuil_spam']
                           ) ?>"
                           required>

                    <div class="detail">

                        <?= h(t('antispam.seuil_spam_detail')) ?>

                    </div>

                </div>

                <div>

                    <label for="seuil_rejet">

                        <?= h(t('antispam.seuil_rejet')) ?>

                    </label>

                    <input type="number"
                           id="seuil_rejet"
                           name="seuil_rejet"
                           min="1"
                           max="50"
                           step="1"
                           value="<?= h(
                               (string)$parametres['seuil_rejet']
                           ) ?>"
                           required>

                    <div class="detail">

                        <?= h(t('antispam.seuil_rejet_detail')) ?>

                    </div>

                </div>

                <div>

                    <label for="taille">

                        <?= h(t('antispam.taille_max')) ?>

                    </label>

                    <input type="number"
                           id="taille"
                           name="taille"
                           min="1"
                           max="25"
                           step="1"
                           value="<?= h(
                               (string)(
                                   $parametres['taille_octets']
                                   / 1048576
                               )
                           ) ?>"
                           required>

                    <div class="detail">

                        <?= h(t('antispam.taille_detail')) ?>

                    </div>

                </div>

            </div>

            <h3><?= h(t('antispam.config_bayes')) ?></h3>

            <div class="options-bayes">

                <label class="option-antispam">

                    <input type="checkbox"
                           id="bayes"
                           name="bayes"
                           value="1"
                           <?= (int)$parametres['bayes'] === 1
                               ? 'checked'
                               : '' ?>>

                    <span>

                        <strong>
                            <?= h(t('antispam.activer_bayes')) ?>
                        </strong>

                        <small>
                            <?= h(t('antispam.bayes_detail')) ?>
                        </small>

                    </span>

                </label>

                <label class="option-antispam">

                    <input type="checkbox"
                           id="auto_learn"
                           name="auto_learn"
                           value="1"
                           <?= (int)$parametres['auto_learn'] === 1
                               ? 'checked'
                               : '' ?>>

                    <span>

                        <strong>
                            <?= h(t('antispam.activer_auto')) ?>
                        </strong>

                        <small>

                            <?= h(t('antispam.auto_detail')) ?>

                        </small>

                    </span>

                </label>

            </div>

            <div id="coherence-antispam"
                 class="coherence-antispam"
                 aria-live="polite"
                 data-js-spam="<?= h(t('antispam.js_spam')) ?>"
                 data-js-rejet="<?= h(t('antispam.js_rejet')) ?>"
                 data-js-inferieur="<?= h(t('antispam.js_inferieur')) ?>"
                 data-js-taille="<?= h(t('antispam.js_taille')) ?>"
                 data-js-ok="<?= h(t('antispam.js_ok')) ?>">
            </div>

            <div class="avertissement-domaine">

                <strong>
                    <?= h(t('antispam.modification_systeme')) ?>
                </strong>

                <p>

                    <?= h(t('antispam.sauvegarde_parametres')) ?>

                </p>

                <p>

                    <?= h(t('antispam.restauration_detail')) ?>

                </p>

            </div>

            <label class="confirmation-suppression">

                <input type="checkbox"
                       name="confirmation"
                       id="confirmation-antispam"
                       value="1"
                       required>

                <?= h(t('antispam.confirmation_parametres')) ?>

            </label>

            <div class="actions-domaines">

                <button type="submit"
                        id="enregistrer-antispam"
                        class="bouton-domaine">

                    <?= h(t('antispam.enregistrer')) ?>

                </button>

                <a href="/spamassassin.php"
                   class="bouton-annuler">

                    <?= h(t('antispam.annuler')) ?>

                </a>

            </div>

        </form>

    </div>

    <script src="/js/antispam_parametres.js" defer></script>

<?php else: ?>

    <div class="actions-domaines">

        <a href="/spamassassin.php"
           class="bouton-annuler">

            <?= h(t('antispam.retour')) ?>

        </a>

    </div>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
