<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';
require_once __DIR__ . '/../includes/antispam_traduction.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('antispam.apprentissage_bayes');
$actualisationAuto = false;

$nombreMax = 10;
$tailleMax = 5 * 1024 * 1024;
$tailleTotaleMax = 20 * 1024 * 1024;

$erreur = '';
$resultats = [];

$totalAppris = 0;
$totalExamines = 0;
$totalErreurs = 0;

// --------------------------------------------------
// Apprentissage d'un message
// --------------------------------------------------

function apprendreMessage(
    string $classification,
    string $fichier
): array {

    $commande = [
        '/usr/bin/timeout',
        '40s',
        '/usr/bin/sudo',
        '-n',
        '-u',
        'spamass-milter',
        '/usr/local/sbin/frontmail-apprentissage-bayes',
        $classification
    ];

    $descripteurs = [
        0 => ['file', $fichier, 'r'],
        1 => ['pipe', 'w'],
        2 => ['redirect', 1]
    ];

    $processus = proc_open(
        $commande,
        $descripteurs,
        $pipes
    );

    if (!is_resource($processus)) {

        return [
            'ok' => false,
            'appris' => 0,
            'examines' => 0,
            'message' => t('antispam.traitement_impossible')
        ];
    }

    $sortie = stream_get_contents($pipes[1]);

    fclose($pipes[1]);

    $codeRetour = proc_close($processus);

    if (
        $codeRetour === 0
        && preg_match(
            '/^OK (\d+) (\d+)$/D',
            trim((string)$sortie),
            $m
        )
    ) {

        $appris = (int)$m[1];
        $examines = (int)$m[2];

        if ($examines === 0) {

            $message = t('antispam.aucun_exploitable');

        } elseif ($appris === 0) {

            $message = t('antispam.aucun_apprentissage');

        } else {

            $message = t('antispam.apprentissage_ok');
        }

        return [
            'ok' => true,
            'appris' => $appris,
            'examines' => $examines,
            'message' => $message
        ];
    }

    return [
        'ok' => false,
        'appris' => 0,
        'examines' => 0,
        'message' => $codeRetour === 124
            ? t('antispam.delai_depasse')
            : traduireErreurAntispam((string)$sortie, 'apprentissage_non_confirme')
    ];
}

