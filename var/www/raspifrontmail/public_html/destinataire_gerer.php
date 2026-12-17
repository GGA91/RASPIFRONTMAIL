<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/routage_smtp.php';

exigerAdministrateur();

$actualisationAuto = false;

$estPost = $_SERVER['REQUEST_METHOD'] === 'POST';

$parametres = $estPost ? $_POST : $_GET;

$action = $parametres['action'] ?? '';

if (!in_array($action, ['ajouter', 'supprimer'], true)) {
    http_response_code(400);
    exit(t('destinataires.action_interdite'));
}

$ajout = $action === 'ajouter';

$titre = $ajout
    ? 'RASPIFRONTMAIL - ' . t('destinataires.ajouter')
    : 'RASPIFRONTMAIL - ' . t('destinataires.supprimer_titre');

$erreur = '';
$identifiant = '';
$domaine = '';
$adresse = '';
$domaines = [];

// Lecture des domaines Postfix

try {

    $lignes = file(
        '/etc/postfix/main.cf',
        FILE_IGNORE_NEW_LINES
    );

    if ($lignes === false) {
        throw new RuntimeException(
            'Configuration Postfix inaccessible.'
        );
    }

    $configuration = [];
    $parametre = null;

    foreach ($lignes as $ligne) {

        if (
            trim($ligne) === ''
            || str_starts_with(ltrim($ligne), '#')
        ) {
            continue;
        }

        if (preg_match('/^\s/', $ligne)) {

            if ($parametre !== null) {
                $configuration[$parametre] .=
                    ' ' . trim($ligne);
            }

        } elseif (preg_match(
            '/^([a-zA-Z0-9_]+)\s*=\s*(.*)$/',
            $ligne,
            $matches
        )) {

            $parametre = $matches[1];
            $configuration[$parametre] = $matches[2];

        } else {

            $parametre = null;
        }
    }

    $elements = preg_split(
        '/[\s,]+/',
        trim($configuration['relay_domains'] ?? ''),
        -1,
        PREG_SPLIT_NO_EMPTY
    );

    foreach ($elements as $element) {

        if (!filter_var(
            $element,
            FILTER_VALIDATE_DOMAIN,
            FILTER_FLAG_HOSTNAME
        )) {
            throw new RuntimeException(
                'Configuration des domaines inattendue.'
            );
        }

        $domaines[] = strtolower($element);
    }

    $domaines = array_values(array_unique($domaines));

    sort($domaines, SORT_STRING);

    if (empty($domaines)) {
        throw new RuntimeException(
            'Aucun domaine disponible.'
        );
    }

} catch (Throwable $e) {

    error_log($e->getMessage());

    http_response_code(500);

    exit(t('destinataires.lecture_domaines'));
}

// Recuperation des parametres

function saisieDestinataire(mixed $valeur): string
{
    return is_string($valeur)
        ? strtolower(trim($valeur))
        : '';
}

if ($ajout) {

    $identifiant = saisieDestinataire(
        $parametres['identifiant'] ?? ''
    );

    $domaine = saisieDestinataire(
        $parametres['domaine'] ?? ''
    );

    $adresse = $identifiant . '@' . $domaine;

} else {

    $adresse = saisieDestinataire(
        $parametres['adresse'] ?? ''
    );

    if (substr_count($adresse, '@') !== 1) {
        http_response_code(400);
        exit(t('destinataires.adresse_invalide'));
    }

    [$identifiant, $domaine] = explode('@', $adresse);
}

// Traitement du formulaire

if ($estPost) {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
        http_response_code(403);
        exit(t('destinataires.csrf'));
    }

    if (
        strlen($adresse) > 254
        || strlen($identifiant) > 64
        || !preg_match(
            '/^[a-z0-9_%-]+(?:\.[a-z0-9_%-]+)*$/D',
            $identifiant
        )
    ) {

        $erreur = t('destinataires.adresse_invalide');

    } elseif (!in_array($domaine, $domaines, true)) {

        $erreur = t('destinataires.domaine_non_declare');

    } elseif (
        ($_POST['confirmation'] ?? '') !== '1'
    ) {

        $erreur = t('destinataires.confirmation_obligatoire');

    } else {

        // Journalisation de la demande Web

        openlog('frontmail-web', LOG_PID, LOG_AUTH);

        syslog(
            LOG_INFO,
            sprintf(
                'Demande %s destinataire %s - utilisateur ID %d - IP %s',
                $action,
                $adresse,
                (int) $_SESSION['utilisateur_id'],
                adresseIP()
            )
        );

        // Execution du script privilegie

        $commande =
            '/usr/bin/sudo -n ' .
            '/usr/local/sbin/frontmail-gestion-destinataires ' .
            escapeshellarg($action) . ' ' .
            escapeshellarg($adresse) .
            ' 2>&1';

        $sortie = [];
        $codeRetour = 1;

        exec($commande, $sortie, $codeRetour);

        if ($codeRetour === 0) {

            syslog(
                LOG_INFO,
                'Operation reussie : '
                    . $action . ' ' . $adresse
            );

            closelog();

            $_SESSION['message_destinataires'] =
                $ajout
                    ? t('destinataires.ajout_ok', ['adresse' => $adresse])
                    : t('destinataires.suppression_ok', ['adresse' => $adresse]);

            header(
                'Location: /destinataires.php?domaine='
                    . rawurlencode($domaine),
                true,
                303
            );

            exit;
        }

        syslog(
            LOG_ERR,
            'Echec operation : '
                . $action . ' ' . $adresse
        );

        closelog();

        $message = implode("\n", $sortie);

        $codesAutorises = [
            'existe', 'absent', 'postmaster', 'file_attente',
            'desynchronise', 'domaine_non_declare', 'adresse_invalide',
            'route_specifique', 'restauree', 'restauration_echec',
            'transaction_presente', 'operation_impossible'
        ];
        $code = 'operation_impossible';
        if (preg_match('/^FRONTMAIL_CODE_ERREUR=([a-z_]+)$/m', $message, $correspondance)
            && in_array($correspondance[1], $codesAutorises, true)) {
            $code = $correspondance[1];
        }
        $erreur = t('destinataires.' . $code);
    }
}

