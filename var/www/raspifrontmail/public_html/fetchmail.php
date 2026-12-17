<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('fetchmail.titre_supervision');

$actualisationAuto = true;

$erreur = '';
$donnees = [];


// --------------------------------------------------
// Recuperation des informations Fetchmail
// --------------------------------------------------

try {

    $sortie = [];
    $codeRetour = 1;

    exec(
        '/usr/bin/sudo -n '
        . '/usr/local/sbin/frontmail-etat-fetchmail',
        $sortie,
        $codeRetour
    );

    if ($codeRetour !== 0) {

        throw new RuntimeException(
            'Impossible de récupérer les états Fetchmail.'
        );
    }

    $donnees = json_decode(
        implode("\n", $sortie),
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    if (
        !is_array($donnees)
        || isset($donnees['erreur'])
        || !isset(
            $donnees['fetchmail'],
            $donnees['dependances'],
            $donnees['sockets'],
            $donnees['watchdog'],
            $donnees['timer']
        )
    ) {

        throw new RuntimeException(
            'Informations Fetchmail invalides.'
        );
    }

} catch (Throwable $e) {

    error_log(
        'Supervision Fetchmail : '
        . $e->getMessage()
    );

    $erreur =
        t('fetchmail.erreur_supervision');

    $donnees = [];
}


// --------------------------------------------------
// Fonctions d'affichage
// --------------------------------------------------

function badgeFetchmail(
    string $libelle,
    string $couleur
): string {

    $couleurs = [

        'vert' => '#15803d',

        'rouge' => '#dc2626',

        'orange' => '#b45309',

        'gris' => '#64748b'
    ];

    $code = $couleurs[$couleur]
        ?? $couleurs['gris'];

    return sprintf(
        '<strong style="color:%s">%s</strong>',
        $code,
        h($libelle)
    );
}


function etatServiceFetchmail(
    string $etat
): string {

    return match ($etat) {

        'active' =>
            badgeFetchmail(t('fetchmail.actif'), 'vert'),

        'inactive' =>
            badgeFetchmail(t('fetchmail.inactif'), 'gris'),

        'failed' =>
            badgeFetchmail(t('fetchmail.echec'), 'rouge'),

        'activating' =>
            badgeFetchmail(t('fetchmail.demarrage'), 'orange'),

        'deactivating' =>
            badgeFetchmail(t('fetchmail.arret_cours'), 'orange'),

        default =>
            badgeFetchmail(t('fetchmail.inconnu'), 'orange')
    };
}


function activationFetchmail(
    string $etat
): string {

    return match ($etat) {

        'enabled' =>
            badgeFetchmail(t('fetchmail.active'), 'vert'),

        'disabled' =>
            badgeFetchmail(t('fetchmail.desactive'), 'gris'),

        'static' =>
            badgeFetchmail(t('fetchmail.statique'), 'gris'),

        'masked' =>
            badgeFetchmail(t('fetchmail.masque'), 'rouge'),

        default =>
            badgeFetchmail($etat, 'orange')
    };
}


function dateFetchmail(
    string $date
): string {

    if ($date === '') {

        return t('fetchmail.indisponible_date');
    }

    try {

        $objet = new DateTimeImmutable($date);

        return dateLocale($objet->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'));

    } catch (Throwable) {

        return $date;
    }
}


// --------------------------------------------------
// Libelles des services
// --------------------------------------------------

$libellesServices = [

    'postfix.service' =>
        'Postfix',

    'spamd.service' =>
        'SpamAssassin',

    'clamav-daemon.service' =>
        'ClamAV',

    'spamass-milter-fetchmail.service' =>
        t('fetchmail.milter_spam'),

    'clamav-milter-fetchmail.service' =>
        t('fetchmail.milter_virus')
];


// --------------------------------------------------
// Preparation des informations
// --------------------------------------------------

if ($donnees !== []) {

    $fetchmail = $donnees['fetchmail'];

    $dependances = $donnees['dependances'];

    $sockets = $donnees['sockets'];

    $watchdog = $donnees['watchdog'];

    $timer = $donnees['timer'];

    $informationsTimer =
        $donnees['informations_timer'] ?? [];

    $intervalle = (int)($donnees['intervalle'] ?? 0);

    $operationnel =
        ($donnees['operationnel'] ?? false) === true;

    $arretAdministratif =
        ($donnees['arret_administratif'] ?? false)
        === true;

    $surveillanceActive =
        ($donnees['surveillance_active'] ?? false)
        === true;

    $attenteCompteActif =
        ($donnees['attente_compte_actif'] ?? false)
        === true;

    if ($operationnel) {

        $etatGeneral = badgeFetchmail(
            t('fetchmail.operationnel'),
            'vert'
        );

    } elseif ($arretAdministratif) {

        $etatGeneral = badgeFetchmail(
            t('fetchmail.arret_admin'),
            'gris'
        );

    } elseif ($attenteCompteActif) {

        $etatGeneral = badgeFetchmail(
            t('fetchmail.attente_compte'),
            'gris'
        );

    } else {

        $etatGeneral = badgeFetchmail(
            t('fetchmail.degrade'),
            'rouge'
        );
    }

    if (($watchdog['resultat'] ?? '') === 'success') {

        if (($watchdog['etat'] ?? '') === 'inactive') {

            $etatWatchdog = badgeFetchmail(
                t('fetchmail.attente_normale'),
                'vert'
            );

        } else {

            $etatWatchdog = etatServiceFetchmail(
                $watchdog['etat'] ?? 'unknown'
            );
        }

    } else {

        $etatWatchdog = badgeFetchmail(
            t('fetchmail.anomalie'),
            'orange'
        );
    }
}


// --------------------------------------------------
// Affichage
// --------------------------------------------------

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('fetchmail.supervision')) ?></h2>

<div class="information">

    <?= h(t('fetchmail.supervision_info')) ?>

</div>

<?php if ($erreur !== ''): ?>

    <div class="alerte">

        <?= h($erreur) ?>

    </div>

<?php else: ?>

    <div class="grille">

        <div class="carte">

            <h3><?= h(t('fetchmail.etat_general')) ?></h3>

            <p><?= $etatGeneral ?></p>

            <p>
                <?= h(t('fetchmail.service_label')) ?>
                <?= etatServiceFetchmail(
                    $fetchmail['etat'] ?? 'unknown'
                ) ?>
            </p>

            <p>
                PID :
                <?= (int)($fetchmail['pid'] ?? 0) ?>
            </p>

            <p>
                <?= h(t('fetchmail.demarrage_label')) ?>

                <?= h(dateFetchmail(
                    $fetchmail['demarrage'] ?? ''
                )) ?>
            </p>

        </div>

        <div class="carte">

            <h3><?= h(t('fetchmail.configuration_generale')) ?></h3>

            <p>
                <?= h(t('fetchmail.auto_start')) ?>

                <?= activationFetchmail(
                    $fetchmail['activation'] ?? 'unknown'
                ) ?>
            </p>

            <p>
                <?= h(t('fetchmail.intervalle')) ?>

                <?php if ($intervalle > 0): ?>

                    <strong>
                        <?= h(nombre(round($intervalle / 60, 2), 2)) ?>
                        min
                    </strong>

                    (<?= nombre($intervalle) ?> <?= h(t('fetchmail.secondes')) ?>)

                <?php else: ?>

                    <?= h(t('fetchmail.indisponible_date')) ?>

                <?php endif; ?>

            </p>

        </div>

        <div class="carte">

            <h3><?= h(t('fetchmail.surveillance')) ?></h3>

            <p>
                <?= h(t('fetchmail.timer')) ?>

                <?= $surveillanceActive

                    ? badgeFetchmail(
                        t('fetchmail.actif'),
                        'vert'
                    )

                    : badgeFetchmail(
                        t('fetchmail.surveillance_arretee'),
                        'orange'
                    )
                ?>

            </p>

            <p>
                <?= h(t('fetchmail.auto_start')) ?>

                <?= activationFetchmail(
                    $timer['activation'] ?? 'unknown'
                ) ?>
            </p>

            <p>
                <?= h(t('fetchmail.watchdog')) ?>
                <?= $etatWatchdog ?>
            </p>

            <p>
                <?= h(t('fetchmail.derniere_execution')) ?>

                <?= h(dateFetchmail(
                    $informationsTimer['LastTriggerUSec']
                    ?? ''
                )) ?>
            </p>

        </div>

    </div>


    <!-- Services indispensables -->

    <div class="carte">

        <h3><?= h(t('fetchmail.services')) ?></h3>

        <table>

            <thead>

                <tr>
                    <th><?= h(t('fetchmail.service')) ?></th>
                    <th><?= h(t('fetchmail.etat')) ?></th>
                    <th><?= h(t('fetchmail.activation')) ?></th>
                    <th>PID</th>
                    <th><?= h(t('fetchmail.demarrage')) ?></th>
                </tr>

            </thead>

            <tbody>

                <?php foreach (
                    $dependances as $nom => $service
                ): ?>

                    <tr>

                        <td>
                            <?= h(
                                $libellesServices[$nom]
                                ?? $nom
                            ) ?>
                        </td>

                        <td>
                            <?= etatServiceFetchmail(
                                $service['etat']
                                ?? 'unknown'
                            ) ?>
                        </td>

                        <td>
                            <?= activationFetchmail(
                                $service['activation']
                                ?? 'unknown'
                            ) ?>
                        </td>

                        <td>
                            <?= (int)(
                                $service['pid'] ?? 0
                            ) ?>
                        </td>

                        <td>
                            <?= h(dateFetchmail(
                                $service['demarrage']
                                ?? ''
                            )) ?>
                        </td>

                    </tr>

                <?php endforeach; ?>

            </tbody>

        </table>

    </div>


    <!-- Sockets des milters -->

    <div class="carte">

        <h3><?= h(t('fetchmail.sockets')) ?></h3>

        <table>

            <thead>

                <tr>
                    <th><?= h(t('fetchmail.socket')) ?></th>
                    <th><?= h(t('fetchmail.emplacement')) ?></th>
                    <th><?= h(t('fetchmail.etat')) ?></th>
                </tr>

            </thead>

            <tbody>

                <tr>

                    <td><?= h(t('fetchmail.antispam')) ?></td>

                    <td>
                        <code>
                            /var/spool/postfix/spamass-fetchmail/spamass.sock
                        </code>
                    </td>

                    <td>

                        <?= ($sockets['antispam'] ?? false)

                            ? badgeFetchmail(
                                t('fetchmail.disponible'),
                                'vert'
                            )

                            : badgeFetchmail(
                                t('fetchmail.indisponible'),
                                'rouge'
                            )
                        ?>

                    </td>

                </tr>

                <tr>

                    <td><?= h(t('fetchmail.antivirus')) ?></td>

                    <td>
                        <code>
                            /var/spool/postfix/clamav-fetchmail/clamav-milter.ctl
                        </code>
                    </td>

                    <td>

                        <?= ($sockets['antivirus'] ?? false)

                            ? badgeFetchmail(
                                t('fetchmail.disponible'),
                                'vert'
                            )

                            : badgeFetchmail(
                                t('fetchmail.indisponible'),
                                'rouge'
                            )
                        ?>

                    </td>

                </tr>

            </tbody>

        </table>

    </div>


    <!-- Informations de collecte -->

    <div class="information">

        <?= h(t('fetchmail.collecte')) ?>

        <strong>

            <?= h(dateFetchmail(
                $donnees['date_collecte'] ?? ''
            )) ?>

        </strong>

    </div>

<?php endif; ?>

<div class="actions-domaines">

    <a href="/fetchmail.php"
       class="bouton-domaine">

        <?= h(t('fetchmail.actualiser')) ?>

    </a>

    <a href="/fetchmail_comptes.php"
       class="bouton-domaine">

        <?= h(t('fetchmail.gestion_comptes')) ?>

    </a>

    <a href="/fetchmail_maintenance.php"
       class="bouton-domaine">

        <?= h(t('fetchmail.maintenance')) ?>

    </a>

    <a href="/index.php"
       class="bouton-annuler">

        <?= h(t('fetchmail.accueil')) ?>

    </a>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
