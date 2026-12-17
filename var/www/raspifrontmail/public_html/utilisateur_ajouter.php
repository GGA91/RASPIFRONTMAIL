<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('utilisateurs.ajouter');
$actualisationAuto = false;

$nom = '';
$email = '';
$role = 'consultation';
$actif = 1;
$erreur = '';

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

    $actif = ($_POST['actif'] ?? '') === '1' ? 1 : 0;

    $motDePasse = is_string($_POST['mot_de_passe'] ?? null)
        ? $_POST['mot_de_passe'] : '';

    $confirmation = is_string($_POST['confirmation'] ?? null)
        ? $_POST['confirmation'] : '';

    // Validation des informations

    if ($nom === '' || mb_strlen($nom) > 100) {

        $erreur = t('utilisateurs.nom_obligatoire');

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

    } elseif (
        mb_strlen($motDePasse) < 12
        || strlen($motDePasse) > 72
        || str_contains($motDePasse, "\0")
    ) {

        $erreur =
            t('utilisateurs.mdp_regle_longue');

    } elseif ($motDePasse !== $confirmation) {

        $erreur = t('utilisateurs.mdp_difference');

    } else {

        openlog('frontmail-web', LOG_PID, LOG_AUTH);

        syslog(
            LOG_INFO,
            sprintf(
                'Demande création utilisateur %s - administrateur ID %d - IP %s',
                $email,
                (int) $_SESSION['utilisateur_id'],
                adresseIP()
            )
        );

        try {

            $pdo = connexionDB();

            // Création du compte

            $stmt = $pdo->prepare("
                INSERT INTO utilisateurs (
                    nom,
                    email,
                    mot_de_passe,
                    role,
                    actif,
                    version_session,
                    date_creation
                ) VALUES (
                    :nom,
                    :email,
                    :mot_de_passe,
                    :role,
                    :actif,
                    1,
                    UTC_TIMESTAMP()
                )
            ");

            $stmt->execute([
                'nom'          => $nom,
                'email'        => $email,
                'mot_de_passe' => password_hash(
                    $motDePasse,
                    PASSWORD_DEFAULT
                ),
                'role'         => $role,
                'actif'        => $actif
            ]);

            $nouvelId = (int) $pdo->lastInsertId();

            syslog(
                LOG_INFO,
                sprintf(
                    'Utilisateur créé - ID %d - email %s - rôle %s - actif %d - administrateur ID %d',
                    $nouvelId,
                    $email,
                    $role,
                    $actif,
                    (int) $_SESSION['utilisateur_id']
                )
            );

            $_SESSION['message_utilisateurs'] =
                t('utilisateurs.ajout_ok', ['email' => $email]);

            header('Location: /utilisateurs.php', true, 303);
            exit;

        } catch (Throwable $e) {

            if (
                $e instanceof PDOException
                && (int) ($e->errorInfo[1] ?? 0) === 1062
            ) {

                $erreur = t('utilisateurs.email_existe');

                syslog(
                    LOG_WARNING,
                    'Création utilisateur refusée - adresse déjà existante : '
                    . $email
                );

            } else {

                $erreur =
                    t('utilisateurs.creation_impossible');

                syslog(
                    LOG_ERR,
                    'Échec création utilisateur : ' . $email
                    . ' - Code : ' . $e->getCode()
                    . ' - Erreur MariaDB : '
                    . ($e instanceof PDOException
                        ? ($e->errorInfo[1] ?? 'Inconnue')
                        : 'Non SQL')
                );                    }

        } finally {

            closelog();
        }
    }

    unset($motDePasse, $confirmation);
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('utilisateurs.ajouter')) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="carte formulaire-domaine">

    <form method="post" action="/utilisateur_ajouter.php">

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
            <?= h(t('utilisateurs.email_identifiant_futur')) ?>
        </div>

        <label for="role">
            <?= h(t('utilisateurs.role_utilisateur')) ?>
        </label>

        <select id="role" name="role">

            <option value="consultation"
                <?= $role === 'consultation' ? 'selected' : '' ?>>
                <?= h(t('utilisateurs.consultation')) ?>
            </option>

            <option value="administrateur"
                <?= $role === 'administrateur' ? 'selected' : '' ?>>
                <?= h(t('utilisateurs.administrateur')) ?>
            </option>

        </select>

        <label for="mot_de_passe">
            <?= h(t('utilisateurs.mdp')) ?>
        </label>

        <input type="password"
               id="mot_de_passe"
               name="mot_de_passe"
               minlength="12"
               autocomplete="new-password"
               required>

        <div class="detail">
            <?= h(t('utilisateurs.mdp_regles')) ?>
        </div>

        <label for="confirmation">
            <?= h(t('utilisateurs.mdp_confirmation')) ?>
        </label>

        <input type="password"
               id="confirmation"
               name="confirmation"
               autocomplete="new-password"
               required>

        <label for="actif">
            <?= h(t('utilisateurs.etat_compte')) ?>
        </label>

        <select id="actif" name="actif">

            <option value="1"
                <?= $actif === 1 ? 'selected' : '' ?>>
                <?= h(t('utilisateurs.actif')) ?>
            </option>

            <option value="0"
                <?= $actif === 0 ? 'selected' : '' ?>>
                <?= h(t('utilisateurs.desactive')) ?>
            </option>

        </select>

        <div class="information">
            <?= h(t('utilisateurs.explication_roles')) ?>
        </div>

        <div class="actions-domaines">

            <button type="submit"
                    class="bouton-domaine">
                <?= h(t('utilisateurs.creer')) ?>
            </button>

            <a href="/utilisateurs.php"
               class="bouton-annuler">
                <?= h(t('utilisateurs.annuler')) ?>
            </a>

        </div>

    </form>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
