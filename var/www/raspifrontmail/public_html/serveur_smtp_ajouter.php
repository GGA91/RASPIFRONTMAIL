<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/routage_smtp.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('routage_smtp.ajouter');
$actualisationAuto = false;

$description = '';
$serveur = '';
$port = '25';
$actif = true;

$erreur = '';
$simulation = null;
$jetonConfirmation = '';

$cleSession = 'routage_smtp_ajout';


if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit(t('routage_smtp.csrf'));
    }

    $action = $_POST['action'] ?? '';

    try {

        if ($action === 'simuler') {

            unset($_SESSION[$cleSession]);

            $description = is_string(
                $_POST['description'] ?? null
            )
                ? trim($_POST['description'])
                : '';

            $serveur = is_string(
                $_POST['serveur'] ?? null
            )
                ? strtolower(trim($_POST['serveur']))
                : '';

            $port = is_string(
                $_POST['port'] ?? null
            )
                ? trim($_POST['port'])
                : '';

            $actif =
                ($_POST['actif'] ?? '') === '1';

            if (
                $description === ''
                || strlen($description) > 200
                || preg_match('/[\x00-\x1F\x7F]/', $description)
            ) {
                throw new InvalidArgumentException(
                    'Description du serveur invalide.'
                );
            }

            $ipv4 = filter_var(
                $serveur,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_IPV4
            );

            $dns = filter_var(
                $serveur,
                FILTER_VALIDATE_DOMAIN,
                FILTER_FLAG_HOSTNAME
            );

            if (
                strlen($serveur) > 253
                || (
                    $ipv4 === false
                    && (
                        $dns === false
                        || !str_contains($serveur, '.')
                    )
                )
            ) {
                throw new InvalidArgumentException(
                    'Adresse IPv4 ou nom DNS invalide.'
                );
            }

            $portValide = filter_var(
                $port,
                FILTER_VALIDATE_INT,
                [
                    'options' => [
                        'min_range' => 1,
                        'max_range' => 65535
                    ]
                ]
            );

            if ($portValide === false) {
                throw new InvalidArgumentException(
                    'Le port SMTP doit être compris entre 1 et 65535.'
                );
            }

            $demande = [
                'action' => 'ajouter-serveur',
                'serveur' => [
                    'description' => $description,
                    'serveur' => $serveur,
                    'port' => $portValide,
                    'actif' => $actif
                ]
            ];

            $simulation = simulerRoutageSMTP(
                $demande
            );

            $jetonConfirmation = bin2hex(
                random_bytes(32)
            );

            $_SESSION[$cleSession] = [
                'jeton' => $jetonConfirmation,
                'expiration' => time() + 300,
                'utilisateur' => (int) $_SESSION['utilisateur_id'],
                'demande' => $demande
            ];

            journalRoutageSMTP(
                'Simulation ajout serveur SMTP : '
                . $serveur . ':' . $portValide
            );

        } elseif ($action === 'confirmer') {

            $attente = $_SESSION[$cleSession] ?? null;

            unset($_SESSION[$cleSession]);

            $jeton = $_POST['confirmation'] ?? null;

            if (
                !is_array($attente)
                || !is_string($jeton)
                || !hash_equals($attente['jeton'], $jeton)
                || $attente['expiration'] < time()
                || $attente['utilisateur']
                    !== (int) $_SESSION['utilisateur_id']
            ) {
                throw new RuntimeException(
                    'Confirmation invalide ou expirée. '
                    . 'Veuillez recommencer la simulation.'
                );
            }

            $demande = $attente['demande'];

            if (
                ($demande['action'] ?? null)
                !== 'ajouter-serveur'
            ) {
                throw new RuntimeException(
                    'Demande de confirmation invalide.'
                );
            }

            journalRoutageSMTP(
                'Demande ajout serveur SMTP : '
                . $demande['serveur']['serveur']
            );

            $resultat = appliquerRoutageSMTP(
                $demande
            );

            if (
                ($resultat['succes'] ?? false) !== true
                || ($resultat['configuration_modifiee'] ?? false)
                    !== true
            ) {
                throw new RuntimeException(
                    'Ajout du serveur non confirmé par le moteur.'
                );
            }

            journalRoutageSMTP(
                'Serveur SMTP ajouté : '
                . ($resultat['identifiant'] ?? 'Inconnu')
            );

            $_SESSION['message_routage_smtp'] =
                t('routage_smtp.ajout_ok', ['id' => $resultat['identifiant'] ?? '']);

            header(
                'Location: /serveurs_smtp.php',
                true,
                303
            );

            exit;

        } elseif ($action === 'annuler') {

            unset($_SESSION[$cleSession]);

            header(
                'Location: /serveurs_smtp.php',
                true,
                303
            );

            exit;

        } else {

            throw new InvalidArgumentException(
                'Action non autorisée.'
            );
        }

    } catch (Throwable $e) {

        unset($_SESSION[$cleSession]);

        $simulation = null;

        journalRoutageSMTP(
            'Échec ajout serveur SMTP : '
            . $e->getMessage(),
            LOG_ERR
        );

        $erreur = $e instanceof ErreurMoteurRoutageSMTP
        ? traduireErreurMoteurRoutageSMTP($e)
        : ($e instanceof InvalidArgumentException ? traduireErreurRoutageSMTP($e->getMessage())
            : t('routage_smtp.operation_impossible'));
    }

} else {

    unset($_SESSION[$cleSession]);
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('routage_smtp.ajouter_titre')) ?></h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>


