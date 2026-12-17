<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

// Réservé aux administrateurs

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('utilisateurs.gestion_comptes');
$actualisationAuto = false;

$administrateurId = (int) $_SESSION['utilisateur_id'];

$erreur = '';

$pdo = connexionDB();

// Identification de l'utilisateur

$id = filter_var(
    $_GET['id'] ?? null,
    FILTER_VALIDATE_INT,
    ['options' => ['min_range' => 1]]
);

if ($id === false || $id === null) {
    http_response_code(400);
    exit(t('utilisateurs.id_invalide'));
}

// Identification de l'action

$action = $_GET['action'] ?? '';

if (!in_array(
    $action,
    ['desactiver', 'reactiver', 'supprimer'],
    true
)) {
    http_response_code(400);
    exit(t('utilisateurs.action_invalide'));
}

$libelles = [
    'desactiver' => t('utilisateurs.desactiver'),
    'reactiver'  => t('utilisateurs.reactiver'),
    'supprimer'  => t('utilisateurs.supprimer')
];

$libelle = $libelles[$action];

// Vérification de l'autorisation de l'opération

function verifierActionUtilisateur(
    array $utilisateur,
    string $action,
    int $administrateurId,
    int $nbAdministrateursActifs
): string {

    $id = (int) $utilisateur['id'];

    $actif = (int) $utilisateur['actif'] === 1;

    $administrateur =
        $utilisateur['role'] === 'administrateur';

    if ($id === $administrateurId) {

        return t('utilisateurs.propre_compte');
    }

    if ($action === 'desactiver') {

        if (!$actif) {
            return t('utilisateurs.deja_desactive');
        }

        if (
            $administrateur
            && $nbAdministrateursActifs <= 1
        ) {
            return t('utilisateurs.dernier_interdit');
        }
    }

    if ($action === 'reactiver' && $actif) {

        return t('utilisateurs.deja_actif');
    }

    if ($action === 'supprimer' && $actif) {

        return t('utilisateurs.desactiver_avant');
    }

    return '';
}

// Lecture du compte utilisateur

$stmt = $pdo->prepare("
    SELECT
        id,
        nom,
        email,
        role,
        actif,
        version_session,
        date_creation,
        derniere_connexion
    FROM utilisateurs
    WHERE id = :id
    LIMIT 1
");

$stmt->execute([
    'id' => $id
]);

$utilisateur = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$utilisateur) {

    http_response_code(404);
    exit(t('utilisateurs.introuvable'));
}

// Nombre d'administrateurs actifs

