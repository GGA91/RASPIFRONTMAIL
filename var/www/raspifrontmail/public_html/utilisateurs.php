<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

// Réservé aux administrateurs

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('utilisateurs.gestion');
$actualisationAuto = false;

$utilisateurCourant = (int) $_SESSION['utilisateur_id'];

$utilisateurs = [];
$erreur = '';

try {

    $pdo = connexionDB();

    $stmt = $pdo->query("
        SELECT
            id,
            nom,
            email,
            role,
            actif,
            date_creation,
            derniere_connexion
        FROM utilisateurs
        ORDER BY nom, email
    ");

    $utilisateurs = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log(
        'RASPIFRONTMAIL - Lecture utilisateurs : '
        . $e->getMessage()
    );

    $erreur = t('utilisateurs.lecture');
}

// Calcul des compteurs

$totalUtilisateurs = count($utilisateurs);
$totalActifs = 0;
$totalAdministrateurs = 0;
$totalConsultation = 0;

foreach ($utilisateurs as $utilisateur) {

    if ((int) $utilisateur['actif'] === 1) {

        $totalActifs++;

        if ($utilisateur['role'] === 'administrateur') {
            $totalAdministrateurs++;
        }
    }

    if ($utilisateur['role'] === 'consultation') {
        $totalConsultation++;
    }
}

$totalInactifs = $totalUtilisateurs - $totalActifs;

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('utilisateurs.gestion')) ?></h2>

<?php if (isset($_SESSION['message_utilisateurs'])): ?>

    <div class="confirmation-domaine">
        <?= h($_SESSION['message_utilisateurs']) ?>
    </div>

    <?php unset($_SESSION['message_utilisateurs']); ?>

