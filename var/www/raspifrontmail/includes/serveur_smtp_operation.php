<?php
declare(strict_types=1);
/* RASPIFRONTMAIL - Gestion de l'état et suppression SMTP - 1.0 */
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/fonctions.php';
require_once __DIR__ . '/routage_smtp.php';
exigerAdministrateur();

$id = $_GET['id'] ?? '';
if (!is_string($id) || !preg_match('/\Asrv[0-9]+\z/', $id)) {
    http_response_code(400);
    exit(t('routage_smtp.id_invalide'));
}
$mode = $operationSuppression ? 'suppression' : 'etat';
$url = '/serveur_smtp_' . ($operationSuppression ? 'supprimer' : 'etat') . '.php?id=' . rawurlencode($id);
$cle = 'routage_smtp_' . $mode . '_' . $id;
$titre = 'RASPIFRONTMAIL - ' . ($operationSuppression ? t('routage_smtp.supprimer_titre') : t('routage_smtp.etat_titre'));
$actualisationAuto = false;
$erreur = '';
$serveur = null;
$autorise = false;
$simulation = false;
$jeton = '';
$domaines = $destinataires = [];
$libelle = '';
$utilisateur = (int) $_SESSION['utilisateur_id'];

try {
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($post && (!is_string($_POST['csrf_token'] ?? null) || !verifierCSRF($_POST['csrf_token']))) {
        http_response_code(403);
        exit(t('routage_smtp.csrf'));
    }
    $action = $post ? ($_POST['action'] ?? '') : '';
    if ($post && $action === 'annuler') {
        unset($_SESSION[$cle]);
        header('Location: /serveurs_smtp.php', true, 303);
        exit;
    }
    $etat = consulterRoutageSMTP();
    $configuration = $etat['configuration'];
    $serveur = $configuration['serveurs'][$id] ?? null;
    if (!is_array($serveur)) {
        throw new InvalidArgumentException('Serveur SMTP inconnu.');
    }
    $domaines = domainesServeurSMTP($configuration, $id);
    $destinataires = destinatairesServeurSMTP($configuration, $id);
    $operation = $operationSuppression ? 'supprimer-serveur' : ($serveur['actif'] ? 'desactiver-serveur' : 'activer-serveur');
    $libelle = match ($operation) {
        'supprimer-serveur' => t('routage_smtp.supprimer'),
        'desactiver-serveur' => t('routage_smtp.desactiver'),
        default => t('routage_smtp.activer')
    };
    if ($etat['transaction_presente']) {
        throw new InvalidArgumentException('Transaction en attente de récupération.');
    }
    if ($operation !== 'activer-serveur' && ($domaines || $destinataires)) {
        throw new InvalidArgumentException('Opération interdite : ce serveur SMTP possède encore des affectations.');
    }
    $autorise = true;
    $empreinte = hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
    $demande = ['action' => $operation, 'identifiant' => $id];
    if (!$post) {
        unset($_SESSION[$cle]);
    } elseif ($action === 'simuler') {
        unset($_SESSION[$cle]);
        $resultat = simulerRoutageSMTP($demande);
        if (!is_array($resultat['configuration_proposee'] ?? null) || ($resultat['modifications_transport'] ?? null) !== [] || ($resultat['domaines_ajoutes'] ?? null) !== [] || ($resultat['domaines_supprimes'] ?? null) !== []) {
            throw new RuntimeException('Simulation inattendue : vérifiez les affectations et les transports.');
        }
        $propose = $resultat['configuration_proposee'];
        $attendu = $configuration;
        if ($operationSuppression) {
            unset($attendu['serveurs'][$id]);
        } else {
            $attendu['serveurs'][$id]['actif'] = $operation === 'activer-serveur';
        }
        if ($propose != $attendu) {
            throw new RuntimeException('Configuration proposée inattendue.');
        }
        $jeton = bin2hex(random_bytes(32));
        $_SESSION[$cle] = ['jeton'=>$jeton, 'expiration'=>time()+300, 'utilisateur'=>$utilisateur, 'empreinte'=>$empreinte, 'demande'=>$demande];
        $simulation = true;
        journalRoutageSMTP('Simulation ' . $operation . ' : ' . $id);
    } elseif ($action === 'confirmer') {
        $attente = $_SESSION[$cle] ?? null;
        unset($_SESSION[$cle]);
        $confirmation = $_POST['confirmation'] ?? null;
        if (!is_array($attente) || !is_string($confirmation) || !hash_equals($attente['jeton'], $confirmation) || $attente['expiration'] < time() || $attente['utilisateur'] !== $utilisateur) {
            throw new InvalidArgumentException('Confirmation invalide ou expirée. Recommencez la simulation.');
        }
        if (!hash_equals($attente['empreinte'], $empreinte) || $attente['demande'] !== $demande) {
            throw new InvalidArgumentException('La configuration a changé. Recommencez la simulation.');
        }
        journalRoutageSMTP('Demande ' . $operation . ' : ' . $id);
        $application = appliquerRoutageSMTP($attente['demande']);
        if (($application['succes'] ?? false) !== true || ($application['configuration_modifiee'] ?? false) !== true) {
            throw new RuntimeException('Modification non confirmée par le moteur.');
        }
        journalRoutageSMTP('Opération réussie ' . $operation . ' : ' . $id);
        $_SESSION['message_routage_smtp'] = match ($operation) { 'supprimer-serveur' => t('routage_smtp.supprime_ok', ['id'=>$id]), 'desactiver-serveur' => t('routage_smtp.desactive_ok', ['id'=>$id]), default => t('routage_smtp.active_ok', ['id'=>$id]) };
        header('Location: /serveurs_smtp.php', true, 303);
        exit;
    } else {
        throw new InvalidArgumentException('Action non autorisée.');
    }
} catch (Throwable $e) {
    unset($_SESSION[$cle]);
    $simulation = false;
    journalRoutageSMTP('Échec opération SMTP ' . $mode . ' : ' . $id . ' - ' . $e->getMessage(), LOG_ERR);
    $erreur = $e instanceof ErreurMoteurRoutageSMTP
        ? traduireErreurMoteurRoutageSMTP($e)
        : ($e instanceof InvalidArgumentException ? traduireErreurRoutageSMTP($e->getMessage()) : t('routage_smtp.operation_impossible'));
}
require __DIR__ . '/header.php';
?>
<h2><?= h($libelle !== '' ? match ($operation) { 'supprimer-serveur' => t('routage_smtp.supprimer_titre'), 'desactiver-serveur' => t('routage_smtp.desactiver_titre'), default => t('routage_smtp.activer_titre') } : t('routage_smtp.gestion')) ?></h2>
<?php if ($erreur !== ''): ?><div class="alerte"><?= h($erreur) ?></div><?php endif; ?>
<?php if (is_array($serveur)): ?>
<div class="carte formulaire-domaine">
    <h3><?= h($id) ?> — <?= h($serveur['description']) ?></h3>
    <table class="table-domaines"><tbody>
        <tr><th><?= h(t('routage_smtp.serveur')) ?></th><td><?= h($serveur['serveur']) ?></td></tr>
        <tr><th><?= h(t('routage_smtp.port')) ?></th><td><?= h((string)$serveur['port']) ?></td></tr>
        <tr><th><?= h(t('routage_smtp.etat')) ?></th><td><?= $serveur['actif'] ? t('routage_smtp.actif') : t('routage_smtp.inactif') ?></td></tr>
        <tr><th><?= h(t('routage_smtp.domaines_affectes')) ?></th><td><?= nombre(count($domaines)) ?></td></tr>
        <tr><th><?= h(t('routage_smtp.routages')) ?></th><td><?= nombre(count($destinataires)) ?></td></tr>
    </tbody></table>
    <?php if ($domaines || $destinataires): ?>
    <p><?= h(t('routage_smtp.affectations')) ?> : <?= h(implode(', ', array_merge($domaines, $destinataires))) ?></p>
    <?php endif; ?>
    <?php if ($autorise): ?>
        <?php if ($simulation): ?>
            <div class="confirmation-domaine"><?= h(t('routage_smtp.simulation_ok')) ?></div>
            <p><?= $operationSuppression ? t('routage_smtp.sera_supprime') : ($serveur['actif'] ? t('routage_smtp.sera_inactif') : t('routage_smtp.sera_actif')) ?></p>
            <div class="information"><?= h(t('routage_smtp.info_etat')) ?></div>
        <?php else: ?>
            <div class="information"><?= $operationSuppression ? t('routage_smtp.info_suppression') : t('routage_smtp.info_activation') ?></div>
        <?php endif; ?>
        <form method="post" action="<?= h($url) ?>">
            <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
            <?php if ($simulation): ?><input type="hidden" name="confirmation" value="<?= h($jeton) ?>"><?php endif; ?>
            <div class="actions-domaines">
                <button class="bouton-domaine" type="submit" name="action" value="<?= $simulation ? 'confirmer' : 'simuler' ?>"><?= h(($simulation ? t('routage_smtp.confirmer_prefixe') : t('routage_smtp.simuler_prefixe')) . $libelle) ?></button>
                <button class="bouton-annuler" type="submit" name="action" value="annuler"><?= h(t('routage_smtp.annuler')) ?></button>
            </div>
        </form>
    <?php else: ?>
        <p><a class="bouton-annuler" href="/serveurs_smtp.php"><?= h(t('routage_smtp.retour')) ?></a></p>
    <?php endif; ?>
</div>
<?php else: ?>
<p><a class="bouton-annuler" href="/serveurs_smtp.php"><?= h(t('routage_smtp.retour')) ?></a></p>
<?php endif; ?>
<?php require __DIR__ . '/footer.php'; ?>