$nbAdministrateursActifs = (int) $pdo->query("
    SELECT COUNT(*)
    FROM utilisateurs
    WHERE role = 'administrateur'
      AND actif = 1
")->fetchColumn();

// Vérification préalable

$erreur = verifierActionUtilisateur(
    $utilisateur,
    $action,
    $administrateurId,
    $nbAdministrateursActifs
);

// Traitement de la demande

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

        http_response_code(403);
        exit(t('utilisateurs.csrf'));
    }

    if (($_POST['confirmation'] ?? '') !== '1') {

        $erreur = t('utilisateurs.confirmation_requise');

    } elseif ($erreur === '') {

        openlog('frontmail-web', LOG_PID, LOG_AUTH);

        syslog(
            LOG_INFO,
            sprintf(
                'Demande action utilisateur %s - ID %d - administrateur ID %d - IP %s',
                $action,
                $id,
                $administrateurId,
                adresseIP()
            )
        );

        try {

            $pdo->beginTransaction();

            // Verrouillage des comptes utilisateurs

            $stmt = $pdo->query("
                SELECT
                    id,
                    nom,
                    email,
                    role,
                    actif,
                    version_session
                FROM utilisateurs
                ORDER BY id
                FOR UPDATE
            ");

            $comptes = $stmt->fetchAll(PDO::FETCH_ASSOC);

            $compteActuel = null;
            $administrateurActuel = null;
            $nbAdministrateursActifs = 0;

            foreach ($comptes as $compte) {

                if (
                    $compte['role'] === 'administrateur'
                    && (int) $compte['actif'] === 1
                ) {

                    $nbAdministrateursActifs++;
                }

                if ((int) $compte['id'] === $id) {

                    $compteActuel = $compte;
                }

                if (
                    (int) $compte['id']
                    === $administrateurId
                ) {

                    $administrateurActuel = $compte;
                }
            }

            // Nouvelle vérification des droits

            if (
                !$administrateurActuel
                || (int) $administrateurActuel['actif'] !== 1
                || $administrateurActuel['role']
                    !== 'administrateur'
                || (int) $administrateurActuel['version_session']
                    !== (int) $_SESSION['version_session']
            ) {

                $pdo->rollBack();

                syslog(
                    LOG_WARNING,
                    'Action utilisateur refusée - droits administrateur invalides'
                );

                closelog();

                detruireSession();

                header('Location: /login.php', true, 303);
                exit;
            }

            // Nouvelle vérification du compte cible

            if (!$compteActuel) {

                $erreur = t('utilisateurs.disparu');

            } else {

                $erreur = verifierActionUtilisateur(
                    $compteActuel,
                    $action,
                    $administrateurId,
                    $nbAdministrateursActifs
                );

                // Vérification des informations présentées
                // lors de la demande de confirmation

                $versionConfirmee = filter_var(
                    $_POST['version_session'] ?? null,
                    FILTER_VALIDATE_INT
                );

                $emailConfirme = $_POST['email_confirme'] ?? '';

                $nomConfirme = $_POST['nom_confirme'] ?? '';

                if (
                    $erreur === ''
                    && (
                        $versionConfirmee
                            !== (int) $compteActuel['version_session']
                        || $emailConfirme !== $compteActuel['email']
                        || $nomConfirme !== $compteActuel['nom']
                    )
                ) {

                    $erreur =
                        t('utilisateurs.compte_change');
                }
            }

            if ($erreur !== '') {

                $pdo->rollBack();

                syslog(
                    LOG_WARNING,
                    sprintf(
                        'Action utilisateur %s refusée - ID %d - administrateur ID %d - %s',
                        $action,
                        $id,
                        $administrateurId,
                        $erreur
                    )
                );

            } else {

                // Suppression des demandes de
                // réinitialisation du mot de passe

                $stmt = $pdo->prepare("
                    DELETE FROM reinitialisation_mdp
                    WHERE utilisateur_id = :id
                ");

                $stmt->execute([
                    'id' => $id
                ]);

                // Exécution de l'opération

                switch ($action) {

                    case 'desactiver':

                        $stmt = $pdo->prepare("
                            UPDATE utilisateurs
                            SET
                                actif = 0,
                                version_session =
                                    version_session + 1
                            WHERE id = :id
                        ");

                        $message = 'Utilisateur désactivé';

                        break;

                    case 'reactiver':

                        $stmt = $pdo->prepare("
                            UPDATE utilisateurs
                            SET
                                actif = 1,
                                version_session =
                                    version_session + 1
                            WHERE id = :id
                        ");

                        $message = 'Utilisateur réactivé';

                        break;

                    case 'supprimer':

                        $stmt = $pdo->prepare("
                            DELETE FROM utilisateurs
                            WHERE id = :id
                              AND actif = 0
                        ");

                        $message = 'Utilisateur supprimé';

                        break;
                }

                $stmt->execute([
                    'id' => $id
                ]);

                if ($stmt->rowCount() !== 1) {

                    throw new RuntimeException(
                        'Nombre de comptes modifiés inattendu.'
                    );
                }

                $pdo->commit();

                syslog(
                    LOG_INFO,
                    sprintf(
                        '%s - ID %d - email %s - rôle %s - administrateur ID %d - IP %s',
                        $message,
                        $id,
                        $compteActuel['email'],
                        $compteActuel['role'],
                        $administrateurId,
                        adresseIP()
                    )
                );

                $_SESSION['message_utilisateurs'] =
                    t('utilisateurs.ok_' . $action, ['email' => $compteActuel['email']]);

                closelog();

                header(
                    'Location: /utilisateurs.php',
                    true,
                    303
                );

                exit;
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {

                $pdo->rollBack();
            }

            $erreur =
                t('utilisateurs.operation_impossible');

            syslog(
                LOG_ERR,
                sprintf(
                    'Échec action utilisateur %s - ID %d - Code : %s - Erreur MariaDB : %s',
                    $action,
                    $id,
                    (string) $e->getCode(),
                    $e instanceof PDOException
                        ? ($e->errorInfo[1] ?? 'Inconnue')
                        : 'Non SQL'
                )
            );

        } finally {

            closelog();
        }
    }
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('utilisateurs.titre_' . $action)) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="carte formulaire-domaine">

    <form method="post"
          action="/utilisateur_action.php?id=<?= h($id) ?>&amp;action=<?= h($action) ?>">

        <input type="hidden"
               name="csrf_token"
               value="<?= h(jetonCSRF()) ?>">

        <input type="hidden"
               name="version_session"
               value="<?= h($utilisateur['version_session']) ?>">

        <input type="hidden"
               name="email_confirme"
               value="<?= h($utilisateur['email']) ?>">

        <input type="hidden"
               name="nom_confirme"
               value="<?= h($utilisateur['nom']) ?>">

        <label><?= h(t('utilisateurs.id')) ?></label>

        <input type="text"
               value="<?= h($utilisateur['id']) ?>"
               readonly>

        <label><?= h(t('utilisateurs.nom_complet')) ?></label>

        <input type="text"
               value="<?= h($utilisateur['nom']) ?>"
               readonly>

        <label><?= h(t('utilisateurs.email')) ?></label>

        <input type="text"
               value="<?= h($utilisateur['email']) ?>"
               readonly>

        <label><?= h(t('utilisateurs.role_utilisateur')) ?></label>

        <input type="text"
               value="<?= h(t('commun.role_' . $utilisateur['role'])) ?>"
               readonly>

        <label><?= h(t('utilisateurs.etat_actuel')) ?></label>

        <input type="text"
               value="<?= (int) $utilisateur['actif'] === 1
                   ? t('utilisateurs.actif') : t('utilisateurs.desactive') ?>"
               readonly>

        <?php if ($action === 'desactiver'): ?>

            <div class="avertissement-domaine">

                <strong><?= h(t('utilisateurs.desactivation')) ?></strong>

                <p>
                    <?= h(t('utilisateurs.desactivation_sessions')) ?>
                </p>

                <?= h(t('utilisateurs.conservation')) ?>

            </div>

        <?php elseif ($action === 'reactiver'): ?>

            <div class="information">

                <strong><?= h(t('utilisateurs.reactivation')) ?></strong>

                <p>
                    <?= h(t('utilisateurs.reactivation_mdp')) ?>
                </p>

                <?= h(t('utilisateurs.anciennes_sessions')) ?>

            </div>

        <?php else: ?>

            <div class="avertissement-domaine">

                <strong class="rouge">
                    <?= h(t('utilisateurs.suppression')) ?>
                </strong>

                <p>
                    <?= h(t('utilisateurs.irreversible')) ?>
                </p>

                <?= h(t('utilisateurs.historique_conserve')) ?>

            </div>

        <?php endif; ?>

        <?php if ($erreur === ''): ?>

            <label class="confirmation-suppression">

                <input type="checkbox"
                       name="confirmation"
                       value="1"
                       required>

                <?= h(t('utilisateurs.confirmer')) ?>

            </label>

        <?php endif; ?>

        <div class="actions-domaines">

            <?php if ($erreur === ''): ?>

                <button type="submit"
                        class="bouton-action-utilisateur bouton-<?= h($action) ?>-utilisateur">

                    <?= h(t('utilisateurs.valider')) ?>

                </button>

            <?php endif; ?>

            <a href="/utilisateurs.php"
               class="bouton-annuler">
                <?= $erreur === '' ? t('utilisateurs.annuler') : t('utilisateurs.retour') ?>
            </a>

        </div>

    </form>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
