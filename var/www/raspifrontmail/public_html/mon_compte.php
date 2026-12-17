<?php

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/fonctions.php';

// Accessible à tous les utilisateurs authentifiés

exigerConnexion();

$titre = t('compte.titre_page');
$actualisationAuto = false;

$id = (int) $_SESSION['utilisateur_id'];

$pdo = connexionDB();

$erreur = '';
$succes = false;
$reconnexion = false;
$sessionInvalide = false;

// Lecture des informations personnelles

$stmt = $pdo->prepare("
    SELECT
        id,
        nom,
        email,
        role,
        langue,
        actif,
        version_session,
        date_creation,
        derniere_connexion
    FROM utilisateurs
    WHERE id = :id
    LIMIT 1
");

$stmt->execute([
    'id' => $id
]);

$utilisateur = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$utilisateur) {

    detruireSession();

    header('Location: /login.php', true, 303);
    exit;
}

$nom = $utilisateur['nom'];

// Traitement des formulaires

if ($_SERVER['REQUEST_METHOD'] === 'POST') {

    if (!verifierCSRF($_POST['csrf_token'] ?? null)) {

        http_response_code(403);
        exit(t('compte.csrf'));
    }

    $action = $_POST['action'] ?? '';

    $verrou = false;

    if (!in_array(
        $action,
        ['modifier_nom', 'modifier_mot_de_passe'],
        true
    )) {

        http_response_code(400);
        exit(t('compte.action_invalide'));
    }

    openlog('frontmail-web', LOG_PID, LOG_AUTH);

    try {

        // Verrou commun avec la réinitialisation

        if ($action === 'modifier_mot_de_passe') {

            $verrou = (int) $pdo->query("
                SELECT GET_LOCK('frontmail_auth_reset', 5)
            ")->fetchColumn() === 1;

            if (!$verrou) {

                throw new RuntimeException(
                    'Verrou de réinitialisation indisponible'
                );
            }
        }

        $pdo->beginTransaction();

        // Lecture et verrouillage du compte courant

        $stmt = $pdo->prepare("
            SELECT
                id,
                nom,
                email,
                role,
                actif,
                mot_de_passe,
                version_session
            FROM utilisateurs
            WHERE id = :id
            FOR UPDATE
        ");

        $stmt->execute([
            'id' => $id
        ]);

        $compteActuel = $stmt->fetch(PDO::FETCH_ASSOC);

        // Nouvelle vérification de la session

        if (
            !$compteActuel
            || (int) $compteActuel['actif'] !== 1
            || (int) $compteActuel['version_session']
                !== (int) $_SESSION['version_session']
        ) {

            $sessionInvalide = true;

            $erreur = t('compte.session_invalide');

        } elseif ($action === 'modifier_nom') {

            // Modification du nom

            $nom = is_string($_POST['nom'] ?? null)
                ? trim($_POST['nom']) : '';

            if ($nom === '' || mb_strlen($nom) > 100) {

                $erreur =
                    t('compte.nom_obligatoire');

            } elseif ($nom === $compteActuel['nom']) {

                $_SESSION['message_mon_compte'] =
                    'compte.aucune_modification';

            } else {

                $stmt = $pdo->prepare("
                    UPDATE utilisateurs
                    SET nom = :nom
                    WHERE id = :id
                ");

                $stmt->execute([
                    'nom' => $nom,
                    'id'  => $id
                ]);

                $_SESSION['message_mon_compte'] =
                    'compte.nom_modifie';
            }

        } elseif ($action === 'modifier_mot_de_passe') {

            // Protection contre les tentatives répétées

            $maintenant = time();

            $attente = (int) (
                $_SESSION['attente_modification_mdp'] ?? 0
            );

            $ancienMotDePasse =
                is_string($_POST['ancien_mot_de_passe'] ?? null)
                ? $_POST['ancien_mot_de_passe'] : '';

            $motDePasse =
                is_string($_POST['mot_de_passe'] ?? null)
                ? $_POST['mot_de_passe'] : '';

            $confirmation =
                is_string($_POST['confirmation'] ?? null)
                ? $_POST['confirmation'] : '';

            if ($maintenant < $attente) {

                $erreur =
                    t('compte.attente');

            } elseif (
                strlen($ancienMotDePasse) > 72
                || str_contains($ancienMotDePasse, "\0")
                || !password_verify(
                    $ancienMotDePasse,
                    $compteActuel['mot_de_passe']
                )
            ) {

                $tentatives = (int) (
                    $_SESSION['tentatives_modification_mdp'] ?? 0
                ) + 1;

                $_SESSION['tentatives_modification_mdp'] =
                    $tentatives;

                if ($tentatives >= 5) {

                    $_SESSION['attente_modification_mdp'] =
                        $maintenant + 300;

                    $_SESSION['tentatives_modification_mdp'] = 0;
                }

                $erreur = t('compte.mdp_incorrect');

                syslog(
                    LOG_WARNING,
                    sprintf(
                        'Échec vérification mot de passe personnel - utilisateur ID %d - IP %s',
                        $id,
                        adresseIP()
                    )
                );

            } elseif (mb_strlen($motDePasse) < 12) {

                $erreur =
                    t('compte.mdp_min');

            } elseif (
                strlen($motDePasse) > 72
                || str_contains($motDePasse, "\0")
            ) {

                $erreur = t('compte.mdp_invalide');

            } elseif ($motDePasse !== $confirmation) {

                $erreur =
                    t('compte.mdp_confirmation');

            } elseif (password_verify(
                $motDePasse,
                $compteActuel['mot_de_passe']
            )) {

                $erreur =
                    t('compte.mdp_different');

            } else {

                // Hachage du nouveau mot de passe

                $hash = password_hash(
                    $motDePasse,
                    PASSWORD_DEFAULT
                );

                // Modification et invalidation des sessions

                $stmt = $pdo->prepare("
                    UPDATE utilisateurs
                    SET
                        mot_de_passe = :hash,
                        version_session = version_session + 1
                    WHERE id = :id
                ");

                $stmt->execute([
                    'hash' => $hash,
                    'id'   => $id
                ]);

                if ($stmt->rowCount() !== 1) {

                    throw new RuntimeException(
                        'Modification du compte impossible'
                    );
                }

                // Invalidation des jetons de réinitialisation

                $stmt = $pdo->prepare("
                    UPDATE reinitialisation_mdp
                    SET date_utilisation = UTC_TIMESTAMP()
                    WHERE utilisateur_id = :id
                    AND date_utilisation IS NULL
                ");

                $stmt->execute([
                    'id' => $id
                ]);

                $jetonsInvalides = $stmt->rowCount();

                // Nettoyage des tentatives de connexion

                $stmt = $pdo->prepare("
                    DELETE FROM tentatives_connexion
                    WHERE email = :email
                ");

                $stmt->execute([
                    'email' => $compteActuel['email']
                ]);

                $reconnexion = true;
            }
        }

        if ($erreur !== '') {

            $pdo->rollBack();

        } else {

            $pdo->commit();

            $succes = true;

            if ($action === 'modifier_nom') {

                $_SESSION['nom'] = $nom;

                syslog(
                    LOG_INFO,
                    sprintf(
                        'Modification nom personnel - utilisateur ID %d - nom modifié %d - IP %s',
                        $id,
                        $nom !== $compteActuel['nom'] ? 1 : 0,
                        adresseIP()
                    )
                );

            } else {

                syslog(
                    LOG_INFO,
                    sprintf(
                        'Mot de passe personnel modifié - utilisateur ID %d - sessions invalidées - jetons invalidés %d - IP %s',
                        $id,
                        $jetonsInvalides,
                        adresseIP()
                    )
                );
            }
        }

    } catch (Throwable $e) {

        if ($pdo->inTransaction()) {

            $pdo->rollBack();
        }

        $succes = false;
        $reconnexion = false;

        unset($_SESSION['message_mon_compte']);

        $erreur =
            t('compte.modification_impossible');

        syslog(
            LOG_ERR,
            sprintf(
                'Échec modification compte personnel - utilisateur ID %d - Code : %s - Erreur MariaDB : %s',
                $id,
                (string) $e->getCode(),
                $e instanceof PDOException
                    ? ($e->errorInfo[1] ?? 'Inconnue')
                    : 'Non SQL'
            )
        );

    } finally {

        if ($verrou) {

            try {

                $pdo->query("
                    SELECT RELEASE_LOCK('frontmail_auth_reset')
                ");

            } catch (Throwable $e) {

                syslog(
                    LOG_ERR,
                    'Erreur libération verrou frontmail_auth_reset'
                );
            }
        }

        unset(
            $ancienMotDePasse,
            $motDePasse,
            $confirmation,
            $hash,
            $compteActuel
        );

        closelog();
    }

    // Fermeture de la session si nécessaire

    if ($sessionInvalide || ($succes && $reconnexion)) {

        detruireSession();

        header('Location: /login.php', true, 303);
        exit;
    }

    // Éviter la répétition du formulaire

    if ($succes) {

        header('Location: /mon_compte.php', true, 303);
        exit;
    }
}

// Historique personnel des connexions

$stmt = $pdo->prepare("
    SELECT
        email,
        adresse_ip,
        evenement,
        date_evenement
    FROM journal_connexions
    WHERE utilisateur_id = :id
    ORDER BY date_evenement DESC, id DESC
    LIMIT 30
");

$stmt->execute([
    'id' => $id
]);

$historique = $stmt->fetchAll(PDO::FETCH_ASSOC);

$libellesEvenements = [
    'connexion'        => t('compte.evenement_connexion'),
    'echec'            => t('compte.evenement_echec'),
    'blocage'          => t('compte.evenement_blocage'),
    'deconnexion'      => t('compte.evenement_deconnexion'),
    'expiration'       => t('compte.evenement_expiration'),
    'demande_reset'    => t('compte.evenement_demande_reset'),
    'blocage_reset'    => t('compte.evenement_blocage_reset'),
    'echec_reset'      => t('compte.evenement_echec_reset'),
    'reinitialisation' => t('compte.evenement_reinitialisation')
];

require __DIR__ . '/../includes/header.php';

?>

<h2><?= h(t('compte.titre')) ?></h2>

<?php if (isset($_SESSION['message_mon_compte'])): ?>

    <div class="confirmation-domaine">
        <?= h(in_array($_SESSION['message_mon_compte'], ['compte.aucune_modification', 'compte.nom_modifie'], true) ? t($_SESSION['message_mon_compte']) : $_SESSION['message_mon_compte']) ?>
    </div>

    <?php unset($_SESSION['message_mon_compte']); ?>

<?php endif; ?>

<?php if ($erreur !== ''): ?>

    <div class="alerte">
        <?= h($erreur) ?>
    </div>

<?php endif; ?>

<div class="grille">

    <div class="carte">

        <div class="libelle">
            <?= h(t('compte.role')) ?>
        </div>

        <div class="valeur compte-valeur">
            <?= h(t('commun.role_' . $utilisateur['role'])) ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('compte.etat')) ?>
        </div>

        <div class="valeur vert compte-valeur">
            <?= h(t('commun.actif')) ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('compte.creation')) ?>
        </div>

        <div class="valeur compte-date">
            <?= h(dateLocale(
                $utilisateur['date_creation']
            )) ?>
        </div>

    </div>

    <div class="carte">

        <div class="libelle">
            <?= h(t('compte.derniere_connexion')) ?>
        </div>

        <div class="valeur compte-date">
            <?= h(dateLocale(
                $utilisateur['derniere_connexion']
            )) ?>
        </div>

    </div>

</div>

<div class="grille-mon-compte">

    <!-- Informations personnelles -->

    <div class="carte formulaire-domaine">

        <h2><?= h(t('compte.informations')) ?></h2>

        <form method="post" action="/mon_compte.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="action"
                   value="modifier_nom">

            <label for="nom">
                <?= h(t('compte.nom')) ?>
            </label>

            <input type="text"
                   id="nom"
                   name="nom"
                   value="<?= h($nom) ?>"
                   maxlength="100"
                   autocomplete="name"
                   required>

            <label><?= h(t('compte.email')) ?></label>

            <input type="email"
                   value="<?= h($utilisateur['email']) ?>"
                   readonly>

            <label><?= h(t('compte.role')) ?></label>

            <input type="text"
                   value="<?= h(t('commun.role_' . $utilisateur['role'])) ?>"
                   readonly>

            <div class="information">
                <?= h(t('compte.droits')) ?>
            </div>

            <div class="actions-domaines">

                <button type="submit"
                        class="bouton-domaine">
                    <?= h(t('compte.enregistrer')) ?>
                </button>

            </div>

        </form>

    </div>

    <!-- Modification du mot de passe -->

    <div class="carte formulaire-domaine">

        <h2><?= h(t('compte.modifier_mdp')) ?></h2>

        <form method="post" action="/mon_compte.php">

            <input type="hidden"
                   name="csrf_token"
                   value="<?= h(jetonCSRF()) ?>">

            <input type="hidden"
                   name="action"
                   value="modifier_mot_de_passe">

            <label for="ancien_mot_de_passe">
                <?= h(t('compte.mdp_actuel')) ?>
            </label>

            <div class="auth-mot-de-passe">

                <input type="password"
                       id="ancien_mot_de_passe"
                       name="ancien_mot_de_passe"
                       autocomplete="current-password"
                       required>

                <button type="button"
                        class="auth-afficher-mdp"
                        data-afficher="<?= h(t('commun.afficher')) ?>"
                        data-masquer="<?= h(t('commun.masquer')) ?>"
                        data-champ="ancien_mot_de_passe">
                    <?= h(t('commun.afficher')) ?>
                </button>

            </div>

            <label for="mot_de_passe">
                <?= h(t('compte.nouveau_mdp')) ?>
            </label>

            <div class="auth-mot-de-passe">

                <input type="password"
                       id="mot_de_passe"
                       name="mot_de_passe"
                       autocomplete="new-password"
                       minlength="12"
                       maxlength="72"
                       required>

                <button type="button"
                        class="auth-afficher-mdp"
                        data-afficher="<?= h(t('commun.afficher')) ?>"
                        data-masquer="<?= h(t('commun.masquer')) ?>"
                        data-champ="mot_de_passe">
                    <?= h(t('commun.afficher')) ?>
                </button>

            </div>

            <div class="detail">
                <?= h(t('compte.regles_mdp')) ?>
            </div>

            <label for="confirmation">
                <?= h(t('compte.confirmation')) ?>
            </label>

            <div class="auth-mot-de-passe">

                <input type="password"
                       id="confirmation"
                       name="confirmation"
                       autocomplete="new-password"
                       minlength="12"
                       maxlength="72"
                       required>

                <button type="button"
                        class="auth-afficher-mdp"
                        data-afficher="<?= h(t('commun.afficher')) ?>"
                        data-masquer="<?= h(t('commun.masquer')) ?>"
                        data-champ="confirmation">
                    <?= h(t('commun.afficher')) ?>
                </button>

            </div>

            <div class="avertissement-domaine">
                <?= h(t('compte.avertissement')) ?>
            </div>

            <div class="actions-domaines">

                <button type="submit"
                        class="bouton-domaine">
                    <?= h(t('compte.modifier_mdp')) ?>
                </button>

            </div>

        </form>

    </div>

</div>

<div class="carte formulaire-domaine" style="margin-top: 20px;">
    <h2><?= h(t('compte.preferences')) ?></h2>
    <form method="post" action="/langue.php">
        <input type="hidden" name="csrf_token" value="<?= h(jetonCSRF()) ?>">
        <label for="langue-compte"><?= h(t('commun.langue')) ?></label>
        <select id="langue-compte" name="langue">
            <option value="auto" <?= !langueValide($utilisateur['langue']) ? 'selected' : '' ?>>
                <?= h(t('connexion.langue_automatique')) ?>
            </option>
            <?php foreach (languesDisponibles() as $code => $configuration): ?>
                <option value="<?= h($code) ?>" <?= $utilisateur['langue'] === $code ? 'selected' : '' ?>>
                    <?= h($configuration['nom']) ?>
                </option>
            <?php endforeach; ?>
        </select>
        <p class="detail"><?= h(t('compte.aide_langue')) ?></p>
        <div class="actions-domaines">
            <button type="submit" class="bouton-domaine"><?= h(t('commun.enregistrer')) ?></button>
        </div>
    </form>
</div>

<h2><?= h(t('compte.historique')) ?></h2>

<div class="carte">

    <div style="overflow-x:auto">

        <table class="table-utilisateurs">

            <thead>
                <tr>
                    <th><?= h(t('compte.date_heure')) ?></th>
                    <th><?= h(t('compte.email')) ?></th>
                    <th><?= h(t('compte.ip')) ?></th>
                    <th><?= h(t('compte.evenement')) ?></th>
                </tr>
            </thead>

            <tbody>

                <?php foreach ($historique as $evenement): ?>

                    <?php

                    $type = $evenement['evenement'];

                    $classe = match ($type) {

                        'connexion',
                        'reinitialisation' => 'vert',

                        'echec',
                        'blocage',
                        'blocage_reset',
                        'echec_reset' => 'rouge',

                        'expiration',
                        'demande_reset' => 'orange',

                        default => ''
                    };

                    ?>

                    <tr>

                        <td>
                            <?= h(dateLocale(
                                $evenement['date_evenement']
                            )) ?>
                        </td>

                        <td>
                            <?= h($evenement['email']) ?>
                        </td>

                        <td>
                            <?= h($evenement['adresse_ip']) ?>
                        </td>

                        <td class="<?= h($classe) ?>">

                            <?= h(
                                $libellesEvenements[$type]
                                ?? $type
                            ) ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

                <?php if (empty($historique)): ?>

                    <tr>
                        <td colspan="4">
                            <?= h(t('compte.aucun_evenement')) ?>
                        </td>
                    </tr>

                <?php endif; ?>

            </tbody>

        </table>

    </div>

</div>

<div class="information">
    <?= h(t('compte.limite_historique')) ?>
</div>

<script>

document.querySelectorAll(
    '.auth-afficher-mdp'
).forEach(function (bouton) {

    bouton.addEventListener('click', function () {

        const champ = document.getElementById(
            bouton.dataset.champ
        );

        const visible = champ.type === 'password';

        champ.type = visible ? 'text' : 'password';

        bouton.textContent =
            visible ? bouton.dataset.masquer : bouton.dataset.afficher;

    });

});

</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
