<?php
declare(strict_types=1);

function cleCodeAntivirus(string $code): ?string {
    return [
        'aucun_changement' => 'texte_079',
        'parametres_ok' => 'texte_080',
        'restauration_ok' => 'texte_082',
        'restauration_non_confirmee' => 'texte_081',
        'comparaison_obsolete' => 'texte_130',
        'flux_incompatible' => 'texte_078',
        'identifiant_invalide' => 'texte_134',
        'parametres_invalides' => 'texte_116',
        'action_invalide' => 'texte_113',
        'erreur_generique' => 'texte_084',
        'maint_echec' => 'texte_110',
        'resultat_indisponible' => 'texte_109',
        'limites_incoherentes' => 'limites_incoherentes',
        'postfix_taille_incompatible' => 'postfix_taille_incompatible',
        'milter_taille_incompatible' => 'milter_taille_incompatible',
        'permissions_invalides' => 'permissions_invalides',
        'moteur_indisponible' => 'moteur_indisponible',
        'reponse_invalide' => 'reponse_invalide',
        'eicar_echec' => 'eicar_echec',
        'actualisation_attente' => 'actualisation_attente',
        'operation_cours' => 'operation_cours',
        'empreinte_invalide' => 'empreinte_invalide',
        'commande_echec' => 'commande_echec',
        'delai_depasse' => 'delai_depasse',
        'sauvegarde_invalide' => 'sauvegarde_invalide',
        'fichier_invalide' => 'fichier_invalide',
        'configuration_invalide' => 'configuration_invalide',
        'maint_services' => 'maint_services',
        'maint_pong' => 'maint_pong',
        'maint_eicar' => 'maint_eicar',
        'maint_freshclam' => 'maint_freshclam',
        'maint_journaux' => 'maint_journaux',
        'maint_reload' => 'maint_reload',
        'maint_journaux_reload' => 'maint_journaux_reload',
        'maint_restart' => 'maint_restart',
        'execution_ok' => 'execution_ok',
        'restauration_terminee' => 'restauration_terminee',
        'execution_echec' => 'execution_echec',
    ][$code] ?? null;
}

function marqueursAntivirus(string $sortie): array {
    preg_match_all('/^FRONTMAIL_(MESSAGE|CODE_ERREUR)=([a-z_]+)(?:\|([0-9]+))?\r?$/m', $sortie, $m, PREG_SET_ORDER);
    return $m;
}

function codeAntivirusPresent(string $sortie, string $code): bool {
    foreach (marqueursAntivirus($sortie) as $m) {
        if ($m[2] === $code) return true;
    }
    return false;
}

function traduireMarqueurAntivirus(array $m): ?string {
    $cle = cleCodeAntivirus($m[2]);
    if ($cle === null) return null;
    return t('antivirus.' . $cle, ['secondes' => $m[3] ?? '']);
}

function traduireErreurAntivirus(string $sortie, string $repli): string {
    foreach (array_reverse(marqueursAntivirus($sortie)) as $m) {
        if ($m[1] === 'CODE_ERREUR') {
            return traduireMarqueurAntivirus($m) ?? t('antivirus.' . $repli);
        }
    }
    return t('antivirus.' . $repli);
}

function traduireSortieAntivirus(string $sortie): string {
    $lignes = [];
    foreach (explode("\n", $sortie) as $ligne) {
        $m = marqueursAntivirus($ligne);
        if ($m !== []) {
            $texte = traduireMarqueurAntivirus($m[0]);
            if ($texte !== null) {
                if ($lignes !== []) array_pop($lignes);
                $lignes[] = $texte;
            }
        } else {
            $lignes[] = $ligne;
        }
    }
    return implode("\n", $lignes);
}
