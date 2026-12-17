<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/diagnostic_smtp.php';

exigerAdministrateur();
$titre = 'RASPIFRONTMAIL - ' . t('routage_smtp.diagnostic');
$actualisationAuto = false;
$erreur = '';
$r = null;
$serveur = null;
$id = $_GET['id'] ?? '';
if (!is_string($id)) { $id = ''; }
$modeTLS = false;

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
            http_response_code(403);
            exit(t('routage_smtp.csrf'));
        }
        $mode = $_POST['mode'] ?? '';
        if (!in_array($mode, ['smtp', 'tls'], true)) {
            throw new InvalidArgumentException('Mode de diagnostic inconnu.');
        }
        $modeTLS = $mode === 'tls';
        journalRoutageSMTP('Demande diagnostic SMTP - serveur=' . $id . ' - mode=' . $mode);
        $execution = executerDiagnosticSMTP($id, $modeTLS);
        $serveur = $execution['serveur'];
        $r = $execution['diagnostic'];
        journalRoutageSMTP('Diagnostic SMTP - serveur=' . $id . ' - statut=' . $r['statut']);
    } else {
        $serveur = serveurDiagnosticSMTP($id);
    }
} catch (Throwable $e) {
    journalRoutageSMTP('Échec technique du diagnostic SMTP : ' . $e->getMessage(), LOG_ERR);
    $erreur = $e instanceof InvalidArgumentException ? traduireErreurRoutageSMTP($e->getMessage()) : t('routage_smtp.diagnostic_impossible');
}

function dureeDiagnosticSMTP($valeur): string
{
    return is_numeric($valeur) ? nombre((float) $valeur, 2) . ' ms' : '—';
}
function etatDiagnosticSMTP(bool $succes, bool $teste): string
{
    return !$teste ? t('routage_smtp.non_teste') : ($succes ? t('routage_smtp.reussi') : t('routage_smtp.echec'));
}
function lignesDiagnosticSMTP(array $lignes): void
{
    echo '<table class="table-domaines"><tbody>';
    foreach ($lignes as $nom => $valeur) {
        echo '<tr><th>' . h($nom) . '</th><td style="white-space:pre-wrap;overflow-wrap:anywhere">' . h((string) ($valeur ?? '—')) . '</td></tr>';
    }
    echo '</tbody></table>';
}

require __DIR__ . '/../includes/header.php';
?>
<h2><?= h(t('routage_smtp.diagnostic_titre')) ?></h2>
<p><a class="bouton-annuler" href="/serveurs_smtp.php"><?= h(t('routage_smtp.retour')) ?></a></p>
<?php if ($erreur !== ''): ?>
    <div class="alerte"><?= h($erreur) ?></div>
<?php endif; ?>
<?php if ($serveur !== null): ?>
    <div class="carte">
        <h3><?= h($id) ?> — <?= h($serveur['description']) ?></h3>
        <?php lignesDiagnosticSMTP([
            t('routage_smtp.destination') => $serveur['serveur'] . ':' . $serveur['port'],
            t('routage_smtp.etat') => $serveur['actif'] ? t('routage_smtp.actif') : t('routage_smtp.inactif')
        ]); ?>
        <form method="post" action="/serveur_smtp_diagnostic.php?id=<?= h(rawurlencode($id)) ?>">
            <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
            <div class="actions-domaines">
                <button class="bouton-domaine" name="mode" value="smtp" type="submit"><?= h(t('routage_smtp.diagnostic_smtp')) ?></button>
                <button class="bouton-domaine" name="mode" value="tls" type="submit"><?= h(t('routage_smtp.diagnostic_tls')) ?></button>
            </div>
        </form>
        <div class="information"><?= h(t('routage_smtp.info_diagnostic')) ?></div>
    </div>
<?php endif; ?>
<?php if ($r !== null):
    $dns = $r['dns']; $tcp = $r['tcp']; $smtp = $r['smtp']; $tls = $r['tls'];
    $interrompu = $r['statut'] === 'delai_global_depasse';
