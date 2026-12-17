<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/traduction.php';

exigerConnexion();
exigerAdministrateur();

function rblLireEtatAdministration(): ?array
{
    $brut = @file_get_contents('/var/lib/frontmail/rbl-web/etat.json', false, null, 0, 262145);
    if ($brut === false || strlen($brut) > 262144) {
        return null;
    }
    try {
        $etat = json_decode($brut, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($etat) || ($etat['version'] ?? null) !== 1
            || !is_int($etat['date_collecte'] ?? null)
            || !is_bool($etat['initialise'] ?? null)
            || !is_bool($etat['transaction_presente'] ?? null)
            || !is_bool($etat['brouillon'] ?? null)) {
            return null;
        }
        if ($etat['initialise'] && !$etat['transaction_presente']) {
            if (!is_array($etat['configuration'] ?? null)
                || !is_bool($etat['configuration']['actif'] ?? null)
                || !is_array($etat['configuration']['fournisseurs'] ?? null)
                || !is_bool($etat['postfix_conforme'] ?? null)) {
                return null;
            }
        }
        return $etat;
    } catch (Throwable $e) {
        error_log('Etat administration RBL illisible : ' . $e->getMessage());
        return null;
    }
}

function rblObstacle(?array $etat): ?string
{
    if ($etat === null) {
        return 'postfix.rbl_indisponible';
    }
    $age = time() - $etat['date_collecte'];
    if ($age < 0 || $age > 180) {
        return 'postfix.rbl_etat_ancien';
    }
    if (!$etat['initialise']) {
        return 'postfix.rbl_non_initialise';
    }
    if ($etat['transaction_presente']) {
        return 'postfix.rbl_transaction';
    }
    if (!$etat['postfix_conforme']) {
        return 'postfix.rbl_non_conforme';
    }
    if ($etat['brouillon']) {
        return 'postfix.rbl_brouillon';
    }
    return null;
}

function rblRevision(array $configuration): string
{
    return hash('sha256', json_encode($configuration, JSON_THROW_ON_ERROR));
}

function rblChamp(array $donnees, string $nom, int $max): string
{
    $valeur = $donnees[$nom] ?? null;
    if (!is_string($valeur) || strlen($valeur) > $max) {
        throw new InvalidArgumentException('Champ invalide');
    }
    return trim($valeur);
}

function rblTrouver(array $configuration, string $id): ?array
{
    foreach ($configuration['fournisseurs'] as $f) {
        if ($f['id'] === $id) {
            return $f;
        }
    }
    return null;
}

function rblExecuterAdministration(array $requete): ?array
{
    $json = json_encode($requete, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    if (strlen($json) > 262144) {
        return null;
    }
    $descripteurs = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', '/dev/null', 'a'],
    ];
    // Pas de shell, pas d'argument utilisateur ni de timeout qui tuerait une transaction.
    $processus = proc_open(['/usr/bin/sudo', '-n', '/usr/local/sbin/frontmail-rbl-web'],
        $descripteurs, $tuyaux);
    if (!is_resource($processus)) {
        return null;
    }
    $ecrit = 0;
    $sortie = '';
    try {
        while ($ecrit < strlen($json)) {
            $n = fwrite($tuyaux[0], substr($json, $ecrit));
            if ($n === false || $n === 0) {
                break;
            }
            $ecrit += $n;
        }
        fclose($tuyaux[0]);
        $sortie = stream_get_contents($tuyaux[1]);
        fclose($tuyaux[1]);
    } finally {
        foreach ($tuyaux as $tuyau) {
            if (is_resource($tuyau)) {
                fclose($tuyau);
            }
        }
        $code = proc_close($processus);
    }
    if ($ecrit !== strlen($json) || !is_string($sortie) || strlen($sortie) > 4096) {
        return null;
    }
    try {
        $resultat = json_decode($sortie, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($resultat) || !is_bool($resultat['conforme'] ?? null)
            || ($resultat['conforme'] && $code !== 0)) {
            return null;
        }
        return $resultat;
    } catch (Throwable $e) {
        error_log('Reponse administration RBL invalide');
        return null;
    }
}

function rblChampsCommuns(string $operation, string $revision): void
{
    ?>
    <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
    <input type="hidden" name="operation" value="<?= h($operation) ?>">
    <input type="hidden" name="revision" value="<?= h($revision) ?>">
    <?php
}

function rblConfirmation(): void
{
    ?>
    <label style="display:block;margin:1rem 0">
        <input type="checkbox" name="confirmer" value="1" required>
        <?= h(t('postfix.rbl_admin_confirmer')) ?>
    </label>
    <?php
}

