<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/auth.php';


$actualisationAuto = false;
$afficherMenu = false;

const MAX_TENTATIVES = 5;

header('Cache-Control: no-store');

demarrerSession();

// Utilisateur déjà authentifié

if (utilisateurConnecte()) {
    header('Location: /index.php');
    exit;
}

demarrerSession();

$preferenceLangue = $_SESSION['preference_langue'] ?? 'auto';
if ($preferenceLangue !== 'auto' && !langueValide($preferenceLangue)) {
    $preferenceLangue = 'auto';
}
definirLangue($preferenceLangue === 'auto' ? detecterLangueNavigateur() : $preferenceLangue);
$_SESSION['preference_langue'] = $preferenceLangue;
$titre = t('connexion.titre_page');

$email = '';
$erreur = '';

// Traitement du formulaire

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    $email = is_string($_POST['email'] ?? null)
        ? strtolower(trim($_POST['email']))
        : '';

    $motDePasse = is_string($_POST['mot_de_passe'] ?? null)
        ? $_POST['mot_de_passe']
        : '';

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

        $erreur = t('commun.session_invalide');

    } elseif (
        strlen($email) > 255
        || !filter_var($email, FILTER_VALIDATE_EMAIL)
        || $motDePasse === ''
        || strlen($motDePasse) > 1024
    ) {

        $erreur = t('connexion.identifiants_incorrects');

    } else {

        $pdo = null;
        $verrou = false;
        $connexionReussie = false;

        try {

            $pdo = connexionDB();

            // Sérialisation des tentatives de connexion

            $verrou = (int) $pdo->query("
                SELECT GET_LOCK('frontmail_auth_login', 5)
            ")->fetchColumn() === 1;

            if (!$verrou) {
                throw new RuntimeException(
                    'Verrou authentification indisponible'
                );
            }

            // Recherche de l'utilisateur

            $stmt = $pdo->prepare("
                SELECT id, email, mot_de_passe,
                       nom, role, langue, actif, version_session
                FROM utilisateurs
                WHERE email = :email
                LIMIT 1
            ");

            $stmt->execute(['email' => $email]);

            $utilisateur = $stmt->fetch(PDO::FETCH_ASSOC);

            $utilisateurId = $utilisateur
                ? (int) $utilisateur['id']
                : null;

            // Tentatives échouées durant les 15 dernières minutes

            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM tentatives_connexion
                WHERE adresse_ip = :ip
                AND date_tentative >=
                    UTC_TIMESTAMP() - INTERVAL 15 MINUTE
            ");

            $stmt->execute(['ip' => adresseIP()]);

            $tentativesIP = (int) $stmt->fetchColumn();

            $stmt = $pdo->prepare("
                SELECT COUNT(*)
                FROM tentatives_connexion
                WHERE email = :email
                AND date_tentative >=
                    UTC_TIMESTAMP() - INTERVAL 15 MINUTE
            ");

            $stmt->execute(['email' => $email]);

            $tentativesEmail = (int) $stmt->fetchColumn();

            if (
                $tentativesIP >= MAX_TENTATIVES
                || $tentativesEmail >= MAX_TENTATIVES
            ) {

                journalConnexion(
                    $utilisateurId,
                    $email,
                    'blocage'
                );

                $erreur = t('connexion.connexion_bloquee', ['minutes' => 15]);

            } else {

                // Vérification du mot de passe

                // Hash factice si le compte n'existe pas

                $hash = $utilisateur['mot_de_passe']
                    ?? '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

                $motDePasseValide = password_verify(
                    $motDePasse,
                    $hash
                );

                if (
                    $utilisateur
                    && (int) $utilisateur['actif'] === 1
                    && $motDePasseValide
                ) {

                    // Mise à jour de la dernière connexion

                    $stmt = $pdo->prepare("
                        UPDATE utilisateurs
                        SET derniere_connexion = UTC_TIMESTAMP()
                        WHERE id = :id
                    ");

                    $stmt->execute([
                        'id' => $utilisateurId
                    ]);

                    // Suppression des échecs de ce compte
                    // provenant de cette adresse IP

                    $stmt = $pdo->prepare("
                        DELETE FROM tentatives_connexion
                        WHERE email = :email
                        AND adresse_ip = :ip
                    ");

                    $stmt->execute([
                        'email' => $email,
                        'ip'    => adresseIP()
                    ]);

                    journalConnexion(
                        $utilisateurId,
                        $email,
                        'connexion'
                    );

                    // Protection contre la fixation de session

                    if (!session_regenerate_id(true)) {
                        throw new RuntimeException(
                            'Impossible de renouveler la session'
                        );
                    }

                    $preferenceConnexion = langueValide($utilisateur['langue'] ?? null)
                        ? $utilisateur['langue'] : $preferenceLangue;
                    $langueConnexion = $preferenceConnexion === 'auto'
                        ? detecterLangueNavigateur() : $preferenceConnexion;

                    $_SESSION = [
                        'langue' => $langueConnexion,
                        'preference_langue' => $preferenceConnexion,
                        'utilisateur_id' => $utilisateurId,
                        'email' => $utilisateur['email'],
                        'nom' => $utilisateur['nom'],
                        'role' => $utilisateur['role'],
                        'version_session' =>
                            (int) $utilisateur['version_session'],
                        'debut_session' => time(),
                        'derniere_activite' => time(),
                        'csrf_token' => bin2hex(random_bytes(32))
                    ];

                    $connexionReussie = true;

                } else {

                    // Enregistrement de l'échec

                    $stmt = $pdo->prepare("
                        INSERT INTO tentatives_connexion (
                            email,
                            adresse_ip,
                            date_tentative
                        ) VALUES (
                            :email,
                            :ip,
                            UTC_TIMESTAMP()
                        )
                    ");

                    $stmt->execute([
                        'email' => $email,
                        'ip'    => adresseIP()
                    ]);

                    journalConnexion(
                        $utilisateurId,
                        $email,
                        'echec'
                    );

                    $erreur =
                        t('connexion.identifiants_incorrects');
                }
            }

        } catch (Throwable $e) {

            error_log(
                'RASPIFRONTMAIL authentification : '
                . $e->getMessage()
            );

            $erreur = t('commun.service_indisponible');

        } finally {

            if ($verrou && $pdo instanceof PDO) {
                $pdo->query("
                    SELECT RELEASE_LOCK('frontmail_auth_login')
                ");
            }
        }

        if ($connexionReussie) {
            header('Location: /index.php', true, 303);
            exit;
        }
    }
}

require __DIR__ . '/../includes/header.php';

?>

<section class="auth-carte">

    <form method="post" action="/langue.php" class="auth-langue" id="form-langue">
        <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
        <label for="langue"><?= h(t('commun.langue')) ?></label>
        <select name="langue" id="langue">
            <option value="auto" <?= $preferenceLangue === 'auto' ? 'selected' : '' ?>><?= h(t('connexion.langue_automatique')) ?></option>
            <?php foreach (languesDisponibles() as $code => $configuration): ?>
                <option value="<?= h($code) ?>" <?= $preferenceLangue === $code ? 'selected' : '' ?>><?= h($configuration['nom']) ?></option>
            <?php endforeach; ?>
        </select>
        <button type="submit" id="appliquer-langue"><?= h(t('connexion.appliquer_langue')) ?></button>
    </form>

    <h2><?= h(t('connexion.titre')) ?></h2>

    <p class="auth-sous-titre">
        <?= h(t('connexion.sous_titre')) ?>
    </p>

    <?php if ($erreur !== ''): ?>

        <div class="auth-erreur" role="alert">
            <?= h($erreur) ?>
        </div>

    <?php endif; ?>

    <form method="post" action="/login.php">

        <input type="hidden"
               name="csrf_token"
               value="<?= h(jetonCSRF()) ?>">

        <div class="auth-champ">

            <label for="email">
                <?= h(t('connexion.email')) ?>
            </label>

            <input type="email"
                   id="email"
                   name="email"
                   value="<?= h($email) ?>"
                   maxlength="255"
                   autocomplete="username"
                   required
                   autofocus>

        </div>

        <div class="auth-champ">

            <label for="mot_de_passe">
                <?= h(t('connexion.mot_de_passe')) ?>
            </label>

            <div class="auth-mot-de-passe">

                <input type="password"
                       id="mot_de_passe"
                       name="mot_de_passe"
                       autocomplete="current-password"
                       required>

                <button type="button"
                        id="afficher-mdp"
                        class="auth-afficher-mdp"
                        data-afficher="<?= h(t('commun.afficher')) ?>"
                        data-masquer="<?= h(t('commun.masquer')) ?>"
                        aria-controls="mot_de_passe" aria-pressed="false">
                    <?= h(t('commun.afficher')) ?>
                </button>

            </div>

        </div>

        <button type="submit" class="auth-bouton">
            <?= h(t('connexion.se_connecter')) ?>
        </button>

    </form>

    <div class="auth-liens">
        <a href="/mot_de_passe_oublie.php">
            <?= h(t('connexion.mot_de_passe_oublie')) ?>
        </a>
    </div>

    <div class="auth-securite">
        <?= h(t('connexion.connexion_securisee')) ?>
    </div>

</section>

<script>
const formulaireLangue = document.getElementById('form-langue');
const selectLangue = document.getElementById('langue');
selectLangue.addEventListener('change', function () {
    formulaireLangue.requestSubmit();
});
document.getElementById('appliquer-langue').hidden = true;

const bouton = document.getElementById('afficher-mdp');
const champ = document.getElementById('mot_de_passe');

bouton.addEventListener('click', function () {
    const visible = champ.type === 'password';

    champ.type = visible ? 'text' : 'password';
    bouton.textContent = visible ? bouton.dataset.masquer : bouton.dataset.afficher;
    bouton.setAttribute('aria-pressed', String(visible));
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
