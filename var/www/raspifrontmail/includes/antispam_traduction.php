<?php
declare(strict_types=1);

function codeAntispam(string $sortie, bool $succes = false): ?string
{
    $prefixe = $succes ? 'RESULTAT' : 'ERREUR';
    if (!preg_match('/(?:^|\n)FRONTMAIL_CODE_' . $prefixe . '=([a-z_]+)\s*$/D', $sortie, $m)) {
        return null;
    }
    $codes = $succes ? ['aucun_changement', 'parametres_ok'] : [
        'action_interdite',
        'arguments_invalides',
        'auto_necessite_bayes',
        'bayes_invalides',
        'classification_invalide',
        'commande_echec',
        'config_inattendue',
        'conflit',
        'delai_depasse',
        'entete_from_absente',
        'entetes_incompletes',
        'entree_existante',
        'entree_introuvable',
        'entree_parametres_invalides',
        'erreur_generique',
        'execution_invalide',
        'fichier_taille',
        'message_vide',
        'permissions_invalides',
        'rejet_inferieur',
        'rejet_limites',
        'restauration_non_confirmee',
        'restauration_ok',
        'sa_learn_echec',
        'sa_learn_resultat_invalide',
        'separateur_absent',
        'spam_invalide',
        'spam_limites',
        'taille_limites',
        'type_invalide',
    ];
    return in_array($m[1], $codes, true) ? $m[1] : null;
}

function traduireErreurAntispam(string $sortie, string $repli): string
{
    return t('antispam.' . (codeAntispam($sortie) ?? $repli));
}
