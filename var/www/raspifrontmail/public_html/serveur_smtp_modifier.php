<?php
declare(strict_types=1);

/* RASPIFRONTMAIL - Modification d'un serveur SMTP - version 1.0 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/routage_smtp.php';
exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('routage_smtp.modifier');
$actualisationAuto = false;
$id = $_GET['id'] ?? '';
if (!is_string($id) || !preg_match('/\Asrv[0-9]+\z/', $id)) {
    http_response_code(400);
    exit(t('routage_smtp.id_invalide'));
}
$url = '/serveur_smtp_modifier.php?id=' . rawurlencode($id);
$cle = 'routage_smtp_modification_' . $id;
$erreur = '';
$simulation = null;
$ancien = null;
$nouveau = null;
$jeton = '';
$domaines = [];
$destinataires = [];
$utilisateur = (int) $_SESSION['utilisateur_id'];

function empreinteConfigurationSMTP(array $configuration): string
{
    return hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verifierCSRF($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit(t('routage_smtp.csrf'));
    }
    $etat = consulterRoutageSMTP();
    if ($etat['transaction_presente']) {
        throw new RuntimeException('Transaction en attente de récupération.');
    }
    $configuration = $etat['configuration'];
    $ancien = $configuration['serveurs'][$id] ?? null;
    if (!is_array($ancien)) {
        throw new InvalidArgumentException('Serveur SMTP inconnu.');
    }
    $nouveau = $ancien;
    $domaines = domainesServeurSMTP($configuration, $id);
    $destinataires = destinatairesServeurSMTP($configuration, $id);
    $empreinte = empreinteConfigurationSMTP($configuration);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $action = $_POST['action'] ?? '';
        if ($action === 'annuler') {
            unset($_SESSION[$cle]);
            header('Location: /serveurs_smtp.php', true, 303);
            exit;
        } elseif ($action === 'simuler') {
            unset($_SESSION[$cle]);
            foreach (['description', 'serveur', 'port'] as $champ) {
                if (!is_string($_POST[$champ] ?? null)) {
                    throw new InvalidArgumentException('Paramètres invalides.');
                }
            }
            $nouveau['description'] = trim($_POST['description']);
            $nouveau['serveur'] = strtolower(trim($_POST['serveur']));
            $nouveau['port'] = trim($_POST['port']);
            if ($nouveau['description'] === '' || strlen($nouveau['description']) > 200 || preg_match('/[\x00-\x1F\x7F]/', $nouveau['description'])) {
                throw new InvalidArgumentException('Description invalide.');
            }
            $nom = $nouveau['serveur'];
            if (strlen($nom) > 253 || (!filter_var($nom, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && (!str_contains($nom, '.') || !filter_var($nom, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)))) {
                throw new InvalidArgumentException('Adresse IPv4 ou nom DNS invalide.');
            }
            $port = filter_var($nouveau['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
            if ($port === false) {
                throw new InvalidArgumentException('Port SMTP invalide.');
            }
            $nouveau['port'] = $port;
            if ($nouveau === $ancien) {
                throw new InvalidArgumentException('Aucune modification demandée.');
            }
            $demande = ['action' => 'modifier-serveur', 'identifiant' => $id, 'serveur' => $nouveau];
            $simulation = simulerRoutageSMTP($demande);
            if (!is_array($simulation['transports_proposes'] ?? null) || !is_array($simulation['modifications_transport'] ?? null)) {
                throw new RuntimeException('Réponse de simulation incomplète.');
            }
            $jeton = bin2hex(random_bytes(32));
            $_SESSION[$cle] = ['jeton' => $jeton, 'expiration' => time()+300, 'utilisateur' => $utilisateur, 'empreinte' => $empreinte, 'demande' => $demande];
            journalRoutageSMTP('Simulation modification serveur SMTP : ' . $id);
        } elseif ($action === 'confirmer') {
            $attente = $_SESSION[$cle] ?? null;
            unset($_SESSION[$cle]);
            $confirmation = $_POST['confirmation'] ?? null;
            if (!is_array($attente) || !is_string($confirmation) || !hash_equals($attente['jeton'], $confirmation) || $attente['expiration'] < time() || $attente['utilisateur'] !== $utilisateur) {
                throw new InvalidArgumentException('Confirmation invalide ou expirée. Recommencez la simulation.');
            }
            if (!hash_equals($attente['empreinte'], $empreinte)) {
                throw new InvalidArgumentException('La configuration a changé. Recommencez la simulation.');
            }
            $demande = $attente['demande'];
            if ($demande['action'] !== 'modifier-serveur' || $demande['identifiant'] !== $id || $demande['serveur']['actif'] !== $ancien['actif']) {
                throw new RuntimeException('Demande de confirmation incohérente.');
            }
            journalRoutageSMTP('Demande modification serveur SMTP : ' . $id);
            $application = appliquerRoutageSMTP($demande);
            if (($application['succes'] ?? false) !== true || ($application['configuration_modifiee'] ?? false) !== true) {
                throw new RuntimeException('Modification non confirmée par le moteur.');
            }
            journalRoutageSMTP('Serveur SMTP modifié : ' . $id);
            $_SESSION['message_routage_smtp'] = t('routage_smtp.modification_ok', ['id'=>$id]);
            header('Location: /serveurs_smtp.php', true, 303);
            exit;
        } else {
            throw new InvalidArgumentException('Action non autorisée.');
        }
    } else {
        unset($_SESSION[$cle]);
    }
} catch (Throwable $e) {
    unset($_SESSION[$cle]);
    $simulation = null;
    journalRoutageSMTP('Échec modification serveur SMTP ' . $id . ' : ' . $e->getMessage(), LOG_ERR);
    $erreur = $e instanceof ErreurMoteurRoutageSMTP
        ? traduireErreurMoteurRoutageSMTP($e)
        : ($e instanceof InvalidArgumentException ? traduireErreurRoutageSMTP($e->getMessage()) : t('routage_smtp.operation_impossible'));
}
require __DIR__ . '/../includes/header.php';
?>
<h2><?= h(t('routage_smtp.modifier_titre')) ?></h2>
<?php if ($erreur !== ''): ?>
<div class="alerte"><?= h($erreur) ?></div>
<?php endif; ?>
<?php if ($ancien !== null): ?>
<div class="carte formulaire-domaine">
    <h3><?= h($id) ?> — <?= h($ancien['description']) ?></h3>
    <p><?= h(t('routage_smtp.etat')) ?> : <?= $ancien['actif'] ? t('routage_smtp.actif') : t('routage_smtp.inactif') ?></p>
    <p><?= h(t('routage_smtp.domaines_affectes')) ?> : <?= nombre(count($domaines)) ?> — <?= h(t('routage_smtp.routages')) ?> : <?= nombre(count($destinataires)) ?></p>
    <?php if ($simulation === null): ?>
    <form method="post" action="<?= h($url) ?>">
        <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
        <input type="hidden" name="action" value="simuler">
        <label for="description"><?= h(t('routage_smtp.description_serveur')) ?></label>
        <input type="text" id="description" name="description" maxlength="200" required value="<?= h($nouveau['description']) ?>">
        <label for="serveur"><?= h(t('routage_smtp.adresse')) ?></label>
        <input type="text" id="serveur" name="serveur" maxlength="253" required spellcheck="false" autocomplete="off" value="<?= h($nouveau['serveur']) ?>">
        <label for="port"><?= h(t('routage_smtp.port_smtp')) ?></label>
        <input type="number" id="port" name="port" min="1" max="65535" required value="<?= h((string)$nouveau['port']) ?>">
        <div class="information"><?= h(t('routage_smtp.info_modification')) ?></div>
        <div class="actions-domaines"><button class="bouton-domaine" type="submit"><?= h(t('routage_smtp.simuler_modification')) ?></button> <a class="bouton-annuler" href="/serveurs_smtp.php"><?= h(t('routage_smtp.annuler')) ?></a></div>
    </form>
    <?php else: ?>
    <div class="confirmation-domaine"><?= h(t('routage_smtp.simulation_ok')) ?></div>
    <h3><?= h(t('routage_smtp.confirmation_modification')) ?></h3>
    <table class="table-domaines"><thead><tr><th><?= h(t('routage_smtp.parametre')) ?></th><th><?= h(t('routage_smtp.avant')) ?></th><th><?= h(t('routage_smtp.apres')) ?></th></tr></thead><tbody>
    <?php foreach (['description'=>t('routage_smtp.description'), 'serveur'=>t('routage_smtp.serveur'), 'port'=>t('routage_smtp.port')] as $champ=>$libelle): ?>
    <tr><th><?= h($libelle) ?></th><td><?= h((string)$ancien[$champ]) ?></td><td><?= h((string)$nouveau[$champ]) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <h3><?= h(t('routage_smtp.consequences')) ?></h3>
    <?php if (empty($simulation['modifications_transport'])): ?>
    <p><?= h(t('routage_smtp.aucun_transport')) ?></p>
    <?php else: ?>
    <div class="alerte"><?= h(t('routage_smtp.alerte_transport')) ?></div>
    <table class="table-domaines"><thead><tr><th><?= h(t('routage_smtp.destination')) ?></th><th><?= h(t('routage_smtp.transport_actuel')) ?></th><th><?= h(t('routage_smtp.transport_propose')) ?></th></tr></thead><tbody>
    <?php foreach (array_unique(array_merge(array_keys($etat['transports']), array_keys($simulation['transports_proposes']))) as $destination):
        $avant = $etat['transports'][$destination] ?? '—';
        $apres = $simulation['transports_proposes'][$destination] ?? '—';
        if ($avant === $apres) continue; ?>
        <tr><td><?= h((string)$destination) ?></td><td><?= h($avant) ?></td><td><?= h($apres) ?></td></tr>
    <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
    <div class="information"><?= h(t('routage_smtp.info_confirmation')) ?></div>
    <form method="post" action="<?= h($url) ?>">
        <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
        <input type="hidden" name="confirmation" value="<?= h($jeton) ?>">
        <div class="actions-domaines"><button class="bouton-domaine" name="action" value="confirmer" type="submit"><?= h(t('routage_smtp.confirmer_modification')) ?></button> <button class="bouton-annuler" name="action" value="annuler" type="submit"><?= h(t('routage_smtp.annuler')) ?></button></div>
    </form>
    <?php endif; ?>
</div>
<?php else: ?>
<p><a class="bouton-annuler" href="/serveurs_smtp.php"><?= h(t('routage_smtp.retour')) ?></a></p>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