?>
    <h2><?= h(t('routage_smtp.resultat_diagnostic')) ?></h2>
    <div class="carte">
        <p class="<?= $smtp['succes'] ? 'vert' : 'rouge' ?>"><strong>SMTP : <?= $interrompu ? t('routage_smtp.indetermine') : ($smtp['succes'] ? t('routage_smtp.disponible') : t('routage_smtp.non_confirme')) ?></strong></p>
        <p class="<?= !$tls['demande'] ? '' : ($tls['succes'] ? 'vert' : 'rouge') ?>"><strong>TLS : <?= h(etatDiagnosticSMTP($tls['succes'], $tls['teste'])) ?></strong></p>
        <?php lignesDiagnosticSMTP([
            t('routage_smtp.resultat_global') => libelleDiagnosticSMTP($r, true), t('routage_smtp.diag_detail_brut') => detailDiagnosticSMTP($r), t('routage_smtp.statut_technique') => $r['statut'],
            t('routage_smtp.date') => dateLocale($r['date_collecte']), t('routage_smtp.duree_totale') => dureeDiagnosticSMTP($r['duree_totale_ms'])
        ]); ?>
    </div>
    <div class="carte"><h3><?= h(t('routage_smtp.resolution')) ?></h3>
        <?php lignesDiagnosticSMTP([
            'DNS' => etatDiagnosticSMTP($dns['succes'], $dns['duree_ms'] !== null),
            'IPv4' => implode(', ', $dns['adresses_ipv4']),
            t('routage_smtp.duree_dns') => dureeDiagnosticSMTP($dns['duree_ms']),
            'TCP' => etatDiagnosticSMTP($tcp['succes'], !empty($tcp['tentatives'])),
            t('routage_smtp.adresse_connectee') => $tcp['adresse_ipv4'], t('routage_smtp.duree_tcp') => dureeDiagnosticSMTP($tcp['duree_ms'])
        ]); ?>
        <?php foreach ($tcp['tentatives'] as $tentative): ?>
            <p><?= h($tentative['adresse_ipv4']) ?> — <?= h(($tentative['succes'] ? t('routage_smtp.connexion_ok') : libelleDiagnosticSMTP($tentative))) ?> — <?= h(dureeDiagnosticSMTP($tentative['duree_ms'])) ?></p>
            <?php if (detailDiagnosticSMTP($tentative) !== null): ?><p><?= h(t('routage_smtp.diag_detail_brut')) ?> : <?= h(detailDiagnosticSMTP($tentative)) ?></p><?php endif; ?>
        <?php endforeach; ?>
    </div>
    <div class="carte"><h3><?= h(t('routage_smtp.dialogue')) ?></h3>
        <?php lignesDiagnosticSMTP([
            t('routage_smtp.code_banniere') => $smtp['code_banniere'], t('routage_smtp.banniere') => $smtp['banniere'],
            t('routage_smtp.code_ehlo') => $smtp['code_ehlo'], t('routage_smtp.reponse_ehlo') => $smtp['reponse_ehlo'],
            'STARTTLS' => !$smtp['succes'] ? t('routage_smtp.non_verifie') : ($smtp['starttls'] ? t('routage_smtp.propose') : t('routage_smtp.non_propose')),
            t('routage_smtp.code_quit') => $smtp['code_quit'], t('routage_smtp.avertissement') => libelleAvertissementDiagnosticSMTP($smtp), t('routage_smtp.diag_detail_brut') => $smtp['avertissement']
        ]); ?>
    </div>
    <?php if ($tls['demande']): ?>
    <div class="carte"><h3><?= h(t('routage_smtp.negociation')) ?></h3>
        <?php lignesDiagnosticSMTP([
            t('routage_smtp.resultat') => libelleDiagnosticSMTP($tls), t('routage_smtp.diag_detail_brut') => detailDiagnosticSMTP($tls), t('routage_smtp.code_starttls') => $tls['code_starttls'],
            t('routage_smtp.version') => $tls['version'], t('routage_smtp.chiffrement') => $tls['chiffrement']['nom'] ?? null,
            t('routage_smtp.certificat') => $tls['certificat_valide'] === null ? t('routage_smtp.non_verifies') : ($tls['certificat_valide'] ? t('routage_smtp.valides') : t('routage_smtp.validation_echouee')),
            t('routage_smtp.code_ehlo_tls') => $tls['code_ehlo'], t('routage_smtp.duree_tls') => dureeDiagnosticSMTP($tls['duree_ms'])
        ]); ?>
        <?php if (is_array($tls['certificat'])):
            $cert = $tls['certificat'];
            $nom = static fn(array $elements): string => implode(', ', array_map(static fn(array $e): string => $e['type'] . '=' . $e['valeur'], $elements));
            $expiration = strtotime($cert['fin_validite'] ?? '');
            $jours = $expiration === false ? '—' : t('routage_smtp.jours', ['nombre' => nombre(floor(($expiration - time()) / 86400))]);
            lignesDiagnosticSMTP([
                t('routage_smtp.sujet') => $nom($cert['sujet']), t('routage_smtp.emetteur') => $nom($cert['emetteur']),
                t('routage_smtp.noms_alternatifs') => $nom($cert['noms_alternatifs']),
                t('routage_smtp.debut_validite') => $cert['debut_validite'], t('routage_smtp.expiration') => $cert['fin_validite'],
                t('routage_smtp.validite_restante') => $jours
            ]);
        endif; ?>
        <?php if ($tls['extensions']): ?>
            <h4><?= h(t('routage_smtp.extensions')) ?></h4>
            <?php lignesDiagnosticSMTP($tls['extensions']); ?>
        <?php endif; ?>
    </div>
    <?php endif; ?>
    <div class="information"><?= h(t('routage_smtp.info_finale')) ?></div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
