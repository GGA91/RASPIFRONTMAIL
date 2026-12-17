<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/fonctions.php';
require_once __DIR__ . '/routage_smtp.php';
require_once __DIR__ . '/diagnostic_smtp.php';
exigerAdministrateur();
$libelles = ['ajouter-domaine'=>t('domaines.ajouter'),'affecter-domaine'=>t('domaines.affecter'),'supprimer-domaine'=>t('domaines.supprimer_titre')];
if (!isset($libelles[$operationDomaine])) { http_response_code(400); exit; }
$ajout = $operationDomaine === 'ajouter-domaine';
$suppression = $operationDomaine === 'supprimer-domaine';
$titre = 'RASPIFRONTMAIL - ' . $libelles[$operationDomaine];
$actualisationAuto = false;
$domaine = $ajout ? '' : ($_GET['domaine'] ?? '');
if (!is_string($domaine)) { http_response_code(400); exit; }
$url = $_SERVER['SCRIPT_NAME'] . ($ajout ? '' : '?domaine=' . rawurlencode($domaine));
$cle = 'routage_domaine_' . $operationDomaine . '_' . $domaine;
$erreur = ''; $simulation = null; $serveurs = []; $id = ''; $jeton = ''; $avertissement = ''; $diagnostic = null; $etat = null; $pret = false;
function domaineValideRoutage(string $d): bool {
    return strlen($d) <= 253 && str_contains($d,'.') && filter_var($d,FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME) !== false;
}
function empreinteDomaineRoutage(array $c): string { return hash('sha256',json_encode($c,JSON_THROW_ON_ERROR)); }
try {
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    if ($post && (!is_string($_POST['csrf_token'] ?? null) || !verifierCSRF($_POST['csrf_token']))) { http_response_code(403); exit(t('domaines.csrf')); }
    $etat = consulterRoutageSMTP();
    if ($etat['transaction_presente']) { throw new RuntimeException('Transaction en attente de récupération.'); }
    $c = $etat['configuration']; $serveurs = $c['serveurs'];
    if (!$ajout && (!domaineValideRoutage($domaine) || !isset($c['domaines'][$domaine]))) { throw new InvalidArgumentException('Domaine inconnu.'); }
    $id = $c['domaines'][$domaine] ?? '';
    $pret = true;
    if ($post) {
        $action = $_POST['action'] ?? '';
        if ($action === 'annuler') { unset($_SESSION[$cle]); header('Location: /domaines.php',true,303); exit; }
        if ($action === 'simuler') {
            unset($_SESSION[$cle]);
            if ($ajout) { $domaine = is_string($_POST['domaine'] ?? null) ? strtolower(trim($_POST['domaine'])) : ''; }
            if (!domaineValideRoutage($domaine)) { throw new InvalidArgumentException('Nom de domaine invalide.'); }
            $demande = ['action'=>$operationDomaine,'domaine'=>$domaine];
            if (!$suppression) {
                $id = $_POST['identifiant'] ?? '';
                if (!is_string($id) || !isset($serveurs[$id]) || !$serveurs[$id]['actif']) { throw new InvalidArgumentException('Sélectionnez un serveur actif.'); }
                $demande['identifiant'] = $id;
                if (!$ajout && $c['domaines'][$domaine] === $id) { throw new InvalidArgumentException('Aucune modification demandée.'); }
            }
            $simulation = simulerRoutageSMTP($demande);
            if (!is_array($simulation['transports_proposes'] ?? null)) { throw new RuntimeException('Simulation non reconnue.'); }
            if (!$suppression) {
                try {
                    $r = executerDiagnosticSMTP($id,false);
                    $diagnostic = $r['diagnostic'];
                    if ($r['serveur'] !== $serveurs[$id] || !$diagnostic['succes']) { $avertissement = t('domaines.serveur_indisponible'); }
                } catch (Throwable $e) { $avertissement = t('domaines.smtp_non_verifie'); }
            }
            $jeton = bin2hex(random_bytes(32));
            $_SESSION[$cle] = ['jeton'=>$jeton,'expiration'=>time()+300,'utilisateur'=>(int)$_SESSION['utilisateur_id'],'demande'=>$demande,'empreinte'=>empreinteDomaineRoutage($c),'avertissement'=>$avertissement];
            journalRoutageSMTP('Simulation ' . $operationDomaine . ' : ' . $domaine);
        } elseif ($action === 'confirmer') {
            $a = $_SESSION[$cle] ?? null; unset($_SESSION[$cle]);
            if (!is_array($a) || !is_string($_POST['confirmation'] ?? null) || !hash_equals($a['jeton'],$_POST['confirmation']) || $a['expiration'] < time() || $a['utilisateur'] !== (int)$_SESSION['utilisateur_id'] || $a['demande']['action'] !== $operationDomaine || (!$ajout && $a['demande']['domaine'] !== $domaine)) { throw new InvalidArgumentException('Confirmation invalide ou expirée.'); }
            if ($a['empreinte'] !== empreinteDomaineRoutage($c)) { throw new InvalidArgumentException('La configuration a changé. Recommencez la simulation.'); }
            if ($a['avertissement'] !== '' && ($_POST['accepter'] ?? '') !== '1') { throw new InvalidArgumentException('L’avertissement doit être accepté explicitement.'); }
            $domaine = $a['demande']['domaine'];
            journalRoutageSMTP('Demande ' . $operationDomaine . ' : ' . $domaine);
            $r = appliquerRoutageSMTP($a['demande']);
            if (($r['configuration_modifiee'] ?? false) !== true) { throw new RuntimeException('Modification non confirmée.'); }
            journalRoutageSMTP('Opération réussie ' . $operationDomaine . ' : ' . $domaine);
            $_SESSION['message_domaines'] = t('domaines.operation_reussie', ['operation' => $libelles[$operationDomaine], 'domaine' => $domaine]);
            header('Location: /domaines.php',true,303); exit;
        } else { throw new InvalidArgumentException('Action inconnue.'); }
    } else { unset($_SESSION[$cle]); }
} catch (Throwable $e) {
    unset($_SESSION[$cle]); $simulation = null;
    journalRoutageSMTP('Échec ' . $operationDomaine . ' : ' . $e->getMessage(),LOG_ERR);
    $erreur = $e instanceof ErreurMoteurRoutageSMTP
        ? traduireErreurMoteurRoutageSMTP($e)
        : ($e instanceof InvalidArgumentException ? match ($e->getMessage()) {
        'Domaine inconnu.' => t('domaines.domaine_inconnu'),
        'Nom de domaine invalide.' => t('domaines.nom_invalide'),
        'Sélectionnez un serveur actif.' => t('domaines.serveur_actif'),
        'Aucune modification demandée.' => t('domaines.aucune_modification'),
        'Confirmation invalide ou expirée.' => t('domaines.confirmation_invalide'),
        'La configuration a changé. Recommencez la simulation.' => t('domaines.configuration_changee'),
        'L’avertissement doit être accepté explicitement.' => t('domaines.acceptation'),
        'Action inconnue.' => t('domaines.action_inconnue'),
        default => t('domaines.operation_impossible')
    } : t('domaines.operation_impossible'));
}
require __DIR__ . '/header.php';
?>
<h2><?= h($libelles[$operationDomaine]) ?></h2>
<?php if ($erreur !== ''): ?><div class="alerte"><?= h($erreur) ?></div><?php endif; ?>
<div class="carte formulaire-domaine">
<?php if ($simulation !== null): ?>
<div class="confirmation-domaine"><?= h(t('domaines.simulation_ok')) ?></div>
<h3><?= h($domaine) ?></h3>
<table class="table-domaines"><thead><tr><th><?= h(t('domaines.destination')) ?></th><th><?= h(t('domaines.avant')) ?></th><th><?= h(t('domaines.apres')) ?></th></tr></thead><tbody>
<?php foreach (array_unique(array_merge(array_keys($etat['transports']),array_keys($simulation['transports_proposes']))) as $k): $avant=$etat['transports'][$k]??'—'; $apres=$simulation['transports_proposes'][$k]??'—'; if ($avant === $apres) continue; ?>
<tr><td><?= h($k) ?></td><td><?= h($avant) ?></td><td><?= h($apres) ?></td></tr><?php endforeach; ?>
</tbody></table>
<?php if ($diagnostic !== null): ?><p><?= h(t('domaines.diagnostic')) ?> : <?= h(libelleDiagnosticSMTP($diagnostic, true)) ?></p><?php endif; ?>
<?php if ($avertissement !== ''): ?><div class="alerte"><?= h($avertissement) ?></div><?php endif; ?>
<div class="information"><?= h(t('domaines.confirmation_info')) ?></div>
<form method="post" action="<?= h($url) ?>"><input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>"><input type="hidden" name="confirmation" value="<?= h($jeton) ?>">
<?php if ($avertissement !== ''): ?><label><input type="checkbox" name="accepter" value="1"><?= h(t('domaines.confirmer_avertissement')) ?></label><?php endif; ?>
<div class="actions-domaines"><button class="bouton-domaine" name="action" value="confirmer"> <?= h(t('commun.confirmer')) ?></button><button class="bouton-annuler" name="action" value="annuler"> <?= h(t('commun.annuler')) ?></button></div></form>
<?php elseif ($pret): ?>
<form method="post" action="<?= h($url) ?>"><input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>"><input type="hidden" name="action" value="simuler">
<?php if ($ajout): ?><label for="domaine"><?= h(t('domaines.nom_domaine')) ?></label><input id="domaine" name="domaine" value="<?= h($domaine) ?>" maxlength="253" required><?php else: ?><p><strong><?= h($domaine) ?></strong></p><p><?= h(t('domaines.serveur_actuel')) ?> : <?= h(libelleServeurSMTP($serveurs[$etat['configuration']['domaines'][$domaine]])) ?></p><?php endif; ?>
<?php if (!$suppression): ?><label for="identifiant"><?= h(t('domaines.serveur_smtp_destination')) ?></label><select id="identifiant" name="identifiant" required><option value=""><?= h(t('domaines.selectionner_serveur')) ?></option><?php foreach ($serveurs as $sid=>$s): if (!$s['actif']) continue; ?><option value="<?= h($sid) ?>" <?= $id === $sid ? 'selected' : '' ?>><?= h($sid . ' — ' . libelleServeurSMTP($s)) ?></option><?php endforeach; ?></select><?php else: ?><p><?= h(t('domaines.suppression_info')) ?></p><?php endif; ?>
<div class="actions-domaines"><button class="bouton-domaine" type="submit"><?= h(t('domaines.simuler')) ?></button><a class="bouton-annuler" href="/domaines.php"> <?= h(t('commun.annuler')) ?></a></div></form>
<?php else: ?><a class="bouton-annuler" href="/domaines.php"> <?= h(t('commun.retour')) ?></a><?php endif; ?>
</div><?php require __DIR__ . '/footer.php'; ?>