<?php if ($simulation === null): ?>

    <div class="carte formulaire-domaine">

        <form method="post"
              action="/serveur_smtp_ajouter.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="action"
                   value="simuler">

            <label for="description">
                <?= h(t('routage_smtp.description_serveur')) ?>
            </label>

            <input type="text"
                   id="description"
                   name="description"
                   value="<?= h($description) ?>"
                   maxlength="200"
                   placeholder="<?= h(t('routage_smtp.exemple')) ?>"
                   required
                   autofocus>

            <label for="serveur">
                <?= h(t('routage_smtp.adresse')) ?>
            </label>

            <input type="text"
                   id="serveur"
                   name="serveur"
                   value="<?= h($serveur) ?>"
                   maxlength="253"
                   autocomplete="off"
                   spellcheck="false"
                   required>

            <label for="port">
                <?= h(t('routage_smtp.port_smtp')) ?>
            </label>

            <input type="number"
                   id="port"
                   name="port"
                   min="1"
                   max="65535"
                   value="<?= h($port) ?>"
                   required>

            <label class="confirmation-suppression">

                <input type="checkbox"
                       name="actif"
                       value="1"
                       <?= $actif ? 'checked' : '' ?>>

                <?= h(t('routage_smtp.activer_serveur')) ?>

            </label>

            <div class="information">

                <?= h(t('routage_smtp.info_ajout')) ?>

            </div>

            <div class="actions-domaines">

                <button type="submit"
                        class="bouton-domaine">

                    <?= h(t('routage_smtp.simuler_ajout')) ?>

                </button>

                <a href="/serveurs_smtp.php"
                   class="bouton-annuler">

                    <?= h(t('routage_smtp.annuler')) ?>

                </a>

            </div>

        </form>

    </div>

<?php else: ?>

    <div class="confirmation-domaine">

        <?= h(t('routage_smtp.simulation_ok')) ?>

    </div>

    <div class="carte formulaire-domaine">

        <h3><?= h(t('routage_smtp.confirmation_ajout')) ?></h3>

        <table class="table-domaines">

            <tbody>

                <tr>
                    <th><?= h(t('routage_smtp.description')) ?></th>
                    <td><?= h($description) ?></td>
                </tr>

                <tr>
                    <th><?= h(t('routage_smtp.serveur')) ?></th>
                    <td><?= h($serveur) ?></td>
                </tr>

                <tr>
                    <th><?= h(t('routage_smtp.port')) ?></th>
                    <td><?= h($port) ?></td>
                </tr>

                <tr>
                    <th><?= h(t('routage_smtp.etat')) ?></th>
                    <td>
                        <?= $actif ? t('routage_smtp.actif') : t('routage_smtp.inactif') ?>
                    </td>
                </tr>

                <tr>
                    <th><?= h(t('routage_smtp.transport')) ?></th>
                    <td>
                        <?= h(
                            'smtp:[' . $serveur . ']:' . $port
                        ) ?>
                    </td>
                </tr>

                <tr>
                    <th><?= h(t('routage_smtp.domaines_affectes')) ?></th>
                    <td>0</td>
                </tr>

            </tbody>

        </table>

        <div class="information">

            <?= h(t('routage_smtp.info_confirmation_ajout')) ?>

        </div>

        <form method="post"
              action="/serveur_smtp_ajouter.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="confirmation"
                   value="<?= h($jetonConfirmation) ?>">

            <div class="actions-domaines">

                <button type="submit"
                        name="action"
                        value="confirmer"
                        class="bouton-domaine">

                    <?= h(t('routage_smtp.confirmer_ajout')) ?>

                </button>

                <button type="submit"
                        name="action"
                        value="annuler"
                        class="bouton-annuler">

                    <?= h(t('routage_smtp.annuler')) ?>

                </button>

            </div>

        </form>

    </div>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