// Destination effective : affectation individuelle existante, sinon domaine.
$destinationsSMTP = [];
$destinationSMTP = t('destinataires.destination_inconnue');
try {
    $routage = consulterRoutageSMTP()['configuration'];
    $libelleServeur = static function ($id) use ($routage): ?string {
        $srv = $routage['serveurs'][$id] ?? null;
        if (!is_array($srv) || empty($srv['actif'])) {
            return null;
        }
        return $id . ' — ' . $srv['description'] . ' — '
            . $srv['serveur'] . ':' . $srv['port'];
    };
    foreach ($domaines as $nomDomaine) {
        $id = $routage['domaines'][$nomDomaine] ?? null;
        if (is_string($id)) {
            $destinationsSMTP[$nomDomaine] = $libelleServeur($id);
        }
    }
    $id = $routage['destinataires'][$adresse] ?? null;
    $destinationSMTP = (!$ajout && is_string($id) ? $libelleServeur($id)
        : ($destinationsSMTP[$domaine] ?? null)) ?? $destinationSMTP;
} catch (Throwable $e) {
    error_log('RASPIFRONTMAIL : consultation destination SMTP impossible.');
}

require __DIR__ . '/../includes/header.php';

?>

<h2>
    <?= $ajout
        ? h(t('destinataires.ajouter'))
        : h(t('destinataires.supprimer_titre')) ?>
</h2>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="carte formulaire-domaine">

    <form method="post" action="/destinataire_gerer.php">

        <input type="hidden"
               name="csrf_token"
               value="<?= h(jetonCSRF()) ?>">

        <input type="hidden"
               name="action"
               value="<?= h($action) ?>">

        <?php if ($ajout): ?>

            <label for="identifiant">
                <?= h(t('destinataires.identifiant')) ?>
            </label>

            <input type="text"
                   id="identifiant"
                   name="identifiant"
                   value="<?= h($identifiant) ?>"
                   placeholder="<?= h(t('destinataires.exemple')) ?>"
                   maxlength="64"
                   autocomplete="off"
                   spellcheck="false"
                   required
                   autofocus>

            <label for="domaine">
                <?= h(t('destinataires.domaine_mail')) ?>
            </label>

            <select id="domaine"
                    name="domaine"
                    required>

                <option value="">
                    <?= h(t('destinataires.selectionner')) ?>
                </option>

                <?php foreach ($domaines as $element): ?>

                    <option
                        value="<?= h($element) ?>"
                        data-destination="<?= h($destinationsSMTP[$element] ?? '') ?>"
                        <?= $domaine === $element
                            ? 'selected'
                            : '' ?>>

                        <?= h($element) ?>

                    </option>

                <?php endforeach; ?>

            </select>

            <label><?= h(t('destinataires.adresse_complete')) ?></label>

            <input type="text"
                   id="adresse-complete"
                   readonly>

        <?php else: ?>

            <input type="hidden"
                   name="adresse"
                   value="<?= h($adresse) ?>">

            <label><?= h(t('destinataires.adresse_supprimer')) ?></label>

            <input type="text"
                   value="<?= h($adresse) ?>"
                   readonly>

        <?php endif; ?>

        <label><?= h(t('destinataires.serveur_destination')) ?></label>

        <input type="text"
               id="destination-smtp"
               value="<?= h($destinationSMTP) ?>"
               data-inconnue="<?= h(t('destinataires.destination_inconnue')) ?>"
               readonly>

        <?php if ($ajout): ?>

            <div class="information">

                <?= h(t('destinataires.creation_prealable')) ?>

                <?= h(t('destinataires.sauvegarde')) ?>

            </div>

        <?php else: ?>

            <div class="avertissement-domaine">

                <strong>
                    <?= h(t('destinataires.attention')) ?>
                </strong>

                <p>
                    <?= h(t('destinataires.avertissement_table')) ?>
                </p>

                <p>
                    <?= h(t('destinataires.avertissement_boite')) ?>
                </p>

                <p>
                    <?= h(t('destinataires.sauvegarde_auto')) ?>
                </p>

            </div>

        <?php endif; ?>

        <label class="confirmation-suppression">

            <input type="checkbox"
                   name="confirmation"
                   value="1"
                   required>

            <?= $ajout
                ? h(t('destinataires.confirmer_ajout'))
                : h(t('destinataires.confirmer_suppression')) ?>

        </label>

        <div class="actions-domaines">

            <button type="submit"
                    class="<?= $ajout
                        ? 'bouton-domaine'
                        : 'bouton-supprimer' ?>">

                <?= $ajout
                    ? h(t('destinataires.enregistrer'))
                    : h(t('destinataires.confirmer_bouton')) ?>

            </button>

            <a href="/destinataires.php"
               class="bouton-annuler">
                <?= h(t('destinataires.annuler')) ?>
            </a>

        </div>

    </form>

</div>

<?php if ($ajout): ?>

    <script src="/js/destinataire_gerer.js"></script>
    <script src="/js/destinataire_destination.js"></script>

<?php endif; ?>

<?php require __DIR__ . '/../includes/footer.php'; ?>
