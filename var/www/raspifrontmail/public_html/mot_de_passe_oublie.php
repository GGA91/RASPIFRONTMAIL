<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/smtp_sortant.php';

$actualisationAuto = false;
$afficherMenu = false;

const MAX_DEMANDES_RESET = 5;

header('Cache-Control: no-store');
header('Referrer-Policy: no-referrer');

demarrerSession();
$titre = t('recuperation.titre_oublie');

$email = '';
$erreur = '';
$succes = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = is_string($_POST['email'] ?? null)
        ? strtolower(trim($_POST['email']))
        : '';

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

        $erreur = t('recuperation.session_invalide');

    } elseif (
        strlen($email) > 255
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
    ) {

        $erreur = t('recuperation.email_invalide');

    } else {

        $pdo = null;
        $verrou = false;
        $token = null;
        $destinataire = null;
        $langueCourrier = langueCourante();
        $utilisateurId = null;
        $urlPublique = null;

        try {

            // Valider l'URL publique avant toute création de jeton.
            $urlPublique = urlSite();

            $pdo = connexionDB();

            // Verrou commun aux opérations de sécurité

            $verrou = (int) $pdo->query("
                SELECT GET_LOCK('frontmail_auth_reset', 5)
            ")->fetchColumn() === 1;

            if (!$verrou) {
                throw new RuntimeException(
                    'Verrou de réinitialisation indisponible'
                );
            }

            // Nombre de demandes par adresse IP

            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM journal_connexions
                WHERE evenement = 'demande_reset'
                AND adresse_ip = :ip
                AND date_evenement >=
                    UTC_TIMESTAMP() - INTERVAL 1 HOUR
            ");

            $stmt->execute(['ip' => adresseIP()]);

            $nombreIP = (int) $stmt->fetchColumn();

            // Nombre de demandes par adresse e-mail

            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM journal_connexions
                WHERE evenement = 'demande_reset'
                AND email = :email
                AND date_evenement >=
                    UTC_TIMESTAMP() - INTERVAL 1 HOUR
            ");

            $stmt->execute(['email' => $email]);

            $nombreEmail = (int) $stmt->fetchColumn();

            if (
                $nombreIP >= MAX_DEMANDES_RESET
                || $nombreEmail >= MAX_DEMANDES_RESET
            ) {

                journalConnexion(
                    null,
                    $email,
                    'blocage_reset'
                );

            } else {

                // Recherche du compte actif

                $stmt = $pdo->prepare("
                    SELECT id, email, langue
                    FROM utilisateurs
                    WHERE email = :email
                    AND actif = 1
                    LIMIT 1
                ");

                $stmt->execute(['email' => $email]);

                $utilisateur = $stmt->fetch(PDO::FETCH_ASSOC);

                $utilisateurId = $utilisateur
                    ? (int) $utilisateur['id']
                    : null;

                journalConnexion(
                    $utilisateurId,
                    $email,
                    'demande_reset'
                );

                if ($utilisateur) {

                    $pdo->beginTransaction();

                    // Suppression des anciens jetons non utilisés

                    $stmt = $pdo->prepare("
                        DELETE FROM reinitialisation_mdp
                        WHERE utilisateur_id = :id
                        AND date_utilisation IS NULL
                    ");

                    $stmt->execute([
                        'id' => $utilisateurId
                    ]);

                    // Génération du nouveau jeton

                    $token = bin2hex(random_bytes(32));

                    $tokenHash = hash('sha256', $token);

                    $stmt = $pdo->prepare("
                        INSERT INTO reinitialisation_mdp (
                            utilisateur_id,
                            token_hash,
                            adresse_ip,
                            date_creation,
                            date_expiration
                        ) VALUES (
                            :id,
                            :token,
                            :ip,
                            UTC_TIMESTAMP(),
                            UTC_TIMESTAMP() + INTERVAL 15 MINUTE
                        )
                    ");

                    $stmt->execute([
                        'id'    => $utilisateurId,
                        'token' => $tokenHash,
                        'ip'    => adresseIP()
                    ]);

                    $pdo->commit();

                    $destinataire = $utilisateur['email'];
                    $preference = $utilisateur['langue'] ?? null;
                    if (is_string($preference) && langueValide($preference)) {
                        $langueCourrier = $preference;
                    }
                }
            }

        } catch (Throwable $e) {

            if ($pdo instanceof PDO && $pdo->inTransaction()) {
                $pdo->rollBack();
            }

            $token = null;
            $destinataire = null;

            error_log(
                'RASPIFRONTMAIL demande reset : '
                . $e->getMessage()
            );

        } finally {

            if ($verrou && $pdo instanceof PDO) {
                $pdo->query("
                    SELECT RELEASE_LOCK('frontmail_auth_reset')
                ");
            }
        }

        // Expédition du message par Postfix local

        if (
            $urlPublique !== null
            && $token !== null
            && $destinataire !== null
            && filter_var($destinataire, FILTER_VALIDATE_EMAIL)
        ) {

            $lien = $urlPublique
                . '/reinitialisation_mdp.php?langue='
                . rawurlencode($langueCourrier)
                . '#token='
                . $token;

            $sujet = t('recuperation.mail_sujet', [], $langueCourrier);

            $message = t('recuperation.mail_corps', ['lien' => $lien], $langueCourrier);

            if (!envoyerMessageSMTP(
                $destinataire,
                $sujet,
                $message
            )) {
                error_log(
                    'RASPIFRONTMAIL : echec envoi du mail de reset'
                );
            }
        }

        // Réponse identique, que le compte existe ou non

        $succes =
            t('recuperation.demande_ok');

        $email = '';
    }
}

require __DIR__ . '/../includes/header.php';

?>

<section class="auth-carte">

    <h2><?= h(t('recuperation.oublie')) ?></h2>

    <p class="auth-sous-titre">
        <?= h(t('recuperation.consigne_email')) ?>
    </p>

    <?php if ($erreur !== ''): ?>
        <div class="auth-erreur" role="alert">
            <?= h($erreur) ?>
        </div>
    <?php endif; ?>

    <?php if ($succes !== ''): ?>

        <div class="auth-succes" role="status">
            <?= h($succes) ?>
        </div>

    <?php else: ?>

        <form method="post" action="/mot_de_passe_oublie.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <div class="auth-champ">

                <label for="email"><?= h(t('recuperation.email')) ?></label>

                <input type="email"
                       id="email"
                       name="email"
                       value="<?= h($email) ?>"
                       maxlength="255"
                       autocomplete="username"
                       required
                       autofocus>

            </div>

            <button type="submit" class="auth-bouton">
                <?= h(t('recuperation.envoyer')) ?>
            </button>

        </form>

    <?php endif; ?>

    <div class="auth-liens">
        <a href="/login.php"><?= h(t('recuperation.retour')) ?></a>
    </div>

    <div class="auth-securite">
        <?= h(t('recuperation.validite')) ?>
    </div>

</section>

<?php require __DIR__ . '/../includes/footer.php'; ?>
