<?php

declare(strict_types=1);

/* RASPIFRONTMAIL - Menu principal - Version 1.2.0 */
require_once __DIR__ . '/traduction.php';

$menus = [
    'index.php'         => 'menu.accueil',
    'domaines.php'      => 'menu.domaines',
    'destinataires.php' => 'menu.destinataires',
    'postfix.php'       => 'menu.postfix',
    'serveurs_smtp.php' => 'menu.routage_smtp',
    'smtp_sortant.php'  => 'menu.smtp_sortant',
    'fetchmail.php'     => 'menu.recupmail',
    'spamassassin.php'  => 'menu.antispam',
    'clamav.php'        => 'menu.antivirus',
    'securite.php'      => 'menu.securite',
    'utilisateurs.php'  => 'menu.utilisateurs',
    'journaux.php'      => 'menu.journaux',
    'systeme.php'       => 'menu.systeme',
    'historique.php'    => 'menu.historique',
];

$page = basename($_SERVER['SCRIPT_NAME'] ?? '');
$role = $_SESSION['role'] ?? '';
$libelleRole = match ($role) {
    'administrateur' => t('commun.role_administrateur'),
    'consultation'   => t('commun.role_consultation'),
    default          => '',
};
?>

<nav>
    <?php foreach ($menus as $fichier => $cleTraduction): ?>
        <?php
        if (
            in_array($fichier, [
                'utilisateurs.php',
                'smtp_sortant.php',
                'serveurs_smtp.php'
            ], true)
            && $role !== 'administrateur'
        ) {
            continue;
        }
        ?>
        <?php if (is_file(__DIR__ . '/../public_html/' . $fichier)): ?>
            <a href="/<?= h($fichier) ?>"
               class="<?= $page === $fichier ? 'active' : '' ?>">
                <?= h(t($cleTraduction)) ?>
            </a>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if (isset($_SESSION['utilisateur_id'])): ?>
        <div class="nav-utilisateur">
            <div class="nav-identite">
                <div class="nav-nom-role">
                    <a href="/mon_compte.php"
                       class="nav-nom"
                       title="<?= h(t('menu.gerer_compte')) ?>">
                        <?= h($_SESSION['nom'] ?? '') ?>
                    </a>
                    <span class="nav-role"><?= h($libelleRole) ?></span>
                </div>
                <span class="nav-mail"><?= h($_SESSION['email'] ?? '') ?></span>
            </div>

            <div class="nav-actions-compte">
                <a href="/mon_compte.php"
                   class="nav-compte<?= $page === 'mon_compte.php' ? ' active' : '' ?>"
                   <?= $page === 'mon_compte.php' ? 'aria-current="page"' : '' ?>>
                    <?= h(t('menu.mon_compte')) ?>
                </a>
                <form method="post" action="/logout.php">
                    <input type="hidden" name="csrf_token"
                           value="<?= h(jetonCSRF()) ?>">
                    <button type="submit" class="nav-deconnexion">
                        <?= h(t('connexion.se_deconnecter')) ?>
                    </button>
                </form>
            </div>
        </div>
    <?php endif; ?>
</nav>
