<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Moteur central de traduction
 *
 * Version : 1.0.0
 */

// ============================================================
// Chargement de la configuration
// ============================================================

function configurationLangues(): array
{
    static $configuration = null;

    if ($configuration === null) {
        $configuration = require
            __DIR__ . '/../config/langues.php';
    }

    return $configuration;
}

// ============================================================
// Liste des langues disponibles
// ============================================================

function languesDisponibles(): array
{
    return configurationLangues()['langues'];
}

// ============================================================
// Validation d'une langue
// ============================================================

function langueValide(mixed $langue): bool
{
    return is_string($langue)
        && array_key_exists(
            $langue,
            languesDisponibles()
        );
}

// ============================================================
// Langue par défaut
// ============================================================

function langueDefaut(): string
{
    $langue = configurationLangues()['langue_defaut'];

    return langueValide($langue) ? $langue : 'fr';
}

// ============================================================
// Langue de secours
// ============================================================

function langueSecours(): string
{
    $langue = configurationLangues()['langue_secours'];

    return langueValide($langue) ? $langue : 'fr';
}

// ============================================================
// Normalisation d'un code de langue
// ============================================================

function normaliserLangue(string $langue): ?string
{
    $langue = strtolower(
        str_replace('_', '-', trim($langue))
    );

    foreach (array_keys(languesDisponibles()) as $code) {

        if (strtolower($code) === $langue) {
            return $code;
        }
    }

    $languePrincipale = explode('-', $langue)[0];

    foreach (array_keys(languesDisponibles()) as $code) {

        if (strtolower($code) === $languePrincipale) {
            return $code;
        }
    }

    return null;
}

// ============================================================
// Détection de la langue du navigateur
// ============================================================

function detecterLangueNavigateur(): string
{
    $configuration = configurationLangues();

    if (empty($configuration['detection_navigateur'])) {
        return langueDefaut();
    }

    $entete = substr(
        $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '',
        0,
        4096
    );

    if ($entete === '') {
        return langueDefaut();
    }

    $candidats = [];

    foreach (explode(',', $entete) as $position => $element) {

        $parties = explode(';', trim($element));

        $code = trim($parties[0]);

        if ($code === '') {
            continue;
        }

        $priorite = 1.0;

        foreach (array_slice($parties, 1) as $parametre) {

            if (preg_match(
                '/^q\s*=\s*(.+)$/i',
                trim($parametre),
                $correspondance
            )) {

                $valeur = trim($correspondance[1]);

                if (!preg_match(
                    '/^(?:0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)$/D',
                    $valeur
                )) {
                    $priorite = 0.0;
                    break;
                }

                $priorite = (float) $valeur;
            }
        }

        if ($priorite <= 0.0) {
            continue;
        }

        $candidats[] = [
            'code'     => $code,
            'priorite' => $priorite,
            'position' => $position
        ];
    }

    usort(
        $candidats,
        static function (array $a, array $b): int {

            return ($b['priorite'] <=> $a['priorite'])
                ?: ($a['position'] <=> $b['position']);
        }
    );

    foreach ($candidats as $candidat) {

        if ($candidat['code'] === '*') {
            continue;
        }

        $langue = normaliserLangue($candidat['code']);

        if ($langue !== null) {
            return $langue;
        }
    }

    return langueDefaut();
}

// ============================================================
// Langue courante
// ============================================================

function langueCourante(): string
{
    $langue = $_SESSION['langue'] ?? null;

    if (langueValide($langue)) {
        return $langue;
    }

    return detecterLangueNavigateur();
}

// ============================================================
// Modification de la langue de la session
// ============================================================

function definirLangue(string $langue): bool
{
    if (!langueValide($langue)) {
        return false;
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }

    $_SESSION['langue'] = $langue;

    return true;
}

// ============================================================
// Paramètres régionaux
// ============================================================

function parametresLangue(?string $langue = null): array
{
    $langue = $langue ?? langueCourante();

    if (!langueValide($langue)) {
        $langue = langueDefaut();
    }

    return languesDisponibles()[$langue];
}

// ============================================================
// Chargement d'un dictionnaire
// ============================================================

function chargerDictionnaire(
    string $langue,
    string $module
): array {

    static $cache = [];

    if (!langueValide($langue)) {
        return [];
    }

    // Protection contre les traversées de répertoires.

    if (!preg_match(
        '/^[a-z][a-z0-9_]*$/D',
        $module
    )) {
        return [];
    }

    if (isset($cache[$langue][$module])) {
        return $cache[$langue][$module];
    }

    $fichier = __DIR__
        . '/../langues/'
        . $langue
        . '/'
        . $module
        . '.php';

    if (!is_file($fichier) || !is_readable($fichier)) {

        $cache[$langue][$module] = [];

        return [];
    }

    $dictionnaire = require $fichier;

    if (!is_array($dictionnaire)) {

        error_log(
            'RASPIFRONTMAIL : dictionnaire invalide : '
            . $fichier
        );

        $dictionnaire = [];
    }

    $cache[$langue][$module] = $dictionnaire;

    return $dictionnaire;
}

// ============================================================
// Recherche d'une traduction
// ============================================================

function rechercherTraduction(
    string $langue,
    string $cle
): ?string {

    $parties = explode('.', $cle, 2);

    if (count($parties) !== 2) {
        return null;
    }

    [$module, $identifiant] = $parties;

    $dictionnaire = chargerDictionnaire(
        $langue,
        $module
    );

    $traduction = $dictionnaire[$identifiant] ?? null;

    return is_string($traduction)
        ? $traduction
        : null;
}

// ============================================================
// Fonction principale de traduction
// ============================================================

function t(
    string $cle,
    array $parametres = [],
    ?string $langue = null
): string {

    $langue = $langue ?? langueCourante();

    if (!langueValide($langue)) {
        $langue = langueDefaut();
    }

    $traduction = rechercherTraduction(
        $langue,
        $cle
    );

    // Recherche dans la langue de secours.

    if (
        $traduction === null
        && $langue !== langueSecours()
    ) {

        $traduction = rechercherTraduction(
            langueSecours(),
            $cle
        );
    }

    // Traduction absente de tous les dictionnaires.

    if ($traduction === null) {

        static $manquantes = [];

        $identifiant = $langue . ':' . $cle;

        if (!isset($manquantes[$identifiant])) {

            error_log(
                'RASPIFRONTMAIL : traduction manquante : '
                . $identifiant
            );

            $manquantes[$identifiant] = true;
        }

        return $cle;
    }

    // Remplacement des paramètres nommés.

    $remplacements = [];

    foreach ($parametres as $nom => $valeur) {

        if (
            !is_scalar($valeur)
            && $valeur !== null
        ) {
            continue;
        }

        $remplacements['{' . $nom . '}'] =
            (string) $valeur;
    }

    return strtr(
        $traduction,
        $remplacements
    );
}
