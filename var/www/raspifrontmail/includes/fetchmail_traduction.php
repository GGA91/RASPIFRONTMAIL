<?php
declare(strict_types=1);

function traduireErreurFetchmailPresentation(string $message): string {
    return match ($message) {
        'Demande Fetchmail trop volumineuse.' => t('fetchmail.json_taille'),
        'Impossible de lancer la commande Fetchmail.' => t('fetchmail.commande_echec'),
        'Transmission JSON impossible.' => t('fetchmail.json_transmission'),
        'Lecture du resultat Fetchmail impossible.' => t('fetchmail.lecture_echec'),
        'Reponse JSON Fetchmail invalide.' => t('fetchmail.json_invalide'),
        'Format de reponse Fetchmail invalide.' => t('fetchmail.format_invalide'),
        'Consultation de l\'etat Fetchmail impossible.' => t('fetchmail.etat_inaccessible'),
        'Consultation des comptes Fetchmail impossible.' => t('fetchmail.comptes_inaccessibles'),
        'Compte Fetchmail introuvable ou non unique.' => t('fetchmail.compte_introuvable'),
        'Action Fetchmail non autorisee.' => t('fetchmail.action_lib_interdite'),
        'Resultat de gestion Fetchmail invalide.' => t('fetchmail.resultat_invalide'),
        'Code retour Fetchmail incoherent.' => t('fetchmail.code_incoherent'),
        default => $message
    };
}

// Traduction des codes du moteur, sans exposition de la sortie brute.
function traduireResultatGestionFetchmail(array $resultat, string $repli): string
{
    $code = $resultat['code_erreur'] ?? null;
    $codes = [
        'action_interdite',
        'adresse_invalide',
        'compte_introuvable',
        'desactiver_avant_supprimer',
        'desactiver_port',
        'destination_non_prise',
        'json_invalide',
        'json_taille',
        'mdp_invalide',
        'moteur_application_restauree',
        'moteur_arret_non_confirme',
        'moteur_ast_invalide',
        'moteur_autorisation_changee',
        'moteur_autorisation_intervention',
        'moteur_bloc_inconnu',
        'moteur_bloc_multiple',
        'moteur_candidat_invalide',
        'moteur_champ_booleen',
        'moteur_champ_caractere',
        'moteur_champ_longueur',
        'moteur_champ_type',
        'moteur_compte_existant',
        'moteur_comptes_changes',
        'moteur_comptes_nombre',
        'moteur_configuration_changee',
        'moteur_configuration_divergente',
        'moteur_configuration_inconnue',
        'moteur_configuration_refusee',
        'moteur_demarrage_echec',
        'moteur_destinataire_absent',
        'moteur_destinataire_inconnu',
        'moteur_directive_invalide',
        'moteur_dns_invalide',
        'moteur_etat_admin',
        'moteur_etat_initial',
        'moteur_generation_incoherente',
        'moteur_generation_introuvable',
        'moteur_interne',
        'moteur_journal_champ',
        'moteur_journal_invalide',
        'moteur_journal_permissions',
        'moteur_journal_taille',
        'moteur_maintenance_cours',
        'moteur_options_changees',
        'moteur_parametre_interdit',
        'moteur_parametres_supplementaires',
        'moteur_pid_absent',
        'moteur_pid_instable',
        'moteur_pid_verification',
        'moteur_privileges',
        'moteur_protections_insuffisantes',
        'moteur_recuperation_requise',
        'moteur_restauration_incomplete',
        'moteur_restauration_nombre',
        'moteur_restauration_non_conforme',
        'moteur_sauvegarde_empreinte',
        'moteur_sauvegarde_securite',
        'moteur_serveurs_nombre',
        'moteur_service_incompatible',
        'moteur_service_indisponible',
        'moteur_socket_indisponible',
        'moteur_systemd_echec',
        'moteur_utilisateurs_nombre',
        'port_invalide',
        'protocole_interdit',
    ];
    return is_string($code) && in_array($code, $codes, true)
        ? t('fetchmail.' . $code)
        : t($repli);
}

// Traduction des messages balises de maintenance; les sorties natives restent intactes.
function traduireMaintenanceFetchmail(string $sortie): array
{
    $codes = [
        'maint_arguments',
        'maint_action',
        'maint_verif_services',
        'maint_verif_sockets',
        'maint_dependances_ok',
        'maint_etat',
        'maint_autorisation',
        'maint_demarre',
        'maint_autorise',
        'maint_aucun_compte',
        'maint_attente',
        'maint_arret',
        'maint_arrete',
        'maint_respect_arret',
        'maint_redemarrage',
        'maint_redemarre',
        'maint_releve',
        'maint_signal',
        'maint_releve_transmise',
        'maint_journaux_releve',
        'maint_watchdog',
        'maint_watchdog_ok',
        'maint_journaux_watchdog',
        'maint_watchdog_resultat',
        'maint_termine',
        'maint_err_occupee',
        'maint_err_transaction',
        'maint_err_verification',
        'maint_err_service',
        'maint_err_socket',
        'maint_err_inactif',
        'maint_err_toujours_actif',
        'maint_err_toujours_active',
        'maint_err_restart_sans_compte',
        'maint_err_poll_sans_compte',
    ];
    $lignes = [];
    $attente = false;
    foreach (explode("\n", $sortie) as $ligne) {
        if (preg_match('/^FRONTMAIL_MESSAGE=([a-z_]+)(?:\|(.*))?$/D', $ligne, $m)
            && in_array($m[1], $codes, true) && $lignes !== []) {
            $detail = $m[2] ?? '';
            $lignes[count($lignes) - 1] = t('fetchmail.' . $m[1], ['detail' => $detail]);
            if ($m[1] === 'maint_attente') {
                $attente = true;
            }
        } elseif (preg_match('/^Nombre de comptes actifs : ([0-9]+)$/D', $ligne, $m)) {
            $lignes[] = t('fetchmail.maint_nombre_actifs', ['nombre' => $m[1]]);
        } else {
            $lignes[] = $ligne;
        }
    }
    return ['sortie' => implode("\n", $lignes), 'attente' => $attente];
}
