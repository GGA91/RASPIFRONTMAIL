<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';

exigerConnexion();

$titre = 'RASPIFRONTMAIL - ' . t('destinataires.titre');
$actualisationAuto = false;

$fichierConfig = '/etc/postfix/main.cf';
$fichierDestinataires = '/etc/postfix/relay_recipients';

$domaines = [];
$destinataires = [];
$erreurs = [];

// Lecture des domaines Postfix

try {

    $lignes = file(
        $fichierConfig,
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

    foreach ($elements as $domaine) {

        if (!filter_var(
            $domaine,
            FILTER_VALIDATE_DOMAIN,
            FILTER_FLAG_HOSTNAME
        )) {

            throw new RuntimeException(
                'Configuration relay_domains inattendue.'
            );
        }

        $domaines[] = strtolower($domaine);
    }

    $domaines = array_values(array_unique($domaines));

    sort($domaines, SORT_STRING);

} catch (Throwable $e) {

    $domaines = [];
    error_log($e->getMessage());
    $erreurs[] = match ($e->getMessage()) {
        'Configuration Postfix inaccessible.' => t('destinataires.config_inaccessible'),
        'Configuration relay_domains inattendue.' => t('destinataires.relay_inattendu'),
        'Table des destinataires inaccessible.' => t('destinataires.table_inaccessible'),
        default => t('destinataires.lecture_impossible')
    };
}

// Lecture des destinataires autorises

try {

    $lignes = file(
        $fichierDestinataires,
        FILE_IGNORE_NEW_LINES
    );

    if ($lignes === false) {

        throw new RuntimeException(
            'Table des destinataires inaccessible.'
        );
    }

    foreach ($lignes as $ligne) {

        $ligne = trim($ligne);

        if (
            $ligne === ''
            || str_starts_with($ligne, '#')
        ) {
            continue;
        }

        $elements = preg_split('/\s+/', $ligne, 2);

        if (count($elements) !== 2) {

            $erreurs[] = t('destinataires.entree_inconnue');
            continue;
        }

        $adresse = strtolower($elements[0]);
        $valeur = trim($elements[1]);

        if (!filter_var(
            $adresse,
            FILTER_VALIDATE_EMAIL
        )) {

            $erreurs[] =
                t('destinataires.adresse_inconnue', ['adresse' => $adresse]);

            continue;
        }

        $domaine = substr(
            $adresse,
            strrpos($adresse, '@') + 1
        );

        if (isset($destinataires[$adresse])) {

            $erreurs[] = t('destinataires.doublon', ['adresse' => $adresse]);

            continue;
        }

        $destinataires[$adresse] = [
            'adresse' => $adresse,
            'domaine' => $domaine,
            'valeur'  => $valeur,
            'conforme' => in_array(
                $domaine,
                $domaines,
                true
            ) && $valeur === 'OK'
        ];
    }

    ksort($destinataires, SORT_STRING);

} catch (Throwable $e) {

    error_log($e->getMessage());
    $erreurs[] = match ($e->getMessage()) {
        'Configuration Postfix inaccessible.' => t('destinataires.config_inaccessible'),
        'Configuration relay_domains inattendue.' => t('destinataires.relay_inattendu'),
        'Table des destinataires inaccessible.' => t('destinataires.table_inaccessible'),
        default => t('destinataires.lecture_impossible')
    };
}

// Filtre eventuellement transmis par domaines.php

$filtre = $_GET['domaine'] ?? '';

if (
    !is_string($filtre)
    || !in_array($filtre, $domaines, true)
) {
    $filtre = '';
}

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('destinataires.titre')) ?></h2>

<?php if (isset($_SESSION['message_destinataires'])): ?>

    <div class="confirmation-domaine">
        <?= h($_SESSION['message_destinataires']) ?>
    </div>

    <?php unset($_SESSION['message_destinataires']); ?>

<?php endif; ?>

<?php foreach ($erreurs as $erreur): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endforeach; ?>

<div class="grille">

    <div class="carte">

        <div class="libelle">
            <?= h(t('destinataires.declares')) ?>
        </div>

        <div class="valeur vert">
            <?= nombre(count($destinataires)) ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('destinataires.domaines_configures')) ?>
        </div>

        <div class="valeur">
            <?= nombre(count($domaines)) ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('destinataires.selectionnes')) ?>
        </div>

        <div class="valeur" id="nombre-selection" data-locale="<?= h(parametresLangue()['locale']) ?>">
            <?= nombre(count($destinataires)) ?>
        </div>

    </div>

