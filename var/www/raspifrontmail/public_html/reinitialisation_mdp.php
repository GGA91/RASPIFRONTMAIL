<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/auth.php';

$actualisationAuto = false;
$afficherMenu = false;

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

demarrerSession();

// La langue du lien est une préférence de présentation pour cette page.
// Elle ne modifie ni le compte utilisateur ni sa préférence en session.
$langueSessionExistait = array_key_exists('langue', $_SESSION);
$langueSessionInitiale = $_SESSION['langue'] ?? null;

$langueDemandee = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? ($_POST['langue'] ?? null)
    : ($_GET['langue'] ?? null);

if (is_string($langueDemandee) && langueValide($langueDemandee)) {
    definirLangue($langueDemandee);
}

$titre = t('recuperation.titre_reset');

$erreur = '';
$succes = false;
$languePage = langueCourante();
$token = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $token = is_string($_POST['token'] ?? null)
        ? $_POST['token']
        : '';

    $motDePasse = is_string($_POST['mot_de_passe'] ?? null)
        ? $_POST['mot_de_passe']
        : '';

    $confirmation = is_string($_POST['confirmation'] ?? null)
        ? $_POST['confirmation']
        : '';

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

        $erreur = t('recuperation.session_invalide');

    } elseif (!preg_match('/\A[a-f0-9]{64}\z/', $token)) {

        $erreur = t('recuperation.lien_invalide');

    } elseif (mb_strlen($motDePasse) < 12) {

        $erreur = t('recuperation.mdp_court');

    } elseif (
        strlen($motDePasse) > 72
        || str_contains($motDePasse, "\0")
    ) {

        $erreur = t('recuperation.mdp_invalide');

    } elseif ($motDePasse !== $confirmation) {

        $erreur = t('recuperation.mdp_differents');

    } else {

        $pdo = null;
        $verrou = false;

        try {

            $pdo = connexionDB();

            $verrou = (int) $pdo->query("
                SELECT GET_LOCK('frontmail_auth_reset', 5)
            ")->fetchColumn() === 1;

            if (!$verrou) {
                throw new RuntimeException(
                    'Verrou de réinitialisation indisponible'
                );
            }

            $pdo->beginTransaction();

            // Vérification du jeton et du compte

            $stmt = $pdo->prepare("
                SELECT
                    r.id,
                    r.utilisateur_id,
                    u.email
                FROM reinitialisation_mdp r
                INNER JOIN utilisateurs u
                    ON u.id = r.utilisateur_id
                WHERE r.token_hash = :token
                AND r.date_utilisation IS NULL
                AND r.date_expiration > UTC_TIMESTAMP()
                AND u.actif = 1
                LIMIT 1
                FOR UPDATE
            ");

            $stmt->execute([
                'token' => hash('sha256', $token)
            ]);

            $reset = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$reset) {

                $pdo->rollBack();

                journalConnexion(
                    null,
                    '',
                    'echec_reset'
                );

                $erreur =
                    t('recuperation.lien_expire');

            } else {

                $utilisateurId =
                    (int) $reset['utilisateur_id'];

                // Hachage du nouveau mot de passe

                $hash = password_hash(
                    $motDePasse,
                    PASSWORD_DEFAULT
                );

                // Modification du mot de passe
                // et invalidation des anciennes sessions

                $stmt = $pdo->prepare("
                    UPDATE utilisateurs
                    SET mot_de_passe = :hash,
                        version_session = version_session + 1
                    WHERE id = :id
                ");

                $stmt->execute([
                    'hash' => $hash,
                    'id'   => $utilisateurId
                ]);

                // Invalidation de tous les jetons du compte

                $stmt = $pdo->prepare("
                    UPDATE reinitialisation_mdp
                    SET date_utilisation = UTC_TIMESTAMP()
                    WHERE utilisateur_id = :id
                    AND date_utilisation IS NULL
                ");

                $stmt->execute([
                    'id' => $utilisateurId
                ]);

                // Suppression des tentatives de connexion

                $stmt = $pdo->prepare("
                    DELETE FROM tentatives_connexion
                    WHERE email = :email
                ");

                $stmt->execute([
                    'email' => $reset['email']
                ]);

                // Journalisation dans la même transaction

                $stmt = $pdo->prepare("
                    INSERT INTO journal_connexions (
                        utilisateur_id,
                        email,
                        adresse_ip,
                        navigateur,
                        evenement,
                        date_evenement
                    ) VALUES (
                        :id,
                        :email,
                        :ip,
                        :navigateur,
                        'reinitialisation',
                        UTC_TIMESTAMP()
                    )
                ");

                $stmt->execute([
                    'id'    => $utilisateurId,
                    'email' => $reset['email'],
                    'ip'    => adresseIP(),
                    'navigateur' => mb_substr(
                        $_SERVER['HTTP_USER_AGENT'] ?? '',
                        0,
                        512
                    )
                ]);

                $pdo->commit();

                $succes = true;
                $token = '';

                detruireSession();
                // Préférence de présentation pour cette réponse uniquement.
                $_SESSION['langue'] = $languePage;
            }

        } catch (Throwable $e) {

            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            error_log(
                'RASPIFRONTMAIL reinitialisation : '
                . $e->getMessage()
            );

            $erreur = t('recuperation.service_indisponible');

        } finally {

            if ($verrou && $pdo instanceof PDO) {
                $pdo->query("
                    SELECT RELEASE_LOCK('frontmail_auth_reset')
                ");
            }
        }
    }
}

require __DIR__ . '/../includes/header.php';

?>

<section class="auth-carte">

    <h2><?= h(t('recuperation.nouveau')) ?></h2>

    <?php if ($succes): ?>

        <div class="auth-succes" role="status">
            <?= h(t('recuperation.reset_ok')) ?>
        </div>

    <?php else: ?>

        <p class="auth-sous-titre">
            <?= h(t('recuperation.consigne_mdp')) ?>
        </p>

        <?php if ($erreur !== ''): ?>

            <div class="auth-erreur" role="alert">
                <?= h($erreur) ?>
            </div>

        <?php endif; ?>

        <div id="erreur-token"
             class="auth-erreur"
             role="alert"
             hidden>
            <?= h(t('recuperation.lien_invalide')) ?>
        </div>

        <form method="post"
              id="form-reset"
              action="/reinitialisation_mdp.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="langue"
                   value="<?= h($languePage) ?>">

            <input type="hidden"
                   id="token"
                   name="token"
                   value="<?= h($token) ?>">

            <div class="auth-champ">

                <label for="mot_de_passe">
                    <?= h(t('recuperation.nouveau')) ?>
                </label>

                <div class="auth-mot-de-passe">

                    <input type="password"
                           id="mot_de_passe"
                           name="mot_de_passe"
                           autocomplete="new-password"
                           minlength="12"
                           maxlength="72"
                           required>

                    <button type="button"
                            class="auth-afficher-mdp"
                            data-champ="mot_de_passe"
                            data-afficher="<?= h(t('recuperation.afficher')) ?>"
                            data-masquer="<?= h(t('recuperation.masquer')) ?>">
                        <?= h(t('recuperation.afficher')) ?>
                    </button>

                </div>

            </div>

            <div class="auth-champ">

                <label for="confirmation">
                    <?= h(t('recuperation.confirmation')) ?>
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
                            data-afficher="<?= h(t('recuperation.afficher')) ?>"
                            data-masquer="<?= h(t('recuperation.masquer')) ?>">
                        <?= h(t('recuperation.afficher')) ?>
                    </button>

                </div>

            </div>

            <button type="submit"
                    class="auth-bouton"
                    id="bouton-reset"
                    disabled>
                <?= h(t('recuperation.modifier')) ?>
            </button>

        </form>

        <noscript>
            <p class="auth-erreur">
                <?= h(t('recuperation.javascript')) ?>
            </p>
        </noscript>

        <script>
        const champToken = document.getElementById('token');

        const fragment = new URLSearchParams(
            window.location.hash.substring(1)
        );

        if (fragment.has('token')) {

            champToken.value = fragment.get('token');

            // Suppression du jeton de la barre d'adresse

            history.replaceState(
                null,
                '',
                window.location.pathname
            );
        }

        if (/^[a-f0-9]{64}$/.test(champToken.value)) {

            document.getElementById('bouton-reset')
                .disabled = false;

        } else {

            document.getElementById('erreur-token')
                .hidden = false;

            document.getElementById('form-reset')
                .hidden = true;
        }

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

    <?php endif; ?>

    <div class="auth-liens">
        <a href="/login.php"><?= h(t('recuperation.retour')) ?></a>
    </div>

    <?php if (!$succes): ?>

        <div class="auth-liens">
            <a href="/mot_de_passe_oublie.php">
                <?= h(t('recuperation.nouveau_lien')) ?>
            </a>
        </div>

    <?php endif; ?>

    <div class="auth-securite">
        <?= h(t('recuperation.https')) ?>
    </div>

</section>

<?php
require __DIR__ . '/../includes/footer.php';

// Rétablissement de la langue initiale si la session existe encore.
// Après une réinitialisation réussie, la session a été détruite.
if (session_status() === PHP_SESSION_ACTIVE) {
    if ($langueSessionExistait) {
        $_SESSION['langue'] = $langueSessionInitiale;
    } else {
        unset($_SESSION['langue']);
    }
}
