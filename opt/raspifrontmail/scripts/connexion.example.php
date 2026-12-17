<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Configuration MariaDB des collecteurs
 * MariaDB collector configuration
 *
 * ASSYSM - Décembre 2026
 * Version 1.0.0
 *
 * Copier ce fichier vers connexion.php.
 * Copy this file to connexion.php.
 *
 * Adapter les paramètres de connexion.
 * Adjust the connection settings.
 */

date_default_timezone_set('UTC');

function connexionDB(): PDO
{
    return new PDO(
        'mysql:host=localhost;dbname=frontmail;charset=utf8mb4',
        'frontmail_collector',
        'REPLACE_WITH_DATABASE_PASSWORD',
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false
        ]
    );
}