function rblRediriger(string $message, bool $succes): never
{
    $_SESSION['rbl_admin_flash'] = [$message, $succes];
    header('Location: /rbl.php', true, 303);
    exit;
}

$etat = rblLireEtatAdministration();
$obstacle = rblObstacle($etat);
$configuration = $obstacle === null ? $etat['configuration'] : null;
$revision = $configuration === null ? '' : rblRevision($configuration);
$erreur = null;
$operation = '';
$selection = null;
$formulaire = null;
$flash = $_SESSION['rbl_admin_flash'] ?? null;
unset($_SESSION['rbl_admin_flash']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!is_string($_POST['csrf_token'] ?? null) || !verifierCSRF($_POST['csrf_token'])) {
        http_response_code(403);
        exit(t('postfix.csrf'));
    }
    if ($obstacle !== null) {
        rblRediriger($obstacle, false);
    }
    if (!is_string($_POST['revision'] ?? null)
        || !hash_equals($revision, $_POST['revision'])) {
        rblRediriger('postfix.rbl_admin_conflit', false);
    }

    try {
        $operation = rblChamp($_POST, 'operation', 20);
        $donnees = [];
        if ($operation === 'global') {
            $actif = rblChamp($_POST, 'actif', 1);
            if (!in_array($actif, ['0', '1'], true)) {
                throw new InvalidArgumentException('Activation invalide');
            }
            $donnees = ['actif' => $actif === '1'];
        } elseif (in_array($operation, ['ajouter', 'modifier'], true)) {
            $id = rblChamp($_POST, 'id', 32);
            $selection = rblTrouver($configuration, $id);
            if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $id)
                || ($operation === 'modifier' && $selection === null)
                || ($operation === 'ajouter' && $selection !== null)) {
                throw new InvalidArgumentException('Identifiant invalide');
            }
            $mode = rblChamp($_POST, 'mode', 20);
            if (!in_array($mode, ['desactive', 'observation', 'protection'], true)) {
                throw new InvalidArgumentException('Mode invalide');
            }
            $codesText = rblChamp($_POST, 'codes_test_attendus', 4096);
            $formulaire = [
                'id' => $id,
                'nom' => rblChamp($_POST, 'nom', 400),
                'zone' => strtolower(rblChamp($_POST, 'zone', 253)),
                'mode' => $mode,
                'filtre_reponse' => rblChamp($_POST, 'filtre_reponse', 4096),
                'test_positif' => rblChamp($_POST, 'test_positif', 15),
                'test_negatif' => rblChamp($_POST, 'test_negatif', 15),
                'codes_test_attendus' => $codesText,
                'site_web' => rblChamp($_POST, 'site_web', 255),
            ];
            $f = $formulaire;
            $f['actif'] = $mode !== 'desactive';
            $f['mode'] = $mode === 'desactive' ? ($selection['mode'] ?? 'observation') : $mode;
            $f['codes_test_attendus'] = preg_split('/[\s,;]+/', $codesText, -1, PREG_SPLIT_NO_EMPTY);
            if ($f['nom'] === '' || $f['zone'] === '' || $f['filtre_reponse'] === ''
                || !filter_var($f['test_positif'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || !filter_var($f['test_negatif'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
                || empty($f['codes_test_attendus'])
                || !filter_var($f['site_web'], FILTER_VALIDATE_URL)
                || parse_url($f['site_web'], PHP_URL_SCHEME) !== 'https') {
                throw new InvalidArgumentException('Fournisseur invalide');
            }
            $donnees = ['fournisseur' => $f];
        } elseif ($operation === 'supprimer') {
            $id = rblChamp($_POST, 'id', 32);
            $selection = rblTrouver($configuration, $id);
            if ($selection === null) {
                throw new InvalidArgumentException('Fournisseur inconnu');
            }
            $donnees = ['id' => $id];
        } else {
            throw new InvalidArgumentException('Operation interdite');
        }
        if (($_POST['confirmer'] ?? null) !== '1') {
            throw new InvalidArgumentException('Confirmation absente');
        }

        openlog('frontmail-web', LOG_PID, LOG_AUTH);
        syslog(LOG_INFO, sprintf('Demande administration RBL %s - utilisateur ID %d - IP %s',
            $operation, (int) $_SESSION['utilisateur_id'], adresseIP()));
        closelog();

        // Laisser le moteur finir même si le navigateur abandonne la requête.
        ignore_user_abort(true);
        set_time_limit(0);
        $resultat = rblExecuterAdministration([
            'action' => $operation,
            'attendue' => $configuration,
            'donnees' => $donnees,
        ]);

        if (($resultat['conforme'] ?? false) === true) {
            $message = !($resultat['modifie'] ?? false)
                ? 'postfix.rbl_admin_inchange'
                : (($resultat['publie'] ?? false) ? 'postfix.rbl_admin_ok' : 'postfix.rbl_admin_publication');
            rblRediriger($message, true);
        }
        if (($resultat['code'] ?? null) === 'conflit') {
            rblRediriger('postfix.rbl_admin_conflit', false);
        }
        rblRediriger('postfix.rbl_admin_erreur', false);
    } catch (InvalidArgumentException $e) {
        $erreur = 'postfix.rbl_admin_invalide';
    } catch (Throwable $e) {
        error_log('Administration RBL : ' . $e->getMessage());
        rblRediriger('postfix.rbl_admin_erreur', false);
    }
} elseif ($configuration !== null) {
    $choix = $_GET['action'] ?? '';
    if (is_string($choix) && in_array($choix, ['ajouter', 'modifier', 'supprimer'], true)) {
        $operation = $choix;
        if ($operation !== 'ajouter') {
            $id = $_GET['id'] ?? '';
            $selection = is_string($id) ? rblTrouver($configuration, $id) : null;
            if ($selection === null) {
                $erreur = 'postfix.rbl_admin_invalide';
                $operation = '';
            }
        }
    }
}

if ($formulaire === null && in_array($operation, ['ajouter', 'modifier'], true)) {
    $formulaire = $selection ?? [
        'id' => '', 'nom' => '', 'zone' => '', 'actif' => false,
        'mode' => 'observation', 'filtre_reponse' => '',
        'test_positif' => '', 'test_negatif' => '',
        'codes_test_attendus' => [], 'site_web' => '',
    ];
    $formulaire['mode'] = $formulaire['actif'] ? $formulaire['mode'] : 'desactive';
    $formulaire['codes_test_attendus'] = implode(', ', $formulaire['codes_test_attendus']);
}

$titre = 'RASPIFRONTMAIL - ' . t('postfix.rbl_admin_titre');
$actualisationAuto = false;
require __DIR__ . '/../includes/header.php';
?>

<h2><?= h(t('postfix.rbl_admin_titre')) ?></h2>

<div class="actions-postfix">
    <a class="bouton-domaine" href="/postfix.php#gestion-rbl"><?= h(t('postfix.rbl_admin_retour')) ?></a>
    <a class="bouton-domaine" href="/rbl.php"><?= h(t('postfix.rbl_actualiser')) ?></a>
</div>

<?php if (is_array($flash)): ?>
    <div class="<?= $flash[1] ? 'confirmation-domaine' : 'alerte' ?>"><?= h(t($flash[0])) ?></div>
<?php endif; ?>
<?php if ($erreur !== null): ?>
    <div class="alerte"><?= h(t($erreur)) ?></div>
<?php endif; ?>

<?php if ($obstacle !== null): ?>
    <div class="alerte"><?= h(t($obstacle)) ?></div>
<?php else: ?>

    <div class="carte">
        <h3><?= h(t('postfix.rbl_filtrage')) ?> : <?= h(t($configuration['actif'] ? 'postfix.rbl_active' : 'postfix.rbl_desactive')) ?></h3>
        <form method="post" action="/rbl.php">
            <?php rblChampsCommuns('global', $revision); ?>
            <input type="hidden" name="actif" value="<?= $configuration['actif'] ? '0' : '1' ?>">
            <?php rblConfirmation(); ?>
            <button type="submit" class="bouton-domaine">
                <?= h(t($configuration['actif'] ? 'postfix.rbl_admin_desactiver' : 'postfix.rbl_admin_activer')) ?>
            </button>
        </form>
    </div>

    <div class="carte" style="margin-top:1rem">
        <div class="actions-postfix">
            <a class="bouton-domaine" href="/rbl.php?action=ajouter#formulaire-rbl"><?= h(t('postfix.rbl_admin_ajouter')) ?></a>
        </div>
        <?php if (!$configuration['fournisseurs']): ?>
            <div class="information"><?= h(t('postfix.rbl_aucun')) ?></div>
        <?php else: ?>
            <div style="overflow-x:auto">
                <table class="table-postfix">
                    <thead><tr>
                        <th><?= h(t('postfix.rbl_fournisseur')) ?></th>
                        <th><?= h(t('postfix.rbl_zone')) ?></th>
                        <th><?= h(t('postfix.rbl_mode')) ?></th>
                        <th><?= h(t('postfix.rbl_admin_filtre')) ?></th>
                        <th><?= h(t('postfix.actions')) ?></th>
                    </tr></thead>
                    <tbody>
                        <?php foreach ($configuration['fournisseurs'] as $f): ?>
                            <tr>
                                <td><strong><?= h($f['nom']) ?></strong></td>
                                <td><?= h($f['zone']) ?></td>
                                <td><?= h(t('postfix.rbl_' . ($f['actif'] ? $f['mode'] : 'desactive'))) ?></td>
                                <td><?= h($f['filtre_reponse']) ?></td>
                                <td>
                                    <div class="actions-postfix">
                                        <a class="bouton-consulter" href="<?= h('/rbl.php?action=modifier&id=' . rawurlencode($f['id']) . '#formulaire-rbl') ?>"><?= h(t('postfix.rbl_admin_modifier')) ?></a>
                                        <a class="bouton-consulter" href="<?= h('/rbl.php?action=supprimer&id=' . rawurlencode($f['id']) . '#formulaire-rbl') ?>"><?= h(t('postfix.supprimer')) ?></a>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </div>

    <?php if ($formulaire !== null): ?>
        <div class="carte" id="formulaire-rbl" style="margin-top:1rem">
            <h3><?= h(t($operation === 'ajouter' ? 'postfix.rbl_admin_ajouter' : 'postfix.rbl_admin_modifier')) ?></h3>
            <p class="information"><?= h(t('postfix.rbl_admin_aide')) ?></p>
            <form method="post" action="/rbl.php#formulaire-rbl">
                <?php rblChampsCommuns($operation, $revision); ?>
                <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,260px),1fr));gap:1rem">
                    <?php
                    $champs = [
                        'id' => ['rbl_admin_id', 32],
                        'nom' => ['rbl_admin_nom', 100],
                        'zone' => ['rbl_zone', 253],
                        'filtre_reponse' => ['rbl_admin_filtre', 4096],
                        'test_positif' => ['rbl_admin_ip_positive', 15],
                        'test_negatif' => ['rbl_admin_ip_negative', 15],
                        'codes_test_attendus' => ['rbl_admin_codes_attendus', 4096],
                        'site_web' => ['rbl_admin_site', 255],
                    ];
                    ?>
                    <?php foreach ($champs as $nom => [$libelle, $max]): ?>
                        <label for="rbl-<?= h($nom) ?>" style="display:flex;flex-direction:column;gap:.35rem">
                            <?= h(t('postfix.' . $libelle)) ?>
                            <input id="rbl-<?= h($nom) ?>" name="<?= h($nom) ?>"
                                   type="<?= $nom === 'site_web' ? 'url' : 'text' ?>"
                                   value="<?= h($formulaire[$nom]) ?>" maxlength="<?= $max ?>" required
                                   <?= $nom === 'id' && $operation === 'modifier' ? 'readonly' : '' ?>
                                   <?= $nom === 'id' ? 'pattern="[a-z][a-z0-9_\-]{0,31}"' : '' ?>>
                        </label>
                    <?php endforeach; ?>
                    <label for="rbl-mode" style="display:flex;flex-direction:column;gap:.35rem">
                        <?= h(t('postfix.rbl_mode')) ?>
                        <select id="rbl-mode" name="mode">
                            <?php foreach (['desactive', 'observation', 'protection'] as $mode): ?>
                                <option value="<?= h($mode) ?>" <?= $formulaire['mode'] === $mode ? 'selected' : '' ?>>
                                    <?= h(t('postfix.rbl_' . $mode)) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                </div>
                <?php rblConfirmation(); ?>
                <div class="actions-postfix">
                    <button class="bouton-domaine" type="submit"><?= h(t('postfix.rbl_admin_enregistrer')) ?></button>
                    <a class="bouton-consulter" href="/rbl.php"><?= h(t('postfix.annuler')) ?></a>
                </div>
            </form>
        </div>
    <?php elseif ($operation === 'supprimer' && $selection !== null): ?>
        <div class="carte" id="formulaire-rbl" style="margin-top:1rem">
            <h3><?= h(t('postfix.rbl_admin_supprimer')) ?> — <?= h($selection['nom']) ?></h3>
            <div class="alerte"><?= h(t('postfix.rbl_admin_avertissement_supprimer')) ?></div>
            <form method="post" action="/rbl.php">
                <?php rblChampsCommuns('supprimer', $revision); ?>
                <input type="hidden" name="id" value="<?= h($selection['id']) ?>">
                <?php rblConfirmation(); ?>
                <div class="actions-postfix">
                    <button class="bouton-domaine" type="submit"><?= h(t('postfix.supprimer')) ?></button>
                    <a class="bouton-consulter" href="/rbl.php"><?= h(t('postfix.annuler')) ?></a>
                </div>
            </form>
        </div>
    <?php endif; ?>
<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
