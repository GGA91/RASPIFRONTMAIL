<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Configuration générale - Modèle d'installation
 *
 * General configuration - Installation template
 *
 * ASSYSM - Décembre 2026
 * Version 1.0.0
 *
 * Copier ce fichier vers application.php.
 * Copy this file to application.php.
 */

return [

    /*
     * Adresse publique HTTPS de l'application.
     * Public HTTPS URL of the application.
     *
     * Sans barre oblique finale.
     * Without trailing slash.
     */

    'url_site' => 'https://frontmail.example.com',

    /*
     * Fuseau horaire de présentation et des statistiques.
     * Display and statistics timezone.
     */

    'fuseau_horaire' => 'UTC',

    /*
     * Fuseau horaire utilisé lors de la création
     * des sauvegardes antivirus.
     *
     * Timezone used when creating antivirus backups.
     *
     * Doit correspondre au fuseau horaire du producteur
     * des sauvegardes.
     *
     * Must match the timezone used by the backup producer.
     */

    'fuseau_horaire_sauvegardes' => 'UTC',

];
