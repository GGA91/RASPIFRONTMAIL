<?php

declare(strict_types=1);

require_once __DIR__ . '/traduction.php';

/*
 * RASPIFRONTMAIL
 * Interface PHP du moteur de routage SMTP
 *
 * Version : 1.1
 */

class ErreurMoteurRoutageSMTP extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $codeErreur,
        public readonly array $parametresErreur
    ) {
        parent::__construct($message);
    }
}

function executerRoutageSMTP(
    string $action,
    ?array $demande = null
): array
{
    if (!in_array(
        $action,
        ['consulter', 'verifier', 'simuler', 'appliquer'],
        true
    )) {
        throw new InvalidArgumentException(
            'Action de routage non autorisée.'
        );
    }

    $commande = [
        '/usr/bin/sudo',
        '-n',
        '/usr/local/sbin/frontmail-gestion-routage-smtp',
        $action
    ];

    $entree = $demande === null
        ? ''
        : json_encode(
            $demande,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
        ) . "\n";

    $descripteurs = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['redirect', 1]
    ];

    $processus = proc_open(
        $commande,
        $descripteurs,
        $tubes,
        '/'
    );

    if (!is_resource($processus)) {
        throw new RuntimeException(
            'Impossible de démarrer le moteur SMTP.'
        );
    }

    try {

        if ($entree !== '') {

            $position = 0;
            $longueur = strlen($entree);

            while ($position < $longueur) {

                $ecrits = fwrite(
                    $tubes[0],
                    substr($entree, $position)
                );

                if ($ecrits === false || $ecrits === 0) {
                    throw new RuntimeException(
                        'Transmission JSON impossible.'
                    );
                }

                $position += $ecrits;
            }
        }

        fclose($tubes[0]);

        $sortie = stream_get_contents($tubes[1]);

        if ($sortie === false) {
            throw new RuntimeException(
                'Lecture de la réponse impossible.'
            );
        }

        fclose($tubes[1]);

    } finally {

        foreach ($tubes as $tube) {

            if (is_resource($tube)) {
                fclose($tube);
            }
        }

        $codeRetour = proc_close($processus);
    }

    $resultat = json_decode(
        $sortie,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (!is_array($resultat)) {
        throw new RuntimeException(
            'Réponse du moteur SMTP invalide.'
        );
    }

    if (
        $codeRetour !== 0
        || ($resultat['succes'] ?? true) === false
    ) {
        if (is_string($resultat['code_erreur'] ?? null)) {
            throw new ErreurMoteurRoutageSMTP(
                (string) ($resultat['erreur'] ?? 'Operation de routage refusee.'),
                $resultat['code_erreur'],
                is_array($resultat['parametres_erreur'] ?? null) ? $resultat['parametres_erreur'] : []
            );
        }
        throw new RuntimeException(
            (string) (
                $resultat['erreur']
                ?? 'Opération de routage refusée.'
            )
        );
    }

    return $resultat;
}


function consulterRoutageSMTP(): array
{
    $resultat = executerRoutageSMTP(
        'consulter'
    );

    $configuration =
        $resultat['configuration'] ?? null;

    if (
        !is_array($configuration)
        || ($configuration['version'] ?? null) !== 2
        || !is_array($configuration['serveurs'] ?? null)
        || !is_array($configuration['domaines'] ?? null)
        || !is_array($configuration['destinataires'] ?? null)
        || !is_array($resultat['transports'] ?? null)
        || !is_bool($resultat['transaction_presente'] ?? null)
    ) {
        throw new RuntimeException(
            'Structure de routage SMTP non reconnue.'
        );
    }

    return $resultat;
}


function simulerRoutageSMTP(array $demande): array
{
    return executerRoutageSMTP(
        'simuler',
        $demande
    );
}


function appliquerRoutageSMTP(array $demande): array
{
    return executerRoutageSMTP(
        'appliquer',
        $demande
    );
}


function domainesServeurSMTP(
    array $configuration,
    string $identifiant
): array
{
    $domaines = [];

    foreach (
        $configuration['domaines']
        as $domaine => $serveur
    ) {
        if ($serveur === $identifiant) {
            $domaines[] = $domaine;
        }
    }

    sort($domaines, SORT_STRING);

    return $domaines;
}


