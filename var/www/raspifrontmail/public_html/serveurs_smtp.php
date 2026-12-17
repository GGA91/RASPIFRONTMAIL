<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/routage_smtp.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('routage_smtp.titre');
$actualisationAuto = false;

$erreur = '';
$resultat = null;
$configuration = null;

$serveurs = [];
$domaines = [];
$destinataires = [];

$nombreActifs = 0;

try {

    $resultat = consulterRoutageSMTP();

    $configuration = $resultat['configuration'];

    $serveurs = $configuration['serveurs'];
    $domaines = $configuration['domaines'];
    $destinataires = $configuration['destinataires'];

    ksort($serveurs, SORT_STRING);

    foreach ($serveurs as $serveur) {

        if ($serveur['actif'] === true) {

            $nombreActifs++;
        }
    }

} catch (Throwable $e) {

    $resultat = null;
    $configuration = null;

    $serveurs = [];
    $domaines = [];
    $destinataires = [];
    $nombreActifs = 0;

    $erreur =
        t('routage_smtp.consultation_erreur');

    openlog(
        'frontmail-web',
        LOG_PID,
        LOG_AUTH
    );

    syslog(
        LOG_ERR,
        'Consultation routage SMTP : ' .
        $e->getMessage()
    );

    closelog();
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('routage_smtp.serveurs_destination')) ?></h2>

<?php if (!empty($_SESSION['message_routage_smtp'])): ?>
    <div class="confirmation-domaine">
        <?= h($_SESSION['message_routage_smtp']) ?>
    </div>
    <?php unset($_SESSION['message_routage_smtp']); ?>
<?php endif; ?>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>