</div>

<h2><?= h(t('destinataires.liste')) ?></h2>

<div class="carte">

    <div class="filtres-destinataires">

        <div>

            <label for="filtre-domaine">
                <?= h(t('destinataires.domaine')) ?>
            </label>

            <select id="filtre-domaine">

                <option value="">
                    <?= h(t('destinataires.tous_domaines')) ?>
                </option>

                <?php foreach ($domaines as $domaine): ?>

                    <option
                        value="<?= h($domaine) ?>"
                        <?= $filtre === $domaine
                            ? 'selected'
                            : '' ?>>

                        <?= h($domaine) ?>

                    </option>

                <?php endforeach; ?>

            </select>

        </div>

        <div>

            <label for="recherche-adresse">
                <?= h(t('destinataires.rechercher')) ?>
            </label>

            <input type="search"
                   id="recherche-adresse"
                   placeholder="<?= h(t('destinataires.recherche_placeholder')) ?>"
                   autocomplete="off">

        </div>

        <div>

            <button type="button"
                    id="effacer-filtres"
                    class="bouton-domaine">

                <?= h(t('destinataires.reset')) ?>

            </button>

        </div>

    </div>

    <div style="overflow-x:auto">

        <table class="table-destinataires">

            <thead>
                <tr>
                    <th><?= h(t('destinataires.email')) ?></th>
                    <th><?= h(t('destinataires.domaine')) ?></th>
                    <th><?= h(t('destinataires.etat')) ?></th>
                    <th><?= h(t('destinataires.actions')) ?></th>
                </tr>
            </thead>

            <tbody id="liste-destinataires">

                <?php foreach ($destinataires as $entree): ?>

                    <tr
                        class="ligne-destinataire"
                        data-adresse="<?= h($entree['adresse']) ?>"
                        data-domaine="<?= h($entree['domaine']) ?>">

                        <td>

                            <strong>
                                <?= h($entree['adresse']) ?>
                            </strong>

                        </td>

                        <td>
                            <?= h($entree['domaine']) ?>
                        </td>

                        <td>

                            <span class="voyant <?=
                                $entree['conforme']
                                    ? 'actif'
                                    : 'inactif'
                            ?>"></span>

                            <span class="<?=
                                $entree['conforme']
                                    ? 'vert'
                                    : 'rouge'
                            ?>">

                                <?= $entree['conforme']
                                    ? t('destinataires.declare')
                                    : t('destinataires.verifier') ?>

                            </span>

                        </td>

                        <td>

                            <?php if (
                                ($_SESSION['role'] ?? '') === 'administrateur'
                                && !str_starts_with(
                                    $entree['adresse'],
                                    'postmaster@'
                                )
                                && empty($erreurs)
                                && $entree['conforme']
                            ): ?>

                                <a class="bouton-supprimer"
                                href="/destinataire_gerer.php?action=supprimer&amp;adresse=<?= h(rawurlencode($entree['adresse'])) ?>">

                                    <?= h(t('destinataires.supprimer')) ?>

                                </a>

                            <?php else: ?>

                                <button type="button"
                                        disabled
                                        title="<?= h(t('destinataires.suppression_interdite')) ?>">
                                    <?= h(t('destinataires.supprimer')) ?>
                                </button>

                            <?php endif; ?>
                        </td>

                    </tr>

                <?php endforeach; ?>

                <tr id="aucun-destinataire" hidden>

                    <td colspan="4">
                        <?= h(t('destinataires.aucun')) ?>
                    </td>

                </tr>

            </tbody>

        </table>

    </div>

    <?php if (
        ($_SESSION['role'] ?? '') === 'administrateur'
    ): ?>

        <div class="actions-domaines">

            <a href="/destinataire_gerer.php?action=ajouter&amp;domaine=<?= h(rawurlencode($filtre)) ?>"
            class="bouton-domaine">

                <?= h(t('destinataires.ajouter_lien')) ?>

            </a>

        </div>

    <?php endif; ?>

</div>

<div class="information">
    <?= h(t('destinataires.source')) ?>
    <?= h(t(($_SESSION['role'] ?? '') === 'administrateur' ? 'destinataires.mode_admin' : 'destinataires.mode_consultation')) ?>
</div>

<script src="/js/destinataires.js"></script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