<?php endif; ?>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php else: ?>

    <div class="grille">

        <div class="carte">
            <div class="libelle">
                <?= h(t('utilisateurs.inscrits')) ?>
            </div>

            <div class="valeur">
                <?= nombre($totalUtilisateurs) ?>
            </div>
        </div>

        <div class="carte">
            <div class="libelle">
                <?= h(t('utilisateurs.actifs')) ?>
            </div>

            <div class="valeur vert">
                <?= nombre($totalActifs) ?>
            </div>
        </div>

        <div class="carte">
            <div class="libelle">
                <?= h(t('utilisateurs.inactifs')) ?>
            </div>

            <div class="valeur <?= $totalInactifs > 0
                ? 'orange' : 'vert' ?>">
                <?= nombre($totalInactifs) ?>
            </div>
        </div>

        <div class="carte">
            <div class="libelle">
                <?= h(t('utilisateurs.admins')) ?>
            </div>

            <div class="valeur">
                <?= nombre($totalAdministrateurs) ?>
            </div>
        </div>

        <div class="carte">
            <div class="libelle">
                <?= h(t('utilisateurs.consultations')) ?>
            </div>

            <div class="valeur">
                <?= nombre($totalConsultation) ?>
            </div>
        </div>

    </div>

    <h2><?= h(t('utilisateurs.liste')) ?></h2>

    <div class="carte">

        <div style="overflow-x:auto">

            <table class="table-utilisateurs">

                <thead>
                    <tr>
                        <th><?= h(t('utilisateurs.nom')) ?></th>
                        <th><?= h(t('utilisateurs.email')) ?></th>
                        <th><?= h(t('utilisateurs.role')) ?></th>
                        <th><?= h(t('utilisateurs.etat')) ?></th>
                        <th><?= h(t('utilisateurs.creation')) ?></th>
                        <th><?= h(t('utilisateurs.connexion')) ?></th>
                        <th><?= h(t('utilisateurs.actions')) ?></th>
                    </tr>
                </thead>

                <tbody>

                    <?php foreach ($utilisateurs as $utilisateur): ?>

                        <?php

                        $id = (int) $utilisateur['id'];

                        $actif =
                            (int) $utilisateur['actif'] === 1;

                        $administrateur =
                            $utilisateur['role'] === 'administrateur';

                        $compteCourant =
                            $id === $utilisateurCourant;

                        $dernierAdministrateur =
                            $actif
                            && $administrateur
                            && $totalAdministrateurs <= 1;

                        ?>

                        <tr>

                            <td>
                                <strong>
                                    <?= h($utilisateur['nom']) ?>
                                </strong>

                                <?php if ($compteCourant): ?>

                                    <div class="detail vert">
                                        <?= h(t('utilisateurs.votre')) ?>
                                    </div>

                                <?php endif; ?>
                            </td>

                            <td>
                                <?= h($utilisateur['email']) ?>
                            </td>

                            <td>
                                <span class="role-utilisateur <?= 
                                    $administrateur
                                    ? 'role-administrateur'
                                    : 'role-consultation'
                                ?>">
                                    <?= h(t('commun.role_' . $utilisateur['role'])) ?>
                                </span>
                            </td>

                            <td>

                                <span class="voyant <?=
                                    $actif ? 'actif' : 'inactif'
                                ?>"></span>

                                <span class="<?=
                                    $actif ? 'vert' : 'rouge'
                                ?>">
                                    <?= $actif ? t('utilisateurs.actif') : t('utilisateurs.inactif') ?>
                                </span>

                            </td>

                            <td>
                                <?= h(dateLocale(
                                    $utilisateur['date_creation']
                                )) ?>
                            </td>

                            <td>
                                <?= $utilisateur['derniere_connexion']
                                    ? h(dateLocale(
                                        $utilisateur['derniere_connexion']
                                    ))
                                    : t('utilisateurs.jamais') ?>
                            </td>

                            <td>

                                <div class="actions-utilisateur">

                                    <a href="/utilisateur_modifier.php?id=<?= h($id) ?>"
                                    class="bouton-modifier-utilisateur">
                                        <?= h(t('utilisateurs.modifier')) ?>
                                    </a>

                                    <a href="/utilisateur_mot_de_passe.php?id=<?= h($id) ?>"
                                    class="bouton-action-utilisateur bouton-mdp-utilisateur">
                                        <?= h(t('utilisateurs.mdp')) ?>
                                    </a>                                    

                                    <?php if ($compteCourant || $dernierAdministrateur): ?>

                                        <button type="button"
                                                disabled
                                                title="<?= h(t('utilisateurs.protege')) ?>">
                                            <?= h(t('utilisateurs.desactiver')) ?>
                                        </button>

                                    <?php elseif ($actif): ?>

                                        <a href="/utilisateur_action.php?id=<?= h($id) ?>&amp;action=desactiver"
                                        class="bouton-action-utilisateur bouton-desactiver-utilisateur">
                                            <?= h(t('utilisateurs.desactiver')) ?>
                                        </a>

                                    <?php else: ?>

                                        <a href="/utilisateur_action.php?id=<?= h($id) ?>&amp;action=reactiver"
                                        class="bouton-action-utilisateur bouton-reactiver-utilisateur">
                                            <?= h(t('utilisateurs.reactiver')) ?>
                                        </a>

                                    <?php endif; ?>

                                    <?php if (!$actif && !$compteCourant): ?>

                                        <a href="/utilisateur_action.php?id=<?= h($id) ?>&amp;action=supprimer"
                                        class="bouton-action-utilisateur bouton-supprimer-utilisateur">
                                            <?= h(t('utilisateurs.supprimer')) ?>
                                        </a>

                                    <?php else: ?>

                                        <button type="button"
                                                disabled
                                                title="<?= h(t('utilisateurs.doit_desactiver')) ?>">
                                            <?= h(t('utilisateurs.supprimer')) ?>
                                        </button>

                                    <?php endif; ?>

                                </div>

                                <?php if ($dernierAdministrateur): ?>

                                    <div class="detail orange">
                                        <?= h(t('utilisateurs.dernier_admin')) ?>
                                    </div>

                                <?php endif; ?>

                            </td>

                        </tr>

                    <?php endforeach; ?>

                    <?php if (empty($utilisateurs)): ?>

                        <tr>
                            <td colspan="7">
                                <?= h(t('utilisateurs.aucun')) ?>
                            </td>
                        </tr>

                    <?php endif; ?>

                </tbody>

            </table>

        </div>

        <div class="actions-utilisateurs">

            <a href="/utilisateur_ajouter.php"
            class="bouton-domaine">
                <?= h(t('utilisateurs.ajouter_plus')) ?>
            </a>

        </div>

    </div>

    <div class="information">
        <?= h(t('utilisateurs.trace')) ?>
    </div>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
