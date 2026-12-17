<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

// Réservé aux administrateurs

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('utilisateurs.modifier_utilisateur');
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

$nom = $utilisateur['nom'];
$email = $utilisateur['email'];
$role = $utilisateur['role'];

$compteCourant = $id === $administrateurId;

// Traitement du formulaire

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit(t('utilisateurs.csrf'));
    }

    $nom = is_string($_POST['nom'] ?? null)
        ? trim($_POST['nom']) : '';

    $email = is_string($_POST['email'] ?? null)
        ? strtolower(trim($_POST['email'])) : '';

    $role = is_string($_POST['role'] ?? null)
        ? $_POST['role'] : '';

    // Validation des informations

    if ($nom === '' || mb_strlen($nom) > 100) {

        $erreur =
            t('utilisateurs.nom_obligatoire');

    } elseif (
        strlen($email) > 255
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {

        $erreur = t('utilisateurs.email_invalide');

    } elseif (!in_array(
        $role,
        ['administrateur', 'consultation'],
        true
    )) {

        $erreur = t('utilisateurs.role_invalide');

    } else {

        openlog('frontmail-web', LOG_PID, LOG_AUTH);

        syslog(
            LOG_INFO,
            sprintf(
                'Demande modification utilisateur ID %d - administrateur ID %d - IP %s',
                $id,
                $administrateurId,
                adresseIP()
            )
        );

        try {

            $pdo->beginTransaction();

            // Verrouillage des comptes pour éviter
            // les modifications administratives concurrentes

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

                detruireSession();

                header('Location: /login.php', true, 303);
                exit;
            }

            if (!$compteActuel) {

                $erreur = t('utilisateurs.disparu');

            } elseif (
                $compteCourant
                && $role !== $compteActuel['role']
            ) {

                $erreur =
                    t('utilisateurs.propre_role');

            } elseif (
                $compteActuel['role'] === 'administrateur'
                && (int) $compteActuel['actif'] === 1
                && $role !== 'administrateur'
                && $nbAdministrateursActifs <= 1
            ) {

                $erreur =
                    t('utilisateurs.role_dernier');
            }

            if ($erreur !== '') {

                $pdo->rollBack();

                syslog(
                    LOG_WARNING,
                    sprintf(
                        'Modification utilisateur ID %d refusée - administrateur ID %d - %s',
                        $id,
                        $administrateurId,
                        $erreur
                    )
                );

            } else {

                // Identification des modifications

                $modificationNom =
                    $nom !== $compteActuel['nom'];

                $modificationEmail =
                    $email !== $compteActuel['email'];

                $modificationRole =
                    $role !== $compteActuel['role'];

                $modifications =
                    $modificationNom
                    || $modificationEmail
                    || $modificationRole;

                $invaliderSessions =
                    $modificationEmail
                    || $modificationRole;

                if ($modifications) {

                    $stmt = $pdo->prepare("
                        UPDATE utilisateurs
                        SET
                            nom = :nom,
                            email = :email,
                            role = :role,
                            version_session =
                                version_session + :increment
                        WHERE id = :id
                    ");

                    $stmt->execute([
                        'nom'       => $nom,
                        'email'     => $email,
                        'role'      => $role,
                        'increment' => $invaliderSessions ? 1 : 0,
                        'id'        => $id
                    ]);

                    // Suppression des jetons de
                    // réinitialisation devenus invalides

                    if ($invaliderSessions) {

                        $stmt = $pdo->prepare("
                            DELETE FROM reinitialisation_mdp
                            WHERE utilisateur_id = :id
                        ");

                        $stmt->execute([
                            'id' => $id
                        ]);
                    }
                }

                $pdo->commit();

                if ($modifications) {

                    syslog(
                        LOG_INFO,
                        sprintf(
                            'Utilisateur modifié - ID %d - ancien email %s - nouvel email %s - ancien rôle %s - nouveau rôle %s - nom modifié %d - sessions invalidées %d - administrateur ID %d',
                            $id,
                            $compteActuel['email'],
                            $email,
                            $compteActuel['role'],
                            $role,
                            $modificationNom ? 1 : 0,
                            $invaliderSessions ? 1 : 0,
                            $administrateurId
                        )
                    );

                } else {

                    syslog(
                        LOG_INFO,
                        sprintf(
                            'Utilisateur ID %d - aucune modification - administrateur ID %d',
                            $id,
                            $administrateurId
                        )
                    );
                }

                // Modification de son propre compte

                if ($compteCourant) {

                    if ($invaliderSessions) {

                        detruireSession();

                        header(
                            'Location: /login.php',
                            true,
                            303
                        );

                        exit;
                    }

                    $_SESSION['nom'] = $nom;
                }

                $_SESSION['message_utilisateurs'] =
                    $modifications
                    ? t('utilisateurs.modification_ok', ['email' => $email])
                    : t('utilisateurs.aucune_modification');

                header('Location: /utilisateurs.php', true, 303);
                exit;
            }

        } catch (Throwable $e) {

            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }

            if (
                $e instanceof PDOException
                && (int) ($e->errorInfo[1] ?? 0) === 1062
            ) {

                $erreur =
                    t('utilisateurs.email_utilise');

                syslog(
                    LOG_WARNING,
                    sprintf(
                        'Modification utilisateur ID %d refusée - adresse déjà existante %s',
                        $id,
                        $email
                    )
                );

            } else {

                $erreur =
                    t('utilisateurs.modification_impossible');

                syslog(
                    LOG_ERR,
                    'Échec modification utilisateur ID ' . $id
                    . ' - Code : ' . $e->getCode()
                    . ' - Erreur MariaDB : '
                    . ($e instanceof PDOException
                        ? ($e->errorInfo[1] ?? 'Inconnue')
                        : 'Non SQL')
                );
            }

        } finally {

            closelog();
        }
    }
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('utilisateurs.modifier_utilisateur')) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="carte formulaire-domaine">

    <form method="post"
          action="/utilisateur_modifier.php?id=<?= h($id) ?>">

        <input type="hidden"
               name="csrf_token"
               value="<?= h(jetonCSRF()) ?>">

        <label for="nom">
            <?= h(t('utilisateurs.nom_complet')) ?>
        </label>

        <input type="text"
               id="nom"
               name="nom"
               value="<?= h($nom) ?>"
               maxlength="100"
               autocomplete="off"
               required
               autofocus>

        <label for="email">
            <?= h(t('utilisateurs.email')) ?>
        </label>

        <input type="email"
               id="email"
               name="email"
               value="<?= h($email) ?>"
               maxlength="255"
               autocomplete="off"
               required>

        <div class="detail">
            <?= h(t('utilisateurs.email_identifiant')) ?>
        </div>

        <label for="role">
            <?= h(t('utilisateurs.role_utilisateur')) ?>
        </label>

        <?php if ($compteCourant): ?>

            <input type="text"
                   id="role"
                   value="<?= h(t('commun.role_' . $utilisateur['role'])) ?>"
                   readonly>

            <input type="hidden"
                   name="role"
                   value="<?= h($utilisateur['role']) ?>">

            <div class="detail">
                <?= h(t('utilisateurs.propre_role')) ?>
            </div>

        <?php else: ?>

            <select id="role" name="role">

                <option value="consultation"
                    <?= $role === 'consultation'
                        ? 'selected' : '' ?>>
                    <?= h(t('utilisateurs.consultation')) ?>
                </option>

                <option value="administrateur"
                    <?= $role === 'administrateur'
                        ? 'selected' : '' ?>>
                    <?= h(t('utilisateurs.administrateur')) ?>
                </option>

            </select>

        <?php endif; ?>

        <label><?= h(t('utilisateurs.etat_compte')) ?></label>

        <input type="text"
               value="<?= (int) $utilisateur['actif'] === 1
                   ? t('utilisateurs.actif') : t('utilisateurs.desactive') ?>"
               readonly>

        <label><?= h(t('utilisateurs.creation')) ?></label>

        <input type="text"
               value="<?= h(dateLocale(
                   $utilisateur['date_creation']
               )) ?>"
               readonly>

        <label><?= h(t('utilisateurs.connexion')) ?></label>

        <input type="text"
               value="<?= $utilisateur['derniere_connexion']
                   ? h(dateLocale(
                       $utilisateur['derniere_connexion']
                   ))
                   : t('utilisateurs.jamais') ?>"
               readonly>

        <div class="information">

            <?= h(t('utilisateurs.invalidation')) ?>

            <?php if ($compteCourant): ?>

                <p class="orange">
                    <?= h(t('utilisateurs.propre_email')) ?>
                </p>

            <?php endif; ?>

        </div>

        <div class="actions-domaines">

            <button type="submit"
                    class="bouton-domaine">
                <?= h(t('utilisateurs.enregistrer')) ?>
            </button>

            <a href="/utilisateurs.php"
               class="bouton-annuler">
                <?= h(t('utilisateurs.annuler')) ?>
            </a>

        </div>

    </form>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
