<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Configuration générale des collecteurs
 * General collector configuration
 *
 * ASSYSM - Décembre 2026
 * Version 1.0.0
 *
 * Copier ce fichier vers configuration.php.
 * Copy this file to configuration.php.
 */

return [

    /*
     * Fuseau horaire source des journaux ClamAV.
     * ClamAV log source timezone.
     *
     * Doit correspondre au fuseau horaire utilisé
     * par les services producteurs des journaux.
     *
     * Must match the timezone used by the
     * services producing the log files.
     */

    'fuseau_horaire_journaux_clamav' => 'UTC',

];