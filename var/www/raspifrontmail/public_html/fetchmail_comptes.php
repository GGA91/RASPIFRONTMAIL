<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';
require_once __DIR__ . '/../includes/fetchmail.php';

exigerAdministrateur();

$titre = 'RASPIFRONTMAIL - ' . t('fetchmail.titre_comptes');

$actualisationAuto = false;

$erreur = '';
$donnees = [];


// --------------------------------------------------
// Recuperation des comptes Fetchmail
// --------------------------------------------------

try {

    $donnees = consulterComptesFetchmail();

} catch (Throwable $e) {

    error_log(
        'Consultation des comptes Fetchmail : '
        . $e->getMessage()
    );

    $erreur =
        t('fetchmail.erreur_comptes');

    $donnees = [];
}


// --------------------------------------------------
// Confirmation de la derniere operation
// --------------------------------------------------

$confirmation =
    $_SESSION['fetchmail_confirmation'] ?? '';

unset($_SESSION['fetchmail_confirmation']);


// --------------------------------------------------
// Recherche et pagination
// --------------------------------------------------

$recherche = isset($_GET['recherche'])
    && is_string($_GET['recherche'])
    ? trim($_GET['recherche'])
    : '';

$recherche = substr($recherche, 0, 250);

$page = filter_input(
    INPUT_GET,
    'page',
    FILTER_VALIDATE_INT
);

$page = max(1, (int)$page);

$comptesParPage = 25;

$comptes = $donnees['comptes'] ?? [];


// --------------------------------------------------
// Classement alphabetique des comptes
// --------------------------------------------------

usort(
    $comptes,
    static function (array $a, array $b): int {

        $resultat = strcasecmp(
            $a['identifiant'] ?? '',
            $b['identifiant'] ?? ''
        );

        if ($resultat !== 0) {
            return $resultat;
        }

        return strcasecmp(
            $a['serveur'] ?? '',
            $b['serveur'] ?? ''
        );
    }
);


// --------------------------------------------------
// Filtrage des comptes
// --------------------------------------------------

if ($recherche !== '') {

    $comptes = array_values(
        array_filter(
            $comptes,

            static function (
                array $compte
            ) use ($recherche): bool {

                $champs = [

                    $compte['identifiant'] ?? '',

                    $compte['serveur'] ?? '',

                    $compte['protocole'] ?? '',

                    $compte['pollname'] ?? ''
                ];

                foreach (
                    $compte['destinataires'] ?? []
                    as $destinataire
                ) {

                    if (is_string($destinataire)) {

                        $champs[] = $destinataire;

                    } elseif (is_array($destinataire)) {

                        $champs[] =
                            $destinataire['source'] ?? '';

                        $champs[] =
                            $destinataire['destination'] ?? '';
                    }
                }

                return stripos(
                    implode(' ', $champs),
                    $recherche
                ) !== false;
            }
        )
    );
}


// --------------------------------------------------
// Calcul de la pagination
// --------------------------------------------------

$nombreResultats = count($comptes);

$nombrePages = max(
    1,
    (int)ceil(
        $nombreResultats / $comptesParPage
    )
);

$page = min($page, $nombrePages);

$debut = ($page - 1) * $comptesParPage;

$comptesAffiches = array_slice(
    $comptes,
    $debut,
    $comptesParPage
);


// --------------------------------------------------
// Fonctions d'affichage
// --------------------------------------------------

function badgeCompteFetchmail(
    string $libelle,
    string $couleur
): string {

    $couleurs = [

        'vert'   => '#15803d',

        'rouge'  => '#dc2626',

        'orange' => '#b45309',

        'gris'   => '#64748b'
    ];

    return sprintf(

        '<strong style="color:%s">%s</strong>',

        $couleurs[$couleur] ?? $couleurs['gris'],

        h($libelle)
    );
}


function ouiNonFetchmail(
    bool $valeur
): string {

    return $valeur

        ? badgeCompteFetchmail(t('fetchmail.oui'), 'vert')

        : badgeCompteFetchmail(t('fetchmail.non'), 'gris');
}


