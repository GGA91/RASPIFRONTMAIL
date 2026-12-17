<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';

header('Cache-Control: no-store');

demarrerSession();

// Déconnexion uniquement par POST

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit(t('recuperation.methode_interdite'));
}

// Protection CSRF

if (!verifierCSRF($_POST['csrf_token'] ?? null)) {
    http_response_code(403);
    exit(t('recuperation.requete_interdite'));
}

// Journalisation de la déconnexion

try {

    if (isset($_SESSION['utilisateur_id'])) {

        journalConnexion(
            (int) $_SESSION['utilisateur_id'],
            $_SESSION['email'] ?? '',
            'deconnexion'
        );
    }

} catch (Throwable $e) {

    error_log(
        'RASPIFRONTMAIL deconnexion : '
        . $e->getMessage()
    );

} finally {

    detruireSession();
}

// Retour à la page de connexion

header('Location: /login.php', true, 303);
exit;
