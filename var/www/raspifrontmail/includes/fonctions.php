<?php

declare(strict_types=1);

/*
 * RASPIFRONTMAIL
 * Fonctions communes
 *
 * Version : 1.2.0
 * Support multilingue
 * Configuration générale de l'application
 *
 * ASSYSM - Décembre 2026
 */

require_once __DIR__ . '/traduction.php';

// ============================================================
// Configuration générale de l'application
// ============================================================

function configurationApplication(): array
{
    static $configuration = null;

    if ($configuration !== null) {
        return $configuration;
    }

    $fichier = __DIR__ . '/../config/application.php';

    if (!is_readable($fichier)) {
        throw new RuntimeException(
            'Configuration application inaccessible.'
        );
    }

    $donnees = require $fichier;

    if (!is_array($donnees)) {
        throw new RuntimeException(
            'Configuration application invalide.'
        );
    }

    $configuration = $donnees;

    return $configuration;
}

// ============================================================
// Adresse publique de l'application
// ============================================================

function urlSite(): string
{
    $configuration = configurationApplication();

    $url = $configuration['url_site'] ?? null;

    if (!is_string($url)) {
        throw new RuntimeException(
            'URL publique non configuree.'
        );
    }

    $url = rtrim(trim($url), '/');

    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        throw new RuntimeException(
            'URL publique invalide.'
        );
    }

    $composants = parse_url($url);

    if (
        $composants === false
        || strtolower($composants['scheme'] ?? '') !== 'https'
        || empty($composants['host'])
        || isset($composants['user'])
        || isset($composants['pass'])
        || isset($composants['query'])
        || isset($composants['fragment'])
    ) {
        throw new RuntimeException(
            'URL publique HTTPS invalide.'
        );
    }

    return $url;
}

// ============================================================
// Fuseau horaire de présentation
// ============================================================

function fuseauHoraire(): DateTimeZone
{
    static $fuseau = null;

    if ($fuseau instanceof DateTimeZone) {
        return $fuseau;
    }

    $configuration = configurationApplication();

    $identifiant = $configuration['fuseau_horaire'] ?? null;

    if (
        !is_string($identifiant)
        || trim($identifiant) === ''
    ) {
        throw new RuntimeException(
            'Fuseau horaire non configure.'
        );
    }

    $fuseau = new DateTimeZone(
        trim($identifiant)
    );

    return $fuseau;
}

// ============================================================
// Protection des chaînes affichées
// ============================================================

function h(mixed $valeur): string
{
    return htmlspecialchars(
        (string) $valeur,
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

// ============================================================
// Conversion des dates UTC vers l'heure locale
// ============================================================

function dateLocale(?string $date): string
{
    if ($date === null || $date === '') {
        return t('commun.inconnue');
    }

    $parametres = parametresLangue();

    return (new DateTimeImmutable(
        $date,
        new DateTimeZone('UTC')
    ))->setTimezone(
        fuseauHoraire()
    )->format(
        $parametres['format_date_heure']
    );
}

// ============================================================
// Ancienneté d'un relevé en secondes
// ============================================================

function ageReleve(?string $date): ?int
{
    if ($date === null || $date === '') {
        return null;
    }

    $timestamp = (new DateTimeImmutable(
        $date,
        new DateTimeZone('UTC')
    ))->getTimestamp();

    return time() - $timestamp;
}

// ============================================================
// Formatage des nombres
// ============================================================

function nombre(
    mixed $valeur,
    int $decimales = 0
): string {

    if ($valeur === null) {
        return '—';
    }

    $parametres = parametresLangue();

    return number_format(
        (float) $valeur,
        $decimales,
        $parametres['separateur_decimal'],
        $parametres['separateur_milliers']
    );
}

// ============================================================
// Conversion des octets
// ============================================================

function tailleOctets(?int $octets): string
{
    if ($octets === null) {
        return t('commun.inconnue');
    }

    $parametres = parametresLangue();

    $unites = $parametres['unites_octets'];

    $taille = (float) $octets;
    $i = 0;

    while (
        $taille >= 1024
        && $i < count($unites) - 1
    ) {
        $taille /= 1024;
        $i++;
    }

    return nombre(
        $taille,
        $i === 0 ? 0 : 2
    ) . ' ' . $unites[$i];
}

// ============================================================
// Calcul d'un pourcentage
// ============================================================

function pourcentage(
    ?float $valeur,
    ?float $total
): ?float {

    if (
        $valeur === null
        || $total === null
        || $total <= 0
    ) {
        return null;
    }

    return round(
        100 * $valeur / $total,
        2
    );
}

// ============================================================
// Formatage du temps de fonctionnement
// ============================================================

function duree(?int $secondes): string
{
    if ($secondes === null) {
        return t('commun.inconnue');
    }

    $jours = intdiv($secondes, 86400);

    $heures = intdiv(
        $secondes % 86400,
        3600
    );

    $minutes = intdiv(
        $secondes % 3600,
        60
    );

    return t(
        'commun.format_duree',
        [
            'jours' => $jours,
            'heures' => sprintf('%02d', $heures),
            'minutes' => sprintf('%02d', $minutes)
        ]
    );
}
