<?php
declare(strict_types=1);

// ==================================================
// RASPIFRONTMAIL
// Analyse des journaux SpamAssassin
// Version 1.0
// ==================================================

function analyserSpamAssassin(
    PDO $pdo,
    string $ligne,
    array &$compteurs
): void {

    // Identification des lignes SpamAssassin

    if (!preg_match(
        '~^(\S+)\s+\S+\s+spamd\[(\d+)\]:\s+spamd:\s+(.*)$~',
        $ligne,
        $m
    )) {
        return;
    }

    $date = new DateTimeImmutable($m[1]);

    $date = $date
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d H:i:s.u');

    $pid = (int)$m[2];
    $message = $m[3];

    // ==============================================
    // Première ligne : résultat de l'analyse
    // ==============================================

    if (preg_match(
        '~^(clean message|identified spam)\s+' .
        '\(([-+]?\d+(?:\.\d+)?)/([-+]?\d+(?:\.\d+)?)\)' .
        '\s+for\s+(.+?):\d+\s+in\s+' .
        '([\d.]+)\s+seconds,\s+(\d+)\s+bytes\.~',
        $message,
        $r
    )) {

        $estSpam = $r[1] === 'identified spam' ? 1 : 0;

        $stmt = $pdo->prepare("
            INSERT INTO evenements_spam (
                date_evenement,
                pid,
                est_spam,
                score,
                seuil,
                temps_analyse,
                taille_message,
                utilisateur,
                message_log,
                empreinte
            ) VALUES (
                ?, ?, ?, ?, ?, ?, ?, ?, ?, ?
            )
            ON DUPLICATE KEY UPDATE id = id
        ");

        $stmt->execute([
            $date,
            $pid,
            $estSpam,
            (float)$r[2],
            (float)$r[3],
            (float)$r[5],
            (int)$r[6],
            $r[4],
            $ligne,
            hash('sha256', $ligne, true)
        ]);

        if ($stmt->rowCount() === 1) {

            $compteurs['spam_analyses']++;

            if ($estSpam === 1) {
                $compteurs['spam_detectes']++;
            } else {
                $compteurs['spam_legitimes']++;
            }

        } else {

            $compteurs['spam_doublons']++;
        }

        return;
    }

    // ==============================================
    // Deuxième ligne : règles et Message-ID
    // ==============================================

    if (preg_match(
        '~^result:\s+([Y.])\s+[-+]?[\d.]+\s+-\s*(.*?)\s*scantime=~',
        $message,
        $r
    )) {

        $regles = trim($r[2]);

        $listeRegles = array_map(
            'trim',
            explode(',', $regles)
        );

        $estTest = in_array(
            'GTUBE',
            $listeRegles,
            true
        ) ? 1 : 0;

        $messageId = null;

        if (preg_match(
            '/\bmid=<([^>]*)>/',
            $message,
            $mid
        )) {
            $messageId = $mid[1];
        }

        $estSpam = $r[1] === 'Y' ? 1 : 0;

        // Recherche de l'analyse précédente
        // provenant du même processus spamd

        $stmt = $pdo->prepare("
            SELECT id, est_spam, regles, message_id
            FROM evenements_spam
            WHERE pid = ?
              AND date_evenement <= ?
              AND date_evenement >=
                  TIMESTAMPADD(SECOND, -5, ?)
            ORDER BY date_evenement DESC, id DESC
            LIMIT 1
        ");

        $stmt->execute([
            $pid,
            $date,
            $date
        ]);

        $analyse = $stmt->fetch();

        if ($analyse === false ||
            (int)$analyse['est_spam'] !== $estSpam) {

            $compteurs['spam_orphelins']++;

            return;
        }

        // Ne pas écraser une analyse déjà enrichie

        if ($analyse['regles'] !== null) {

            if ($analyse['regles'] !== $regles ||
                $analyse['message_id'] !== $messageId) {

                $compteurs['spam_orphelins']++;
            }

            return;
        }

        // Enrichissement de l'analyse existante

        $stmt = $pdo->prepare("
            UPDATE evenements_spam
            SET
                regles = ?,
                message_id = ?,
                est_test = ?
            WHERE id = ?
        ");

        $stmt->execute([
            $regles,
            $messageId,
            $estTest,
            $analyse['id']
        ]);

        $compteurs['spam_enrichis']++;

        if ($estTest === 1) {
            $compteurs['spam_gtube']++;
        }
    }
}
