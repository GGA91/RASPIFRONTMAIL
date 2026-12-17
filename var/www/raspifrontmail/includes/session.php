<?php
declare(strict_types=1);

// Durée maximale d'inactivité : 30 minutes

const SESSION_INACTIVITE = 1800;

// Durée maximale absolue : 8 heures

const SESSION_DUREE_MAX = 28800;

function demarrerSession(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_trans_sid', '0');
    ini_set('session.gc_maxlifetime', '28800');

    session_name('RASPIFRONTMAIL_SESSION');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    session_start();
}

// Destruction complète de la session

function detruireSession(): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return;
    }

    $_SESSION = [];

    setcookie(session_name(), '', [
        'expires'  => time() - 3600,
        'path'     => '/',
        'secure'   => true,
        'httponly' => true,
        'samesite' => 'Strict'
    ]);

    session_destroy();
}

// Génération du jeton CSRF

function jetonCSRF(): string
{
    demarrerSession();

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] =
            bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

// Vérification du jeton CSRF

function verifierCSRF(mixed $jeton): bool
{
    demarrerSession();

    return is_string($jeton)
        && isset($_SESSION['csrf_token'])
        && hash_equals(
            $_SESSION['csrf_token'],
            $jeton
        );
}
