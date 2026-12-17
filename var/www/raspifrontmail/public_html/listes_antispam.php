<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';
require_once __DIR__ . '/../includes/antispam_traduction.php';

exigerAdministrateur();

$actualisationAuto = false;

$type = $_GET['type'] ?? 'blanche';

if (!in_array($type, ['blanche', 'noire'], true)) {
    http_response_code(400);
    exit(t('antispam.type_invalide'));
}

$estBlanche = $type === 'blanche';

$titre = 'RASPIFRONTMAIL - ' . ($estBlanche ? t('antispam.liste_blanche') : t('antispam.liste_noire'));

$url = '/listes_antispam.php?type=' . $type;

$erreur = '';
$confirmation = '';
$entrees = [];
$listeDisponible = false;

// --------------------------------------------------
// Execution du script d'administration
// --------------------------------------------------

function executerListesAntispam(array $arguments): array
{
    $commande =
        '/usr/bin/sudo -n ' .
        '/usr/local/sbin/frontmail-gestion-listes';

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
// Lecture de la liste
// --------------------------------------------------

function lireListeAntispam(string $type): array
{
    $resultat = executerListesAntispam([
        'liste',
        $type
    ]);

    if (!$resultat['ok']) {

        throw new RuntimeException(
            t('antispam.liste_inaccessible')
        );
    }

    $entrees = json_decode(
        $resultat['sortie'],
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($entrees) || !array_is_list($entrees)) {

        throw new RuntimeException(
            t('antispam.format_liste')
        );
    }

    foreach ($entrees as $entree) {

        if (
            !is_array($entree)
            || !isset(
                $entree['adresse'],
                $entree['date'],
                $entree['commentaire']
            )
            || !is_string($entree['adresse'])
            || !is_string($entree['date'])
            || !is_string($entree['commentaire'])
        ) {

            throw new RuntimeException(
                t('antispam.entree_invalide')
            );
        }
    }

    return $entrees;
}

// --------------------------------------------------
// Formatage de la date
// --------------------------------------------------

function dateListeAntispam(string $date): string
{
    try {

        return dateLocale((new DateTimeImmutable($date))
            ->setTimezone(new DateTimeZone('UTC'))
            ->format('Y-m-d H:i:s'));

    } catch (Throwable $e) {

        return t('antispam.date_inconnue');
    }
}

// --------------------------------------------------
// Traitement des formulaires
// --------------------------------------------------

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $csrf = $_POST['csrf_token'] ?? null;

    if (
        !is_string($csrf)
        || !verifierCSRF($csrf)
    ) {

        http_response_code(403);

        exit(t('antispam.csrf'));
    }

    try {

        $action = $_POST['action'] ?? '';

        $adresse = $_POST['adresse'] ?? '';

        $commentaire = $_POST['commentaire'] ?? '';

        if (!in_array(
            $action,
            ['ajout', 'suppression'],
            true
        )) {

            throw new InvalidArgumentException(
                t('antispam.action_interdite')
            );
        }

        if (($_POST['confirmation'] ?? '') !== '1') {

            throw new InvalidArgumentException(
                t('antispam.confirmer_operation')
            );
        }

        // Validation de l'adresse

        if (
            !is_string($adresse)
            || strlen($adresse) > 254
            || preg_match('/[\x00-\x20\x7F]/', $adresse)
        ) {

            throw new InvalidArgumentException(
                t('antispam.adresse_invalide')
            );
        }

        $adresse = strtolower(trim($adresse));

        if ($adresse === '') {

            throw new InvalidArgumentException(
                t('antispam.adresse_obligatoire')
            );
        }

        // Conversion domaine vers *@domaine

        if (!str_contains($adresse, '@')) {

            $adresse = '*@' . $adresse;
        }

        if (
            strlen($adresse) > 254
            || !preg_match(
                '/^(?:\*|[a-z0-9_+%-]+'
                . '(?:\.[a-z0-9_+%-]+)*)'
                . '@[a-z0-9-]+'
                . '(?:\.[a-z0-9-]+)+$/D',
                $adresse
            )
        ) {

            throw new InvalidArgumentException(
                t('antispam.adresse_invalide')
            );
        }

        // Validation du commentaire

        if (
            !is_string($commentaire)
            || !mb_check_encoding(
                $commentaire,
                'UTF-8'
            )
            || mb_strlen($commentaire) > 200
            || preg_match(
                '/[\p{C}\p{Zl}\p{Zp}]/u',
                $commentaire
            )
        ) {

            throw new InvalidArgumentException(
                t('antispam.commentaire_invalide')
            );
        }

        $commentaire = trim($commentaire);

        // Journalisation de la demande

        openlog(
            'frontmail-web',
            LOG_PID,
            LOG_AUTH
        );

        syslog(
            LOG_INFO,
            sprintf(
                'Demande %s liste %s'
                . ' - utilisateur ID %d'
                . ' - IP %s - adresse %s',
                $action,
                $type,
                (int)$_SESSION['utilisateur_id'],
                adresseIP(),
                $adresse
            )
        );

        // Ne pas interrompre une modification
        // en cas de fermeture du navigateur

        ignore_user_abort(true);
        set_time_limit(600);

        $arguments = [
            $action,
            $type,
            $adresse
        ];

        if ($action === 'ajout') {

            $arguments[] = $commentaire;
        }

        $resultat = executerListesAntispam(
            $arguments
        );

        if ($resultat['ok']) {

            $reponse = json_decode(
                $resultat['sortie'],
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (($reponse['ok'] ?? false) !== true) {

                throw new RuntimeException(
                    t('antispam.reponse_inattendue')
                );
            }

            $confirmation = $action === 'ajout'
                ? t('antispam.ajout_ok', ['adresse' => $adresse])
                : t('antispam.suppression_ok', ['adresse' => $adresse]);

            syslog(
                LOG_INFO,
                ($action === 'ajout' ? 'Entrée ajoutée avec succès : ' : 'Entrée supprimée avec succès : ') . $adresse
            );

        } else {

            $sortie = $resultat['sortie'];

            syslog(
                LOG_ERR,
                'Gestion liste antispam : ' . $sortie
            );

            $erreur = traduireErreurAntispam($sortie, 'modification_non_confirmee');
        }

    } catch (InvalidArgumentException $e) {

        $erreur = $e->getMessage();

    } catch (Throwable $e) {

        error_log(
            'Gestion listes antispam : '
            . $e->getMessage()
        );

        $erreur =
            t('antispam.resultat_non_confirme');

    } finally {

        closelog();
    }

    // Eviter une nouvelle soumission lors d'un F5

    $_SESSION['listes_antispam_resultat'][$type] = [
        'confirmation' => $confirmation,
        'erreur' => $erreur
    ];

    header(
        'Location: ' . $url,
        true,
        303
    );

    exit;
}

// --------------------------------------------------
// Recuperation du resultat de l'operation
// --------------------------------------------------

if (isset(
    $_SESSION['listes_antispam_resultat'][$type]
)) {

    $confirmation =
        $_SESSION['listes_antispam_resultat']
            [$type]['confirmation'];

    $erreur =
        $_SESSION['listes_antispam_resultat']
            [$type]['erreur'];

    unset(
        $_SESSION['listes_antispam_resultat'][$type]
    );
}

// --------------------------------------------------
// Lecture de la configuration
// --------------------------------------------------

try {

    $entrees = lireListeAntispam($type);

    $listeDisponible = true;

} catch (Throwable $e) {

    error_log($e->getMessage());

    $erreur .= ($erreur !== '' ? ' ' : '')
        . t('antispam.lecture_liste_erreur');
}

require __DIR__ . '/../includes/header.php';

?>

<h2>
    <?= h($estBlanche ? t('antispam.titre_blanche') : t('antispam.titre_noire')) ?>
</h2>

<div class="actions-domaines">

    <a href="/listes_antispam.php?type=blanche"
       class="bouton-domaine">

        <?= h(t('antispam.liste_blanche')) ?>

    </a>

    <a href="/listes_antispam.php?type=noire"
       class="bouton-domaine">

        <?= h(t('antispam.liste_noire')) ?>

    </a>

    <a href="/spamassassin.php"
       class="bouton-annuler">

        <?= h(t('antispam.retour')) ?>

    </a>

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

<div class="grille">

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.type_liste')) ?>
        </div>

        <div class="valeur <?= $estBlanche
            ? 'vert'
            : 'rouge' ?>">

            <?= $estBlanche
                ? t('antispam.liste_blanche')
                : t('antispam.liste_noire') ?>

        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.nombre_entrees')) ?>
        </div>

        <div class="valeur">

            <?= $listeDisponible
                ? nombre(count($entrees))
                : '—' ?>

        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('antispam.fonction')) ?>
        </div>

        <div class="valeur <?= $estBlanche
            ? 'vert'
            : 'rouge' ?>">

            <?= $estBlanche
                ? t('antispam.autorisation')
                : t('antispam.penalite') ?>

        </div>

    </div>

