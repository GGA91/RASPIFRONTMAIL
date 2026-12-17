<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Configuration du moteur multilingue
 *
 * Version : 1.0.0
 */

return [

    /*
     * Langue par défaut de l'installation.
     */

    'langue_defaut' => 'fr',

    /*
     * Langue utilisée lorsqu'une traduction
     * n'est pas disponible.
     */

    'langue_secours' => 'fr',

    /*
     * Détection automatique de la langue
     * du navigateur.
     */

    'detection_navigateur' => true,

    /*
     * Langues disponibles.
     */

    'langues' => [

        'fr' => [

            'nom' => 'Français',
            'locale' => 'fr-FR',

            'format_date' => 'd/m/Y',
            'format_heure' => 'H:i:s',
            'format_date_heure' => 'd/m/Y H:i:s',

            'separateur_decimal' => ',',
            'separateur_milliers' => ' ',

            'unites_octets' => [
                'o',
                'Kio',
                'Mio',
                'Gio',
                'Tio'
            ],

            'direction' => 'ltr',

        ],

        'en' => [

            'nom' => 'English',
            'locale' => 'en-GB',

            'format_date' => 'Y-m-d',
            'format_heure' => 'H:i:s',
            'format_date_heure' => 'Y-m-d H:i:s',

            'separateur_decimal' => '.',
            'separateur_milliers' => ',',

            'unites_octets' => [
                'B',
                'KiB',
                'MiB',
                'GiB',
                'TiB'
            ],

            'direction' => 'ltr',

        ],

    ],

];