function destinatairesServeurSMTP(
    array $configuration,
    string $identifiant
): array
{
    $destinataires = [];

    foreach (
        $configuration['destinataires']
        as $adresse => $serveur
    ) {
        if ($serveur === $identifiant) {
            $destinataires[] = $adresse;
        }
    }

    sort($destinataires, SORT_STRING);

    return $destinataires;
}


function libelleServeurSMTP(array $serveur): string
{
    return sprintf(
        '%s — %s:%d',
        $serveur['description'],
        $serveur['serveur'],
        $serveur['port']
    );
}


function journalRoutageSMTP(
    string $message,
    int $priorite = LOG_INFO
): void
{
    openlog(
        'frontmail-web',
        LOG_PID,
        LOG_AUTH
    );

    syslog(
        $priorite,
        sprintf(
            '%s - utilisateur ID %d - IP %s',
            $message,
            (int) ($_SESSION['utilisateur_id'] ?? 0),
            adresseIP()
        )
    );

    closelog();
}

/** Traduction à la frontière de présentation ; les erreurs moteur restent intactes. */
function traduireErreurRoutageSMTP(string $message): string
{
    return match ($message) {
        'Serveur SMTP inconnu.' => t('routage_smtp.inconnu'),
        'Transaction en attente de récupération.' => t('routage_smtp.transaction'),
        'Opération interdite : ce serveur SMTP possède encore des affectations.' => t('routage_smtp.affectations_interdit'),
        'Confirmation invalide ou expirée. Recommencez la simulation.' => t('routage_smtp.confirmation_invalide'),
        'La configuration a changé. Recommencez la simulation.' => t('routage_smtp.configuration_changee'),
        'Action non autorisée.' => t('routage_smtp.action_interdite'),
        'Description du serveur invalide.' => t('routage_smtp.description_invalide'),
        'Adresse IPv4 ou nom DNS invalide.' => t('routage_smtp.adresse_invalide'),
        'Le port SMTP doit être compris entre 1 et 65535.' => t('routage_smtp.port_intervalle'),
        'Paramètres invalides.' => t('routage_smtp.parametres_invalides'),
        'Description invalide.' => t('routage_smtp.description_invalide_court'),
        'Port SMTP invalide.' => t('routage_smtp.port_invalide'),
        'Aucune modification demandée.' => t('routage_smtp.aucune_modification'),
        'Mode de diagnostic inconnu.' => t('routage_smtp.mode_inconnu'),
        default => t('routage_smtp.operation_impossible')
    };
}

function traduireErreurMoteurRoutageSMTP(ErreurMoteurRoutageSMTP $erreur): string
{
    $cle = match ($erreur->codeErreur) {
        'domaine_existant' => 'routage_smtp.moteur_domaine_existant',
        'domaine_inconnu' => 'routage_smtp.moteur_domaine_inconnu',
        'dernier_domaine' => 'routage_smtp.moteur_dernier_domaine',
        'domaine_destinataires' => 'routage_smtp.moteur_domaine_destinataires',
        'domaine_sous_domaines' => 'routage_smtp.moteur_domaine_sous_domaines',
        'domaine_file_attente' => 'routage_smtp.moteur_domaine_file_attente',
        'domaine_routes_individuelles' => 'routage_smtp.moteur_domaine_routes_individuelles',
        'serveur_utilise' => 'routage_smtp.moteur_serveur_utilise',
        'serveur_inactif' => 'routage_smtp.moteur_serveur_inactif',
        'serveur_inconnu' => 'routage_smtp.moteur_serveur_inconnu',
        'configuration_incoherente' => 'routage_smtp.moteur_configuration_incoherente',
        'transaction_presente' => 'routage_smtp.moteur_transaction_presente',
        'nom_domaine_invalide' => 'routage_smtp.moteur_nom_domaine_invalide',
        default => 'routage_smtp.operation_impossible'
    };
    if ($erreur->codeErreur === 'domaine_destinataires') {
        $nombre = $erreur->parametresErreur['nombre'] ?? null;
        if (!is_int($nombre) || $nombre < 1) {
            return t('routage_smtp.operation_impossible');
        }
        return t($cle, ['nombre' => nombre($nombre)]);
    }
    return t($cle);
}
