<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Configuration MariaDB - Modèle d'installation
 * MariaDB configuration - Installation template
 *
 * ASSYSM - Décembre 2026
 * Version 1.0.0
 *
 * Copier ce fichier vers database.php.
 * Copy this file to database.php.
 *
 * Adapter les paramètres de connexion.
 * Adjust the connection settings.
 */

date_default_timezone_set('UTC');

function connexionDB(): PDO
{
    $pdo = new PDO(
        'mysql:host=localhost;dbname=frontmail;charset=utf8mb4',
        'frontmail_user',
        'REPLACE_WITH_DATABASE_PASSWORD',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );

    /*
     * Toutes les dates SQL de la session sont en UTC.
     * All SQL session dates use UTC.
     */

    $pdo->exec("SET time_zone = '+00:00'");

    return $pdo;
}
