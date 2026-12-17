<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
exigerConnexion();
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/routage_smtp.php';
$titre = t('domaines.titre_page');
$actualisationAuto = false;
$admin = ($_SESSION['role'] ?? '') === 'administrateur';
$erreur = '';
$etat = null;
$domaines = $serveurs = $comptes = [];
try {
    // La consultation du moteur est autorisée au compte système Apache.
    $etat = consulterRoutageSMTP();
    $domaines = $etat['configuration']['domaines'];
    $serveurs = $etat['configuration']['serveurs'];
    ksort($domaines, SORT_STRING);
    $lignes = file('/etc/postfix/relay_recipients', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lignes === false) { throw new RuntimeException('Liste des destinataires inaccessible.'); }
    foreach ($lignes as $ligne) {
        $ligne = trim($ligne);
        if ($ligne === '' || $ligne[0] === '#') { continue; }
        $adresse = strtolower(preg_split('/\s+/', $ligne, 2)[0]);
        if (!filter_var($adresse, FILTER_VALIDATE_EMAIL)) { throw new RuntimeException('Entrée destinataire non reconnue.'); }
        $d = substr($adresse, strrpos($adresse, '@') + 1);
        $comptes[$d][$adresse] = true;
    }
} catch (Throwable $e) {
    $erreur = t('domaines.consultation_incomplete');
    error_log('Frontmail domaines : ' . $e->getMessage());
}
$modifiable = $admin && $erreur === '' && $etat !== null && !$etat['transaction_presente'];
$total = 0;
foreach ($domaines as $d => $id) { $total += count($comptes[$d] ?? []); }
require __DIR__ . '/../includes/header.php';
?>
<h2><?= h(t('domaines.titre')) ?></h2>
<?php if (isset($_SESSION['message_domaines'])): ?>
<div class="confirmation-domaine"><?= h($_SESSION['message_domaines']) ?></div>
<?php unset($_SESSION['message_domaines']); endif; ?>
<?php if ($erreur !== ''): ?><div class="alerte"><?= h($erreur) ?></div><?php endif; ?>
<?php if ($etat !== null && $etat['transaction_presente']): ?><div class="alerte"><?= h(t('domaines.transaction_bloquee')) ?></div><?php endif; ?>
<div class="grille">
<div class="carte"><div class="libelle"><?= h(t('domaines.configures')) ?></div><div class="valeur vert"><?= nombre(count($domaines)) ?></div></div>
<div class="carte"><div class="libelle"><?= h(t('domaines.destinataires_declares')) ?></div><div class="valeur"><?= $erreur === '' ? nombre($total) : '—' ?></div></div>
<div class="carte"><div class="libelle"><?= h(t('domaines.serveurs_utilises')) ?></div><div class="valeur"><?= nombre(count(array_unique($domaines))) ?></div></div>
</div>
<h2><?= h(t('domaines.liste')) ?></h2>
<?php if ($modifiable): ?><div class="actions-domaines"><a class="bouton-domaine" href="/domaine_ajouter.php"><?= h(t('domaines.ajouter')) ?></a></div><?php endif; ?>
<div class="carte"><div style="overflow-x:auto"><table class="table-domaines">
<thead><tr><th><?= h(t('domaines.domaine')) ?></th><th><?= h(t('domaines.destinataires')) ?></th><th><?= h(t('domaines.serveur_destination')) ?></th><th><?= h(t('domaines.transport')) ?></th><th><?= h(t('domaines.configuration')) ?></th><th><?= h(t('domaines.actions')) ?></th></tr></thead><tbody>
<?php foreach ($domaines as $d => $id):
$s = $serveurs[$id] ?? [];
$t = $etat['transports'][$d] ?? '';
$ok = ($s['actif'] ?? false) && $t === sprintf('smtp:[%s]:%d', $s['serveur'], $s['port']);
$nb = count($comptes[$d] ?? []);
$sous = array_filter(array_keys($domaines), static fn($x) => str_ends_with($x, '.' . $d));
?>
<tr><td><strong><?= h($d) ?></strong></td><td><?= $erreur === '' ? nombre($nb) : '—' ?></td><td><?= h($s['description'] ?? t('commun.inconnu')) ?> (<?= h($id) ?>)</td><td><?= h($t ?: t('domaines.non_declare')) ?></td><td class="<?= $ok ? 'vert' : 'rouge' ?>"><?= h($ok ? t('domaines.conforme') : t('domaines.a_verifier')) ?></td><td>
<?php if ($modifiable): ?><a class="bouton-domaine" href="/domaine_affecter.php?domaine=<?= h(rawurlencode($d)) ?>"><?= h(t('domaines.affecter')) ?></a>
<?php if ($nb === 0 && !$sous && count($domaines) > 1): ?><a class="bouton-supprimer" href="/domaine_supprimer.php?domaine=<?= h(rawurlencode($d)) ?>"><?= h(t('domaines.supprimer')) ?></a><?php endif; ?><?php endif; ?>
</td></tr><?php endforeach; ?>
<?php if (!$domaines): ?><tr><td colspan="6"><?= h(t('domaines.aucun')) ?></td></tr><?php endif; ?>
</tbody></table></div></div>
<div class="information"><?= h(t('domaines.source')) ?></div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