// --------------------------------------------------
// Traitement du formulaire
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (
        empty($_POST)
        && empty($_FILES)
    ) {

        http_response_code(400);

        $erreur =
            t('antispam.requete_vide');

    } elseif (
        !verifierCSRF($_POST['csrf_token'] ?? null)
    ) {

        http_response_code(403);

        exit(t('antispam.csrf'));

    } else {

        $classification = $_POST['classification'] ?? '';

        $confirmation =
            ($_POST['confirmation'] ?? '') === '1';

        if (
            !is_string($classification)
            || !in_array(
                $classification,
                ['spam', 'ham'],
                true
            )
        ) {

            $erreur = t('antispam.classification_invalide');

        } elseif (!$confirmation) {

            $erreur =
                t('antispam.confirmer_apprentissage');

        } else {

            try {

                $fichiers = $_FILES['messages'] ?? null;

                if (
                    !is_array($fichiers)
                    || !isset(
                        $fichiers['name'],
                        $fichiers['tmp_name'],
                        $fichiers['size'],
                        $fichiers['error']
                    )
                    || !is_array($fichiers['name'])
                    || !is_array($fichiers['tmp_name'])
                    || !is_array($fichiers['size'])
                    || !is_array($fichiers['error'])
                ) {

                    throw new InvalidArgumentException(
                        t('antispam.aucun_fichier')
                    );
                }

                $nombre = count($fichiers['name']);

                if (
                    $nombre === 0
                    || $nombre > $nombreMax
                ) {

                    throw new InvalidArgumentException(
                        t('antispam.maximum_fichiers', ['nombre' => $nombreMax])
                    );
                }

                $tailleTotale = 0;
                $messages = [];

                // Validation de tous les fichiers
                // avant de commencer l'apprentissage

                for ($i = 0; $i < $nombre; $i++) {

                    $nom = $fichiers['name'][$i] ?? '';
                    $temp = $fichiers['tmp_name'][$i] ?? '';
                    $code = $fichiers['error'][$i] ?? -1;

                    if (
                        !is_string($nom)
                        || !is_string($temp)
                        || $code !== UPLOAD_ERR_OK
                        || !is_uploaded_file($temp)
                    ) {

                        throw new InvalidArgumentException(
                            t('antispam.transfert_erreur')
                        );
                    }

                    $nom = basename(
                        str_replace('\\', '/', $nom)
                    );

                    $extension = strtolower(
                        pathinfo(
                            $nom,
                            PATHINFO_EXTENSION
                        )
                    );

                    if ($extension !== 'eml') {

                        throw new InvalidArgumentException(
                            t('antispam.eml_seulement')
                        );
                    }

                    $taille = filesize($temp);

                    if (
                        $taille === false
                        || $taille <= 0
                        || $taille > $tailleMax
                    ) {

                        throw new InvalidArgumentException(
                            t('antispam.fichier_taille')
                        );
                    }

                    $tailleTotale += $taille;

                    if ($tailleTotale > $tailleTotaleMax) {

                        throw new InvalidArgumentException(
                            t('antispam.total_taille')
                        );
                    }

                    $messages[] = [
                        'nom' => $nom,
                        'temp' => $temp,
                        'taille' => $taille
                    ];
                }

                openlog(
                    'frontmail-web',
                    LOG_PID,
                    LOG_AUTH
                );

                syslog(
                    LOG_INFO,
                    sprintf(
                        'Demande apprentissage Bayes %s'
                        . ' - %d fichier(s)'
                        . ' - utilisateur ID %d - IP %s',
                        strtoupper($classification),
                        count($messages),
                        (int)$_SESSION['utilisateur_id'],
                        adresseIP()
                    )
                );

                foreach ($messages as $message) {

                    $resultat = apprendreMessage(
                        $classification,
                        $message['temp']
                    );

                    $resultat['nom'] = $message['nom'];
                    $resultat['taille'] = $message['taille'];

                    $resultats[] = $resultat;

                    if ($resultat['ok']) {

                        $totalAppris += $resultat['appris'];

                        $totalExamines +=
                            $resultat['examines'];

                    } else {

                        $totalErreurs++;
                    }

                    // Suppression du fichier temporaire PHP

                    @unlink($message['temp']);
                }

                syslog(
                    $totalErreurs > 0
                        ? LOG_WARNING
                        : LOG_INFO,

                    sprintf(
                        'Apprentissage Bayes %s termine'
                        . ' - appris=%d'
                        . ' - examines=%d'
                        . ' - erreurs=%d',
                        strtoupper($classification),
                        $totalAppris,
                        $totalExamines,
                        $totalErreurs
                    )
                );

                closelog();

            } catch (InvalidArgumentException $e) {
                $erreur = $e->getMessage();
            } catch (Throwable $e) {

                error_log(
                    'Apprentissage Bayes : '
                    . $e->getMessage()
                );

                $erreur = t('antispam.import_interrompu');
            }
        }
    }

    // Eviter une nouvelle soumission lors d'un F5

    $_SESSION['resultats_bayes'] = [
        'resultats' => $resultats,
        'erreur' => $erreur,
        'appris' => $totalAppris,
        'examines' => $totalExamines,
        'erreurs' => $totalErreurs
    ];

    header(
        'Location: /bayes_apprentissage.php',
        true,
        303
    );

    exit;
}

// --------------------------------------------------
// Recuperation du resultat de l'operation
// --------------------------------------------------