<?php if ($resultat !== null): ?>

    <?php if ($resultat['transaction_presente']): ?>

        <div class="alerte">

            <?= h(t('routage_smtp.transaction_bloquee')) ?>

        </div>

    <?php endif; ?>


    <div class="grille">

        <div class="carte">

            <div class="libelle">
                <?= h(t('routage_smtp.configures')) ?>
            </div>

            <div class="valeur">
                <?= nombre(count($serveurs)) ?>
            </div>

        </div>


        <div class="carte">

            <div class="libelle">
                <?= h(t('routage_smtp.actifs')) ?>
            </div>

            <div class="valeur vert">
                <?= nombre($nombreActifs) ?>
            </div>

        </div>


        <div class="carte">

            <div class="libelle">
                <?= h(t('routage_smtp.domaines_affectes')) ?>
            </div>

            <div class="valeur">
                <?= nombre(count($domaines)) ?>
            </div>

        </div>


        <div class="carte">

            <div class="libelle">
                <?= h(t('routage_smtp.routages')) ?>
            </div>

            <div class="valeur">
                <?= nombre(count($destinataires)) ?>
            </div>

        </div>

    </div>


    <h2><?= h(t('routage_smtp.liste')) ?></h2>

    <?php if (!$resultat['transaction_presente']): ?>
        <p><a class="bouton-domaine" href="/serveur_smtp_ajouter.php"><?= h(t('routage_smtp.ajouter')) ?></a></p>
    <?php endif; ?>

    <div class="carte">

        <div style="overflow-x:auto">

            <table class="table-domaines">

                <thead>

                    <tr>

                        <th><?= h(t('routage_smtp.identifiant')) ?></th>
                        <th><?= h(t('routage_smtp.description')) ?></th>
                        <th><?= h(t('routage_smtp.serveur')) ?></th>
                        <th><?= h(t('routage_smtp.port')) ?></th>
                        <th><?= h(t('routage_smtp.etat')) ?></th>
                        <th><?= h(t('routage_smtp.domaines')) ?></th>
                        <th><?= h(t('routage_smtp.routages')) ?></th>
                        <th><?= h(t('routage_smtp.actions')) ?></th>

                    </tr>

                </thead>

                <tbody>

                    <?php foreach (
                        $serveurs
                        as $identifiant => $serveur
                    ): ?>

                        <?php

                        $domainesAffectes =
                            domainesServeurSMTP(
                                $configuration,
                                $identifiant
                            );

                        $destinatairesAffectes =
                            destinatairesServeurSMTP(
                                $configuration,
                                $identifiant
                            );

                        $actif =
                            $serveur['actif'] === true;

                        ?>

                        <tr>

                            <td>
                                <?= h($identifiant) ?>
                            </td>

                            <td>

                                <strong>

                                    <?= h(
                                        $serveur['description']
                                    ) ?>

                                </strong>

                            </td>

                            <td>

                                <?= h(
                                    $serveur['serveur']
                                ) ?>

                            </td>

                            <td>
                                <?= h($serveur['port']) ?>
                            </td>

                            <td>

                                <span class="voyant <?=
                                    $actif
                                        ? 'actif'
                                        : 'inactif'
                                ?>"></span>

                                <span class="<?=
                                    $actif
                                        ? 'vert'
                                        : 'rouge'
                                ?>">

                                    <?= $actif
                                        ? t('routage_smtp.actif')
                                        : t('routage_smtp.inactif') ?>

                                </span>

                            </td>

                            <td>

                                <?= nombre(
                                    count($domainesAffectes)
                                ) ?>

                            </td>

                            <td>

                                <?= nombre(
                                    count($destinatairesAffectes)
                                ) ?>

                            </td>

                            <td>
                                <a class="bouton-domaine" href="/serveur_smtp_diagnostic.php?id=<?= h(rawurlencode($identifiant)) ?>"><?= h(t('routage_smtp.diagnostiquer')) ?></a>
                                <?php if (!$resultat['transaction_presente']): ?>
                                    <a class="bouton-domaine" href="/serveur_smtp_modifier.php?id=<?= h(rawurlencode($identifiant)) ?>"><?= h(t('routage_smtp.modifier_bouton')) ?></a>
                                    <?php if (!$actif || (!$domainesAffectes && !$destinatairesAffectes)): ?>
                                        <a class="bouton-domaine" href="/serveur_smtp_etat.php?id=<?= h(rawurlencode($identifiant)) ?>"><?= $actif ? t('routage_smtp.desactiver') : t('routage_smtp.activer') ?></a>
                                    <?php endif; ?>
                                    <?php if (!$domainesAffectes && !$destinatairesAffectes): ?>
                                        <a class="bouton-annuler" href="/serveur_smtp_supprimer.php?id=<?= h(rawurlencode($identifiant)) ?>"><?= h(t('routage_smtp.supprimer')) ?></a>
                                    <?php else: ?>
                                        <div class="detail"><?= h(t('routage_smtp.serveur_utilise')) ?></div>
                                    <?php endif; ?>
                                <?php endif; ?>
                            </td>

                        </tr>

                    <?php endforeach; ?>


                    <?php if (empty($serveurs)): ?>

                        <tr>

                            <td colspan="8">
                                <?= h(t('routage_smtp.aucun_serveur')) ?>
                            </td>

                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

    </div>


    <h2><?= h(t('routage_smtp.affectations_serveurs')) ?></h2>

    <?php foreach (
        $serveurs
        as $identifiant => $serveur
    ): ?>

        <?php

        $domainesAffectes = domainesServeurSMTP(
            $configuration,
            $identifiant
        );

        $destinatairesAffectes =
            destinatairesServeurSMTP(
                $configuration,
                $identifiant
            );

        ?>

        <div class="carte">

            <h3>

                <?= h($identifiant) ?> —

                <?= h(
                    libelleServeurSMTP($serveur)
                ) ?>

            </h3>


            <div class="detail">
                <?= h(t('routage_smtp.domaines_affectes')) ?> :
                <?= nombre(count($domainesAffectes)) ?>
            </div>


            <?php if (empty($domainesAffectes)): ?>

                <p><?= h(t('routage_smtp.aucun_domaine')) ?></p>

            <?php else: ?>

                <ul>

                    <?php foreach (
                        $domainesAffectes
                        as $domaine
                    ): ?>

                        <li>
                            <?= h($domaine) ?>
                        </li>

                    <?php endforeach; ?>

                </ul>

            <?php endif; ?>


            <div class="detail">

                <?= h(t('routage_smtp.routages')) ?> :
                <?= nombre(
                    count($destinatairesAffectes)
                ) ?>

            </div>


            <?php if (
                !empty($destinatairesAffectes)
            ): ?>

                <ul>

                    <?php foreach (
                        $destinatairesAffectes
                        as $adresse
                    ): ?>

                        <li>
                            <?= h($adresse) ?>
                        </li>

                    <?php endforeach; ?>

                </ul>

            <?php endif; ?>

        </div>

    <?php endforeach; ?>


    <h2><?= h(t('routage_smtp.moteur_etat')) ?></h2>

    <div class="carte">

        <div style="overflow-x:auto">

            <table class="table-domaines">

                <tbody>

                    <tr>

                        <th><?= h(t('routage_smtp.moteur')) ?></th>

                        <td>

                            <?= h(
                                $resultat['version_moteur']
                                ?? t('routage_smtp.version_inconnue')
                            ) ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('routage_smtp.metier')) ?></th>

                        <td>

                            <?= h(
                                $resultat['version_metier']
                                ?? t('routage_smtp.version_inconnue')
                            ) ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('routage_smtp.transactionnel')) ?></th>

                        <td>

                            <?= h(
                                $resultat['version_transaction']
                                ?? t('routage_smtp.version_inconnue')
                            ) ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('routage_smtp.nettoyage')) ?></th>

                        <td>

                            <?= h(
                                $resultat['version_nettoyage']
                                ?? t('routage_smtp.version_inconnue')
                            ) ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('routage_smtp.transaction_persistante')) ?></th>

                        <td class="<?=
                            $resultat['transaction_presente']
                                ? 'rouge'
                                : 'vert'
                        ?>">

                            <?= $resultat['transaction_presente']
                                ? t('routage_smtp.recuperation')
                                : t('routage_smtp.aucune_transaction') ?>

                        </td>

                    </tr>

                    <tr>

                        <th><?= h(t('routage_smtp.consultation')) ?></th>

                        <td>

                            <?= h(
                                dateLocale(
                                    $resultat['date_collecte']
                                    ?? null
                                )
                            ) ?>

                        </td>

                    </tr>

                </tbody>

            </table>

        </div>

    </div>


    <div class="information">

        <?= h(t('routage_smtp.source')) ?>

    </div>

<?php endif; ?>


<?php require __DIR__ . '/../includes/footer.php'; ?>