function protectionFetchmail(
    bool $valeur
): string {

    return $valeur

        ? badgeCompteFetchmail(t('fetchmail.active_f'), 'vert')

        : badgeCompteFetchmail(t('fetchmail.desactive_f'), 'rouge');
}


function dateCompteFetchmail(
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
// Construction des liens de pagination
// --------------------------------------------------

function lienPageFetchmail(
    int $page,
    string $recherche
): string {

    $parametres = [
        'page' => $page
    ];

    if ($recherche !== '') {

        $parametres['recherche'] = $recherche;
    }

    return '/fetchmail_comptes.php?'
        . http_build_query($parametres);
}


// --------------------------------------------------
// Affichage
// --------------------------------------------------

require __DIR__ . '/../includes/header.php';

?>

<style>

    /* Liste compacte des comptes Fetchmail */

    .fetchmail-recherche {

        display: flex;
        align-items: center;
        flex-wrap: wrap;
        gap: 10px;
        margin: 15px 0;
    }

    .fetchmail-recherche input {

        flex: 1;
        min-width: 180px;
        padding: 10px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 6px;
        font-size: 15px;
    }

    .fetchmail-compte {

        background: #ffffff;
        border: 1px solid #dbe2ea;
        border-radius: 6px;
        margin-bottom: 6px;
        overflow: hidden;
    }

    .fetchmail-resume {

        display: flex;
        align-items: center;
        gap: 12px;
        padding: 12px 16px;
        cursor: pointer;
        list-style: none;
    }

    .fetchmail-resume::-webkit-details-marker {

        display: none;
    }

    .fetchmail-resume::marker {

        content: "";
    }

    .fetchmail-resume:hover {

        background: #f1f5f9;
    }

    .fetchmail-resume:focus-visible {

        outline: 2px solid #2563eb;
        outline-offset: -2px;
    }

    .fetchmail-identite {

        flex: 1;
        min-width: 0;
        overflow-wrap: anywhere;
    }

    .fetchmail-adresse {

        color: #1e293b;
        font-size: 15px;
        font-weight: 600;
    }

    .fetchmail-serveur {

        font-size: 12px;
        color: #64748b;
        margin-top: 3px;
    }

    .fetchmail-etat {

        font-size: 13px;
        min-width: 75px;
        text-align: center;
    }

    .fetchmail-bouton-ouvrir {

        display: inline-block;
        min-width: 80px;
        padding: 7px 12px;
        border-radius: 5px;
        background: #2563eb;
        color: #ffffff;
        font-size: 13px;
        font-weight: 600;
        text-align: center;
    }

    .fetchmail-fermer {

        display: none;
    }

    .fetchmail-compte[open] .fetchmail-ouvrir {

        display: none;
    }

    .fetchmail-compte[open] .fetchmail-fermer {

        display: inline;
    }

    .fetchmail-compte[open] .fetchmail-bouton-ouvrir {

        background: #64748b;
    }

    .fetchmail-compte[open] .fetchmail-resume {

        background: #f1f5f9;
        border-bottom: 1px solid #dbe2ea;
    }

    .fetchmail-details {

        padding: 18px;
        overflow-x: auto;
    }

    .fetchmail-details table {

        width: 100%;
    }

    .fetchmail-details th {

        width: 35%;
        text-align: left;
    }

    .fetchmail-details td {

        overflow-wrap: anywhere;
    }

    .fetchmail-pagination {

        display: flex;
        align-items: center;
        justify-content: center;
        flex-wrap: wrap;
        gap: 6px;
        margin: 20px 0;
    }

    .fetchmail-pagination a,
    .fetchmail-pagination span {

        padding: 8px 12px;
        border: 1px solid #cbd5e1;
        border-radius: 5px;
        text-decoration: none;
        font-size: 14px;
    }

    .fetchmail-pagination a {

        background: #ffffff;
        color: #334155;
    }

    .fetchmail-pagination a:hover {

        background: #e2e8f0;
    }

    .fetchmail-pagination .page-active {

        background: #2563eb;
        border-color: #2563eb;
        color: #ffffff;
        font-weight: bold;
    }

    .fetchmail-resultats {

        color: #64748b;
        font-size: 13px;
        margin: 12px 0;
    }

    @media (max-width: 600px) {

        .fetchmail-resume {

            padding: 10px;
            gap: 8px;
        }

        .fetchmail-etat {

            display: none;
        }

        .fetchmail-bouton-ouvrir {

            min-width: 60px;
            padding: 6px 8px;
        }

        .fetchmail-details {

            padding: 10px;
        }
    }

</style>


<h2><?= h(t('fetchmail.comptes')) ?></h2>


<?php if ($confirmation !== ''): ?>

    <div class="confirmation-domaine">

        <?= h($confirmation) ?>

    </div>

<?php endif; ?>


<?php if ($erreur === ''): ?>

    <div class="actions-domaines">

        <a href="/fetchmail_compte_ajouter.php"
           class="bouton-domaine">

            <?= h(t('fetchmail.ajouter')) ?>

        </a>

    </div>

<?php endif; ?>


<div class="information">

    <?= h(t('fetchmail.comptes_info')) ?>

</div>


<?php if ($erreur !== ''): ?>

    <div class="alerte">

        <?= h($erreur) ?>

    </div>

<?php else: ?>


    <!-- Statistiques generales -->

    <div class="grille">

        <div class="carte">

            <h3><?= h(t('fetchmail.comptes_configures')) ?></h3>

            <p>

                <strong>

                    <?= (int)(
                        $donnees['nombre_comptes'] ?? 0
                    ) ?>

                </strong>

            </p>

        </div>

        <div class="carte">

            <h3><?= h(t('fetchmail.comptes_actifs')) ?></h3>

            <p>

                <?= badgeCompteFetchmail(

                    (string)(
                        $donnees['nombre_actifs'] ?? 0
                    ),

                    'vert'
                ) ?>

            </p>

        </div>

        <div class="carte">

            <h3><?= h(t('fetchmail.comptes_desactives')) ?></h3>

            <p>

                <?= badgeCompteFetchmail(

                    (string)(
                        $donnees['nombre_inactifs'] ?? 0
                    ),

                    'gris'
                ) ?>

            </p>

        </div>

    </div>


    <!-- Liste compacte des comptes -->

    <?php if (($donnees['comptes'] ?? []) === []): ?>

        <div class="information">

            <?= h(t('fetchmail.aucun_compte')) ?>

        </div>

    <?php else: ?>

        <div class="carte">

            <h2><?= h(t('fetchmail.comptes_configures')) ?></h2>


            <!-- Recherche -->

            <form method="get"
                  action="/fetchmail_comptes.php"
                  class="fetchmail-recherche">

                <input type="search"
                       name="recherche"
                       aria-label="<?= h(t('fetchmail.recherche_label')) ?>"
                       placeholder="<?= h(t('fetchmail.recherche_placeholder')) ?>"
                       maxlength="250"
                       value="<?= h($recherche) ?>">

                <button type="submit"
                        class="bouton-domaine">

                    <?= h(t('fetchmail.rechercher')) ?>

                </button>

                <?php if ($recherche !== ''): ?>

                    <a href="/fetchmail_comptes.php"
                       class="bouton-annuler">

                        <?= h(t('fetchmail.effacer')) ?>

                    </a>

                <?php endif; ?>

            </form>


            <!-- Nombre de resultats -->

            <div class="fetchmail-resultats">

                <?= h(t('fetchmail.resultats', ['nombre' => nombre($nombreResultats)])) ?>

                <?php if ($recherche !== ''): ?>

                    <?= h(t('fetchmail.correspondant')) ?>
                    <strong><?= h($recherche) ?></strong>

                <?php endif; ?>

                <?php if ($nombreResultats > 0): ?>

                    <?= h(t('fetchmail.plage', ['debut' => nombre($debut + 1), 'fin' => nombre(min($debut + $comptesParPage, $nombreResultats))])) ?>

                <?php endif; ?>

            </div>


            <?php if ($comptesAffiches === []): ?>

                <div class="information">

                    <?= h(t('fetchmail.aucun_resultat')) ?>

                </div>

            <?php endif; ?>


            <?php foreach (
                $comptesAffiches as $compte
            ): ?>

                <?php

                $actif =
                    ($compte['actif'] ?? false) === true;

                $pollname = rawurlencode(
                    $compte['pollname'] ?? ''
                );

                ?>


                <!-- Compte ferme par defaut -->

                <details class="fetchmail-compte"
                         name="comptes-fetchmail">


                    <!-- Ligne compacte du compte -->

                    <summary class="fetchmail-resume">

                        <span class="voyant <?= $actif
                            ? 'actif'
                            : '' ?>"
                            aria-label="<?= $actif
                                ? h(t('fetchmail.compte_actif'))
                                : h(t('fetchmail.compte_desactive')) ?>">
                        </span>

                        <div class="fetchmail-identite">

                            <div class="fetchmail-adresse">

                                <?= h(
                                    $compte['identifiant'] ?? ''
                                ) ?>

                            </div>

                            <div class="fetchmail-serveur">

                                <?= h(
                                    $compte['protocole'] ?? ''
                                ) ?>

                                —

                                <?= h(
                                    $compte['serveur'] ?? ''
                                ) ?>

                            </div>

                        </div>

                        <span class="fetchmail-etat">

                            <?= $actif

                                ? badgeCompteFetchmail(
                                    t('fetchmail.actif'),
                                    'vert'
                                )

                                : badgeCompteFetchmail(
                                    t('fetchmail.desactive'),
                                    'gris'
                                )

                            ?>

                        </span>

                        <span class="fetchmail-bouton-ouvrir">

                            <span class="fetchmail-ouvrir">

                                <?= h(t('fetchmail.ouvrir')) ?>

                            </span>

                            <span class="fetchmail-fermer">

                                <?= h(t('fetchmail.fermer')) ?>

                            </span>

                        </span>

                    </summary>


                    <!-- Details du compte -->

                    <div class="fetchmail-details">

                        <table>

                            <tbody>

                                <tr>

                                    <th><?= h(t('fetchmail.etat_compte')) ?></th>

                                    <td>

                                        <?= $actif

                                            ? badgeCompteFetchmail(
                                                t('fetchmail.active'),
                                                'vert'
                                            )

                                            : badgeCompteFetchmail(
                                                t('fetchmail.desactive'),
                                                'gris'
                                            )

                                        ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.serveur')) ?></th>

                                    <td>

                                        <?= h(
                                            $compte['serveur'] ?? ''
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.protocole')) ?></th>

                                    <td>

                                        <?= h(
                                            $compte['protocole'] ?? ''
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.port')) ?></th>

                                    <td>

                                        <?= h(
                                            (string)(
                                                $compte['service']
                                                ?? t('fetchmail.automatique')
                                            )
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.identifiant')) ?></th>

                                    <td>

                                        <?= h(
                                            $compte['identifiant']
                                            ?? ''
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.mot_de_passe')) ?></th>

                                    <td>

                                        <?= (
                                            $compte[
                                                'mot_de_passe_configure'
                                            ] ?? false
                                        )

                                            ? badgeCompteFetchmail(
                                                t('fetchmail.configure'),
                                                'vert'
                                            )

                                            : badgeCompteFetchmail(
                                                t('fetchmail.non_configure'),
                                                'orange'
                                            )

                                        ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.destinataires')) ?></th>

                                    <td>

                                        <?php foreach (
                                            $compte['destinataires']
                                            ?? []
                                            as $destinataire
                                        ): ?>

                                            <div>

                                                <?php if (
                                                    is_string(
                                                        $destinataire
                                                    )
                                                ): ?>

                                                    <?= h(
                                                        $destinataire
                                                    ) ?>

                                                <?php elseif (
                                                    is_array(
                                                        $destinataire
                                                    )
                                                ): ?>

                                                    <?= h(
                                                        $destinataire[
                                                            'source'
                                                        ] ?? ''
                                                    ) ?>

                                                    &rarr;

                                                    <?= h(
                                                        $destinataire[
                                                            'destination'
                                                        ] ?? ''
                                                    ) ?>

                                                <?php endif; ?>

                                            </div>

                                        <?php endforeach; ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.ssl')) ?></th>

                                    <td>

                                        <?= protectionFetchmail(

                                            ($compte['ssl'] ?? false)
                                            === true
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        <?= h(t('fetchmail.certificat')) ?>
                                    </th>

                                    <td>

                                        <?= protectionFetchmail(

                                            (
                                                $compte[
                                                    'verification_certificat'
                                                ] ?? false
                                            ) === true
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        <?= h(t('fetchmail.autorites')) ?>
                                    </th>

                                    <td>

                                        <code>

                                            <?= h(
                                                $compte[
                                                    'fichier_certificats'
                                                ] ?? ''
                                            ) ?>

                                        </code>

                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        <?= h(t('fetchmail.conservation')) ?>
                                    </th>

                                    <td>

                                        <?= ouiNonFetchmail(

                                            (
                                                $compte[
                                                    'conserver_messages'
                                                ] ?? false
                                            ) === true
                                        ) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th>
                                        <?= h(t('fetchmail.anciens')) ?>
                                    </th>

                                    <td>

                                        <?= (
                                            $compte[
                                                'recuperer_tous_messages'
                                            ] ?? false
                                        )

                                            ? badgeCompteFetchmail(
                                                t('fetchmail.oui'),
                                                'orange'
                                            )

                                            : badgeCompteFetchmail(
                                                t('fetchmail.non'),
                                                'vert'
                                            )

                                        ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.uidl')) ?></th>

                                    <td>

                                        <?php if (
                                            strtoupper(
                                                $compte['protocole']
                                                ?? ''
                                            ) === 'POP3'
                                        ): ?>

                                            <?= ouiNonFetchmail(

                                                (
                                                    $compte['uidl']
                                                    ?? false
                                                ) === true
                                            ) ?>

                                        <?php else: ?>

                                            <?= h(t('fetchmail.non_applicable')) ?>

                                        <?php endif; ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.timeout')) ?></th>

                                    <td>

                                        <?= (int)(
                                            $compte['timeout'] ?? 0
                                        ) ?>

                                        <?= h(t('fetchmail.secondes')) ?>

                                    </td>

                                </tr>

                                <tr>

                                    <th><?= h(t('fetchmail.routage')) ?></th>

                                    <td>

                                        <?php foreach (
                                            $compte['serveurs_smtp']
                                            ?? []
                                            as $serveur
                                        ): ?>

                                            <div>

                                                <code>

                                                    <?= h($serveur) ?>

                                                </code>

                                                <?php if (
                                                    $serveur
                                                    === '127.0.0.1/2525'
                                                ): ?>

                                                    <?= badgeCompteFetchmail(
                                                        t('fetchmail.smtp_dedie'),
                                                        'vert'
                                                    ) ?>

                                                <?php else: ?>

                                                    <?= badgeCompteFetchmail(
                                                        t('fetchmail.verifier'),
                                                        'orange'
                                                    ) ?>

                                                <?php endif; ?>

                                            </div>

                                        <?php endforeach; ?>

                                    </td>

                                </tr>

                            </tbody>

                        </table>


                        <!-- Actions de gestion du compte -->

                        <div class="actions-domaines"
                             style="margin-top:20px">

                            <a href="/fetchmail_compte_modifier.php?pollname=<?= h($pollname) ?>"
                               class="bouton-domaine">

                                <?= h(t('fetchmail.modifier')) ?>

                            </a>

                            <?php if ($actif): ?>

                                <a href="/fetchmail_compte_action.php?action=desactiver&amp;pollname=<?= h($pollname) ?>"
                                   class="bouton-domaine"
                                   style="background:#b45309">

                                    <?= h(t('fetchmail.desactiver_bouton')) ?>

                                </a>

                            <?php else: ?>

                                <a href="/fetchmail_compte_action.php?action=activer&amp;pollname=<?= h($pollname) ?>"
                                   class="bouton-domaine"
                                   style="background:#15803d">

                                    <?= h(t('fetchmail.activer_bouton')) ?>

                                </a>

                                <a href="/fetchmail_compte_action.php?action=supprimer&amp;pollname=<?= h($pollname) ?>"
                                   class="bouton-domaine"
                                   style="background:#b91c1c">

                                    <?= h(t('fetchmail.supprimer')) ?>

                                </a>

                            <?php endif; ?>

                        </div>

                    </div>

                </details>

            <?php endforeach; ?>


            <!-- Pagination -->

            <?php if ($nombrePages > 1): ?>

                <nav class="fetchmail-pagination"
                     aria-label="<?= h(t('fetchmail.pagination')) ?>">

                    <?php if ($page > 1): ?>

                        <a href="<?= h(
                            lienPageFetchmail(
                                1,
                                $recherche
                            )
                        ) ?>">

                            &laquo; <?= h(t('fetchmail.premiere')) ?>

                        </a>

                        <a href="<?= h(
                            lienPageFetchmail(
                                $page - 1,
                                $recherche
                            )
                        ) ?>">

                            &lsaquo; <?= h(t('fetchmail.precedente')) ?>

                        </a>

                    <?php endif; ?>


                    <?php

                    $premierePage = max(
                        1,
                        $page - 2
                    );

                    $dernierePage = min(
                        $nombrePages,
                        $page + 2
                    );

                    ?>


                    <?php for (
                        $i = $premierePage;
                        $i <= $dernierePage;
                        $i++
                    ): ?>

                        <?php if ($i === $page): ?>

                            <span class="page-active"
                                  aria-current="page">

                                <?= $i ?>

                            </span>

                        <?php else: ?>

                            <a href="<?= h(
                                lienPageFetchmail(
                                    $i,
                                    $recherche
                                )
                            ) ?>">

                                <?= $i ?>

                            </a>

                        <?php endif; ?>

                    <?php endfor; ?>


                    <?php if ($page < $nombrePages): ?>

                        <a href="<?= h(
                            lienPageFetchmail(
                                $page + 1,
                                $recherche
                            )
                        ) ?>">

                            <?= h(t('fetchmail.suivante')) ?> &rsaquo;

                        </a>

                        <a href="<?= h(
                            lienPageFetchmail(
                                $nombrePages,
                                $recherche
                            )
                        ) ?>">

                            <?= h(t('fetchmail.derniere')) ?> &raquo;

                        </a>

                    <?php endif; ?>

                </nav>

                <div class="fetchmail-resultats"
                     style="text-align:center">

                    <?= h(t('fetchmail.page', ['page' => nombre($page), 'total' => nombre($nombrePages)])) ?>

                </div>

            <?php endif; ?>

        </div>

    <?php endif; ?>


    <!-- Informations de collecte -->

    <div class="information">

        <?= h(t('fetchmail.collecte')) ?>

        <strong>

            <?= h(dateCompteFetchmail(

                $donnees['date_collecte'] ?? ''

            )) ?>

        </strong>

    </div>

<?php endif; ?>


<div class="actions-domaines">

    <a href="<?= h(
        lienPageFetchmail(
            $page,
            $recherche
        )
    ) ?>"
       class="bouton-domaine">

        <?= h(t('fetchmail.actualiser')) ?>

    </a>

    <a href="/fetchmail.php"
       class="bouton-annuler">

        <?= h(t('fetchmail.retour')) ?>

    </a>

</div>

<?php require __DIR__ . '/../includes/footer.php'; ?>