if (isset($_SESSION['resultats_bayes'])) {

    $bilan = $_SESSION['resultats_bayes'];

    $resultats = $bilan['resultats'];
    $erreur = $bilan['erreur'];
    $totalAppris = $bilan['appris'];
    $totalExamines = $bilan['examines'];
    $totalErreurs = $bilan['erreurs'];

    unset($_SESSION['resultats_bayes']);
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('antispam.apprentissage_titre')) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<?php if (!empty($resultats)): ?>

    <h3><?= h(t('antispam.resultat_apprentissage')) ?></h3>

    <div class="grille grille-bayes">

        <div class="carte">

            <div class="libelle">
                <?= h(t('antispam.examines')) ?>
            </div>

            <div class="valeur">
                <?= nombre($totalExamines) ?>
            </div>

        </div>

        <div class="carte">

            <div class="libelle">
                <?= h(t('antispam.appris')) ?>
            </div>

            <div class="valeur vert">
                <?= nombre($totalAppris) ?>
            </div>

        </div>

        <div class="carte">

            <div class="libelle">
                <?= h(t('antispam.erreurs')) ?>
            </div>

            <div class="valeur <?= $totalErreurs
                ? 'rouge'
                : 'vert' ?>">

                <?= nombre($totalErreurs) ?>

            </div>

        </div>

    </div>

    <div class="carte">

        <table class="table-antispam">

            <thead>

                <tr>
                    <th><?= h(t('antispam.fichier')) ?></th>
                    <th><?= h(t('antispam.taille')) ?></th>
                    <th><?= h(t('antispam.appris_col')) ?></th>
                    <th><?= h(t('antispam.resultat')) ?></th>
                </tr>

            </thead>

            <tbody>

                <?php foreach ($resultats as $resultat): ?>

                    <tr>

                        <td>
                            <?= h($resultat['nom']) ?>
                        </td>

                        <td>
                            <?= h(tailleOctets(
                                $resultat['taille']
                            )) ?>
                        </td>

                        <td>
                            <?= nombre(
                                $resultat['appris']
                            ) ?>
                        </td>

                        <td class="<?= $resultat['ok']
                            ? 'vert'
                            : 'rouge' ?>">

                            <?= h($resultat['message']) ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

        <div class="detail">
            <?= h(t('antispam.compteurs_detail')) ?>
        </div>

    </div>

<?php endif; ?>

<div class="carte formulaire-domaine">

    <form method="post"
          action="/bayes_apprentissage.php"
          enctype="multipart/form-data">

        <input type="hidden"
               name="csrf_token"
               value="<?= h(jetonCSRF()) ?>">

        <h3><?= h(t('antispam.classification_messages')) ?></h3>

        <div class="choix-bayes">

            <label class="choix-bayes-spam">

                <input type="radio"
                       name="classification"
                       value="spam"
                       required>

                <span>

                    <strong>SPAM</strong>

                    <small>
                        <?= h(t('antispam.indesirables')) ?>
                    </small>

                </span>

            </label>

            <label class="choix-bayes-ham">

                <input type="radio"
                       name="classification"
                       value="ham"
                       required>

                <span>

                    <strong>HAM</strong>

                    <small>
                        <?= h(t('antispam.legitimes')) ?>
                    </small>

                </span>

            </label>

        </div>

        <h3><?= h(t('antispam.importation')) ?></h3>

        <label for="messages">
            <?= h(t('antispam.selection_eml')) ?>
        </label>

        <input type="file"
               id="messages"
               name="messages[]"
               accept=".eml,message/rfc822"
               multiple
               required>

        <div class="detail">

            <?= h(t('antispam.max_fichiers')) ?><br>

            <?= h(t('antispam.max_fichier')) ?><br>

            <?= h(t('antispam.max_total')) ?>

        </div>

        <div class="avertissement-domaine">

            <?= h(t('antispam.avertissement_apprentissage')) ?>

        </div>

        <label class="confirmation-suppression">

            <input type="checkbox"
                   name="confirmation"
                   value="1"
                   required>

            <?= h(t('antispam.confirmation_classification')) ?>

        </label>

        <div class="actions-domaines">

            <button type="submit"
                    class="bouton-domaine">

                <?= h(t('antispam.lancer_apprentissage')) ?>

            </button>

            <a href="/spamassassin.php"
               class="bouton-annuler">

                <?= h(t('antispam.retour')) ?>

            </a>

        </div>

    </form>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