</div>

<div class="information">

    <?php if ($estBlanche): ?>

        <?= h(t('antispam.blanche_detail')) ?>

    <?php else: ?>

        <?= h(t('antispam.noire_detail')) ?>

    <?php endif; ?>

    <?= h(t('antispam.listes_detail')) ?>

</div>

<?php if ($listeDisponible): ?>

    <h2><?= h(t('antispam.ajouter_expediteur')) ?></h2>

    <div class="carte formulaire-domaine">

        <form method="post"
              action="<?= h($url) ?>">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="action"
                   value="ajout">

            <div>

                <label for="adresse">
                    <?= h(t('antispam.adresse_domaine')) ?>
                </label>

                <input type="text"
                       id="adresse"
                       name="adresse"
                       maxlength="254"
                       placeholder="contact@example.com"
                       required>

                <div class="detail">

                    <?= h(t('antispam.adresse_exemple')) ?>

                    <br>

                    <?= h(t('antispam.domaine_exemple')) ?>

                    <br>

                    <?= h(t('antispam.sous_domaines')) ?>

                </div>

            </div>

            <div>

                <label for="commentaire">
                    <?= h(t('antispam.commentaire_facultatif')) ?>
                </label>

                <input type="text"
                       id="commentaire"
                       name="commentaire"
                       maxlength="200"
                       placeholder="<?= h(t('antispam.motif')) ?>">

            </div>

            <div class="avertissement-domaine">

                <strong>
                    <?= h(t('antispam.modification_systeme')) ?>
                </strong>

                <p>

                    <?= h(t('antispam.sauvegarde_listes')) ?>

                </p>

            </div>

            <label class="confirmation-suppression">

                <input type="checkbox"
                       name="confirmation"
                       value="1"
                       required>

                <?= h($estBlanche ? t('antispam.confirmation_blanche') : t('antispam.confirmation_noire')) ?>

            </label>

            <div class="actions-domaines">

                <button type="submit"
                        class="bouton-domaine">

                    <?= h(t('antispam.ajouter_entree')) ?>

                </button>

            </div>

        </form>

    </div>

    <h2><?= h(t('antispam.expediteurs')) ?></h2>

    <div class="carte">

        <div style="overflow-x:auto">

            <table class="table-antispam">

                <thead>

                    <tr>
                        <th><?= h(t('antispam.adresse_col')) ?></th>
                        <th><?= h(t('antispam.commentaire')) ?></th>
                        <th><?= h(t('antispam.date_ajout')) ?></th>
                        <th><?= h(t('antispam.action')) ?></th>
                    </tr>

                </thead>

                <tbody>

                    <?php foreach ($entrees as $entree): ?>

                        <tr>

                            <td>

                                <strong class="<?= $estBlanche
                                    ? 'vert'
                                    : 'rouge' ?>">

                                    <?= h($entree['adresse']) ?>

                                </strong>

                            </td>

                            <td>

                                <?= h(
                                    $entree['commentaire']
                                ) ?>

                            </td>

                            <td>

                                <?= h(dateListeAntispam(
                                    $entree['date']
                                )) ?>

                            </td>

                            <td>

                                <details>

                                    <summary>
                                        <?= h(t('antispam.supprimer')) ?>
                                    </summary>

                                    <form method="post"
                                          action="<?= h($url) ?>">

                                        <input type="hidden"
                                               name="csrf_token"
                                               value="<?= h(jetonCSRF()) ?>">

                                        <input type="hidden"
                                               name="action"
                                               value="suppression">

                                        <input type="hidden"
                                               name="adresse"
                                               value="<?= h(
                                                   $entree['adresse']
                                               ) ?>">

                                        <label class="confirmation-suppression">

                                            <input type="checkbox"
                                                   name="confirmation"
                                                   value="1"
                                                   required>

                                            <?= h(t('antispam.confirmer_suppression')) ?>

                                        </label>

                                        <button type="submit"
                                                class="bouton-domaine">

                                            <?= h(t('antispam.supprimer_definitif')) ?>

                                        </button>

                                    </form>

                                </details>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    <?php if (empty($entrees)): ?>

                        <tr>

                            <td colspan="4">

                                <?= h($estBlanche ? t('antispam.vide_blanche') : t('antispam.vide_noire')) ?>

                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>

<?php endif; ?>

<div class="information">

    <?= h(t('antispam.source')) ?>
    /etc/spamassassin/frontmail_<?= $estBlanche
        ? 'whitelist'
        : 'blacklist' ?>.cf

    <br>

    <?= h(t('antispam.admin_listes')) ?>

    <br>

    <?= h(t('antispam.sauvegardes_journaux')) ?>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
