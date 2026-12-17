<?php

declare(strict_types=1);

/* RASPIFRONTMAIL — Interface du diagnostic SMTP, version 1.0 */
require_once __DIR__ . '/routage_smtp.php';

function serveurDiagnosticSMTP(string $identifiant): array
{
    $configuration = consulterRoutageSMTP()['configuration'];
    $serveur = $configuration['serveurs'][$identifiant] ?? null;
    if (!is_array($serveur)) {
        throw new InvalidArgumentException('Serveur SMTP inconnu.');
    }
    return $serveur;
}

function executerDiagnosticSMTP(string $identifiant, bool $tls): array
{
    // La destination est relue depuis le moteur, jamais depuis le formulaire.
    $serveur = serveurDiagnosticSMTP($identifiant);
    $commande = [
        '/usr/bin/timeout', '--kill-after=2s', '25s',
        '/usr/local/sbin/frontmail-diagnostic-smtp',
        $serveur['serveur'], (string) $serveur['port']
    ];
    if ($tls) {
        $commande[] = '--tls';
    }
    $processus = proc_open($commande, [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => ['file', '/dev/null', 'w']
    ], $tubes, '/', ['PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8']);
    if (!is_resource($processus)) {
        throw new RuntimeException('Impossible de lancer le diagnostic.');
    }
    try {
        $sortie = stream_get_contents($tubes[1], 524289);
    } finally {
        fclose($tubes[1]);
        $code = proc_close($processus);
    }
    if ($code !== 0 || $sortie === false || strlen($sortie) > 524288) {
        throw new RuntimeException('Échec technique du diagnostic (code ' . $code . ').');
    }
    $r = json_decode($sortie, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($r) || ($r['version_module'] ?? null) !== '1.1'
        || ($r['serveur'] ?? null) !== strtolower(trim($serveur['serveur']))
        || ($r['port'] ?? null) !== $serveur['port']
        || !is_bool($r['succes'] ?? null)
        || !is_array($r['dns'] ?? null) || !is_array($r['tcp'] ?? null)
        || !is_array($r['smtp'] ?? null) || !is_array($r['tls'] ?? null)
        || ($r['tls']['demande'] ?? null) !== $tls) {
        throw new RuntimeException('Réponse du diagnostic non reconnue.');
    }
    // Un résultat négatif est un diagnostic valide, pas une exception.
    return ['serveur' => $serveur, 'diagnostic' => $r];
}

/** Traduit les statuts du moteur 1.1 sans modifier son contrat JSON. */
function libelleDiagnosticSMTP(array $resultat, bool $global = false): string
{
    $statut = $resultat['statut'] ?? '';
    if ($global && $statut === 'disponible' && ($resultat['tls']['succes'] ?? false)) {
        $statut = 'disponible_tls';
    }
    $statuts = [
        'non_teste',
        'disponible',
        'disponible_tls',
        'delai_global_depasse',
        'erreur_dns',
        'delai_connexion_depasse',
        'connexion_refusee',
        'reseau_inaccessible',
        'erreur_tcp',
        'reponse_smtp_excessive',
        'delai_smtp_depasse',
        'connexion_smtp_interrompue',
        'erreur_protocole_smtp',
        'starttls_non_disponible',
        'starttls_refuse',
        'ehlo_tls_refuse',
        'tls_disponible',
        'certificat_tls_invalide',
        'delai_tls_depasse',
        'erreur_negociation_tls',
        'erreur_connexion_tls',
        'banniere_smtp_invalide',
        'ehlo_refuse',
        'erreur_technique',
        'erreur_supervision',
        'erreur_arguments',
    ];
    return t('routage_smtp.diag_' . (in_array($statut, $statuts, true) ? $statut : 'inconnu'));
}

/** Conserve le diagnostic original en complément des résultats négatifs. */
function detailDiagnosticSMTP(array $resultat): ?string
{
    $message = $resultat['message'] ?? $resultat['erreur'] ?? null;
    return !($resultat['succes'] ?? false) && is_string($message) && $message !== '' ? $message : null;
}

function libelleAvertissementDiagnosticSMTP(array $smtp): ?string
{
    if (empty($smtp['avertissement'])) { return null; }
    if (isset($smtp['code_quit']) && $smtp['code_quit'] !== 221) {
        return t('routage_smtp.diag_quit_inattendu', ['code' => (string)$smtp['code_quit']]);
    }
    if (str_starts_with($smtp['avertissement'], 'Fermeture SMTP incomplete : ')) {
        return t('routage_smtp.diag_fermeture_incomplete');
    }
    return t('routage_smtp.diag_avertissement_inconnu');
}
