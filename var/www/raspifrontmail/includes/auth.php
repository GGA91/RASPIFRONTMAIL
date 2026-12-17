<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/traduction.php';

// Adresse IP du client

function adresseIP(): string
{
    return $_SERVER['REMOTE_ADDR'] ?? 'Inconnue';
}

// Journalisation des événements de sécurité

function journalConnexion(
    ?int $utilisateurId,
    string $email,
    string $evenement
): void {
    $pdo = connexionDB();

    $stmt = $pdo->prepare("
        INSERT INTO journal_connexions (
            utilisateur_id,
            email,
            adresse_ip,
            navigateur,
            evenement,
            date_evenement
        ) VALUES (
            :utilisateur_id,
            :email,
            :adresse_ip,
            :navigateur,
            :evenement,
            UTC_TIMESTAMP()
        )
    ");

    $stmt->execute([
        'utilisateur_id' => $utilisateurId,
        'email'          => $email,
        'adresse_ip'     => adresseIP(),
        'navigateur'     => mb_substr(
            $_SERVER['HTTP_USER_AGENT'] ?? '',
            0,
            512
        ),
        'evenement'      => $evenement
    ]);
}

// Vérification de la session utilisateur

function utilisateurConnecte(): bool
{
    demarrerSession();

    if (
        !isset(
            $_SESSION['utilisateur_id'],
            $_SESSION['version_session'],
            $_SESSION['derniere_activite'],
            $_SESSION['debut_session']
        )
    ) {
        return false;
    }

    $maintenant = time();

    // Expiration de la session

    if (
        $maintenant - $_SESSION['derniere_activite']
            >= SESSION_INACTIVITE
        ||
        $maintenant - $_SESSION['debut_session']
            >= SESSION_DUREE_MAX
    ) {
        try {
            journalConnexion(
                (int) $_SESSION['utilisateur_id'],
                $_SESSION['email'] ?? '',
                'expiration'
            );
        } finally {
            detruireSession();
        }

        return false;
    }

    // Vérification du compte dans MariaDB

    $pdo = connexionDB();

    $stmt = $pdo->prepare("
        SELECT id, email, nom, role,
               langue, actif, version_session
        FROM utilisateurs
        WHERE id = :id
        LIMIT 1
    ");

    $stmt->execute([
        'id' => $_SESSION['utilisateur_id']
    ]);

    $utilisateur = $stmt->fetch(PDO::FETCH_ASSOC);

    if (
        !$utilisateur
        || (int) $utilisateur['actif'] !== 1
        || (int) $utilisateur['version_session']
            !== (int) $_SESSION['version_session']
    ) {
        detruireSession();

        return false;
    }

    // Actualisation des informations utilisateur

    $_SESSION['email'] = $utilisateur['email'];
    $_SESSION['nom'] = $utilisateur['nom'];
    $_SESSION['role'] = $utilisateur['role'];
    $_SESSION['derniere_activite'] = $maintenant;

    // La préférence SQL prévaut. En mode automatique, ne pas conserver
    // une ancienne préférence SQL dans la session.
    if (langueValide($utilisateur['langue'])) {
        definirLangue($utilisateur['langue']);
        $_SESSION['source_langue'] = 'sql';
    } else {
        $choix = $_SESSION['preference_langue'] ?? 'auto';
        if (($_SESSION['source_langue'] ?? '') === 'sql') {
            $choix = 'auto';
        }
        if (!langueValide($choix)) {
            $choix = 'auto';
        }
        $_SESSION['preference_langue'] = $choix;
        $_SESSION['source_langue'] = 'session';
        definirLangue($choix === 'auto' ? detecterLangueNavigateur() : $choix);
    }

    return true;
}

// Protection des pages privées

function exigerConnexion(): void
{
    header('Cache-Control: no-store');

    if (!utilisateurConnecte()) {
        header('Location: /login.php');
        exit;
    }
}

// Protection des fonctions administrateur

function exigerAdministrateur(): void
{
    exigerConnexion();

    if ($_SESSION['role'] !== 'administrateur') {
        http_response_code(403);
        exit(t('commun.acces_interdit'));
    }
}
