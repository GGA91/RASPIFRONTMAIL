<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

// Réservé aux administrateurs

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('utilisateurs.modifier_mdp_titre');
$actualisationAuto = false;

$administrateurId = (int) $_SESSION['utilisateur_id'];

$erreur = '';
$succes = false;
$sessionInvalide = false;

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

// Lecture du compte utilisateur

$stmt = $pdo->prepare("
    SELECT
        id,
        nom,
        email,
        role,
        actif,
        version_session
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

$compteCourant = $id === $administrateurId;

// Traitement du formulaire

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit(t('utilisateurs.csrf'));
    }

    $motDePasse = is_string($_POST['mot_de_passe'] ?? null)
        ? $_POST['mot_de_passe'] : '';

    $confirmation = is_string($_POST['confirmation'] ?? null)
        ? $_POST['confirmation'] : '';

    // Validation du nouveau mot de passe

    if (mb_strlen($motDePasse) < 12) {

        $erreur =
            t('utilisateurs.mdp_min');

    } elseif (
        strlen($motDePasse) > 72
        || str_contains($motDePasse, "\0")
    ) {

        $erreur = t('utilisateurs.mdp_invalide');

    } elseif ($motDePasse !== $confirmation) {

        $erreur =
            t('utilisateurs.mdp_deux');

    } elseif (($_POST['confirmer_action'] ?? '') !== '1') {

        $erreur = t('utilisateurs.confirmation_requise');

    } else {

        $verrou = false;

        openlog('frontmail-web', LOG_PID, LOG_AUTH);

        syslog(
            LOG_INFO,
            sprintf(
                'Demande modification mot de passe - utilisateur ID %d - administrateur ID %d - IP %s',
                $id,
                $administrateurId,
                adresseIP()
            )
        );

        try {

            // Hachage avant la prise des verrous

            $hash = password_hash(
                $motDePasse,
                PASSWORD_DEFAULT
            );

            // Verrou commun avec la réinitialisation

            $verrou = (int) $pdo->query("
                SELECT GET_LOCK('frontmail_auth_reset', 5)
            ")->fetchColumn() === 1;

            if (!$verrou) {

                throw new RuntimeException(
                    'Verrou de réinitialisation indisponible'
                );
            }

            $pdo->beginTransaction();

            // Même ordre de verrouillage que les
            // autres opérations administratives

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

            foreach ($comptes as $compte) {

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

                $sessionInvalide = true;

                $erreur =
                    t('utilisateurs.session_invalide');

            } elseif (!$compteActuel) {

                $erreur = t('utilisateurs.disparu');

            } else {

                // Vérification du compte présenté
                // lors de la confirmation

                $versionConfirmee = filter_var(
                    $_POST['version_session'] ?? null,
                    FILTER_VALIDATE_INT
                );

                if (
                    $versionConfirmee
                        !== (int) $compteActuel['version_session']
                    || ($_POST['email_confirme'] ?? '')
                        !== $compteActuel['email']
                    || ($_POST['nom_confirme'] ?? '')
                        !== $compteActuel['nom']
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
                        'Modification mot de passe refusée - utilisateur ID %d - administrateur ID %d - %s',
                        $id,
                        $administrateurId,
                        $erreur
                    )
                );

            } else {

                // Modification du mot de passe
                // et invalidation des sessions

                $stmt = $pdo->prepare("
                    UPDATE utilisateurs
                    SET
                        mot_de_passe = :hash,
                        version_session =
                            version_session + 1
                    WHERE id = :id
                ");

                $stmt->execute([
                    'hash' => $hash,
                    'id'   => $id
                ]);

                if ($stmt->rowCount() !== 1) {

                    throw new RuntimeException(
                        'Nombre de comptes modifiés inattendu.'
                    );
                }

                // Invalidation des jetons de réinitialisation

                $stmt = $pdo->prepare("
                    UPDATE reinitialisation_mdp
                    SET date_utilisation = UTC_TIMESTAMP()
                    WHERE utilisateur_id = :id
                    AND date_utilisation IS NULL
                ");

                $stmt->execute([
                    'id' => $id
                ]);

                $jetonsInvalides = $stmt->rowCount();

                // Suppression des tentatives de connexion
                // pour cette adresse électronique

                $stmt = $pdo->prepare("
                    DELETE FROM tentatives_connexion
                    WHERE email = :email
                ");

                $stmt->execute([
                    'email' => $compteActuel['email']
                ]);

                $tentativesSupprimees = $stmt->rowCount();

                $pdo->commit();

                $succes = true;

                syslog(
                    LOG_INFO,
                    sprintf(
                        'Mot de passe modifié - utilisateur ID %d - email %s - sessions invalidées - jetons invalidés %d - tentatives supprimées %d - administrateur ID %d - IP %s',
                        $id,
                        $compteActuel['email'],
                        $jetonsInvalides,
                        $tentativesSupprimees,
                        $administrateurId,
                        adresseIP()
                    )
                );
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $erreur =
                t('utilisateurs.modification_impossible');

            syslog(
                LOG_ERR,
                sprintf(
                    'Échec modification mot de passe - utilisateur ID %d - Code : %s - Erreur MariaDB : %s',
                    $id,
                    (string) $e->getCode(),
                    $e instanceof PDOException
                        ? ($e->errorInfo[1] ?? 'Inconnue')
                        : 'Non SQL'
                )
            );

        } finally {

            // Libération du verrou avant toute redirection

            if ($verrou) {

                try {

                    $pdo->query("
                        SELECT RELEASE_LOCK('frontmail_auth_reset')
                    ");

                } catch (Throwable $e) {

                    syslog(
                        LOG_ERR,
                        'Erreur libération verrou frontmail_auth_reset'
                    );
                }
            }

            unset($hash);

            closelog();
        }
    }

    unset($motDePasse, $confirmation);

    // Invalidation de la session administrateur

    if ($sessionInvalide || ($succes && $compteCourant)) {

        detruireSession();

        header('Location: /login.php', true, 303);
        exit;
    }

    // Retour à la liste des utilisateurs

    if ($succes) {

        $_SESSION['message_utilisateurs'] =
            t('utilisateurs.mdp_ok', ['email' => $utilisateur['email']]);

        header('Location: /utilisateurs.php', true, 303);
        exit;
    }
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('utilisateurs.modifier_mdp_utilisateur')) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="carte formulaire-domaine">

    <form method="post"
          action="/utilisateur_mot_de_passe.php?id=<?= h($id) ?>">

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

        <label><?= h(t('utilisateurs.etat_compte')) ?></label>

        <input type="text"
               value="<?= (int) $utilisateur['actif'] === 1
                   ? t('utilisateurs.actif') : t('utilisateurs.desactive') ?>"
               readonly>

        <label for="mot_de_passe">
            <?= h(t('utilisateurs.nouveau_mdp')) ?>
        </label>

        <div class="auth-mot-de-passe">

            <input type="password"
                   id="mot_de_passe"
                   name="mot_de_passe"
                   autocomplete="new-password"
                   minlength="12"
                   maxlength="72"
                   required
                   autofocus>

            <button type="button"
                    class="auth-afficher-mdp"
                    data-champ="mot_de_passe"
                    data-afficher="<?= h(t('utilisateurs.afficher')) ?>"
                    data-masquer="<?= h(t('utilisateurs.masquer')) ?>">
                <?= h(t('utilisateurs.afficher')) ?>
            </button>

        </div>

        <div class="detail">
            <?= h(t('utilisateurs.mdp_regles')) ?>
        </div>

        <label for="confirmation">
            <?= h(t('utilisateurs.mdp_confirmation')) ?>
        </label>

        <div class="auth-mot-de-passe">

            <input type="password"
                   id="confirmation"
                   name="confirmation"
                   autocomplete="new-password"
                   minlength="12"
                   maxlength="72"
                   required>

            <button type="button"
                    class="auth-afficher-mdp"
                    data-champ="confirmation"
                    data-afficher="<?= h(t('utilisateurs.afficher')) ?>"
                    data-masquer="<?= h(t('utilisateurs.masquer')) ?>">
                <?= h(t('utilisateurs.afficher')) ?>
            </button>

        </div>

        <div class="avertissement-domaine">

            <strong><?= h(t('utilisateurs.modification_mdp')) ?></strong>

            <p>
                <?= h(t('utilisateurs.sessions_invalides')) ?>
            </p>

            <p>
                <?= h(t('utilisateurs.liens_invalides')) ?>
            </p>

            <?php if ($compteCourant): ?>

                <p class="rouge">
                    <?= h(t('utilisateurs.propre_mdp')) ?>
                </p>

            <?php endif; ?>

            <?php if ((int) $utilisateur['actif'] !== 1): ?>

                <p>
                    <?= h(t('utilisateurs.reste_desactive')) ?>
                </p>

            <?php endif; ?>

        </div>

        <label class="confirmation-suppression">

            <input type="checkbox"
                   name="confirmer_action"
                   value="1"
                   required>

            <?= h(t('utilisateurs.confirmer_mdp')) ?>

        </label>

        <div class="actions-domaines">

            <button type="submit"
                    class="bouton-domaine">
                <?= h(t('utilisateurs.modifier_mdp')) ?>
            </button>

            <a href="/utilisateurs.php"
               class="bouton-annuler">
                <?= h(t('utilisateurs.annuler')) ?>
            </a>

        </div>

    </form>

</div>

<script>

document.querySelectorAll(
    '.auth-afficher-mdp'
).forEach(function (bouton) {

    bouton.addEventListener('click', function () {

        const champ = document.getElementById(
            bouton.dataset.champ
        );

        const visible = champ.type === 'password';

        champ.type = visible ? 'text' : 'password';

        bouton.textContent =
            visible ? bouton.dataset.masquer : bouton.dataset.afficher;

    });

});

</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
