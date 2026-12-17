<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Gestion du changement de langue
 *
 * Version : 1.0.0
 */

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/traduction.php';

header('Cache-Control: no-store');

demarrerSession();

// ============================================================
// Vérification de la méthode HTTP
// ============================================================

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Allow: POST');

    http_response_code(405);

    exit;
}

// ============================================================
// Vérification du jeton CSRF
// ============================================================

if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

    http_response_code(403);

    exit(t('commun.session_invalide'));
}

// ============================================================
// Validation de la langue demandée
// ============================================================

$choix = $_POST['langue'] ?? null;

if (
    !is_string($choix)
    || (
        $choix !== 'auto'
        && !langueValide($choix)
    )
) {

    http_response_code(400);

    exit(t('commun.acces_interdit'));
}

// ============================================================
// Vérification de l'authentification
// ============================================================

$connecte = utilisateurConnecte();

// Une session expirée peut avoir été détruite
// par utilisateurConnecte().

if (session_status() !== PHP_SESSION_ACTIVE) {

    header('Location: /login.php', true, 303);

    exit;
}

// ============================================================
// Détermination de la langue
// ============================================================

$preference = $choix === 'auto'
    ? null
    : $choix;

$langue = $preference
    ?? detecterLangueNavigateur();

// ============================================================
// Enregistrement de la préférence utilisateur
// ============================================================

if ($connecte) {

    try {

        $pdo = connexionDB();

        $stmt = $pdo->prepare("
            UPDATE utilisateurs
            SET langue = :langue
            WHERE id = :id
        ");

        $stmt->bindValue(
            ':langue',
            $preference,
            $preference === null
                ? PDO::PARAM_NULL
                : PDO::PARAM_STR
        );

        $stmt->bindValue(
            ':id',
            (int) $_SESSION['utilisateur_id'],
            PDO::PARAM_INT
        );

        $stmt->execute();

    } catch (Throwable $e) {

        error_log(
            'RASPIFRONTMAIL changement de langue : '
            . $e->getMessage()
        );

        http_response_code(503);

        exit(t('commun.service_indisponible'));
    }
}

// ============================================================
// Actualisation de la session
// ============================================================

definirLangue($langue);

$_SESSION['preference_langue'] = $choix;

// ============================================================
// Redirection
// ============================================================

$destination = $connecte
    ? '/mon_compte.php'
    : '/login.php';

header(
    'Location: ' . $destination,
    true,
    303
);

exit;
