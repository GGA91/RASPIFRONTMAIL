<?php
declare(strict_types=1);

// ==================================================
// RASPIFRONTMAIL
// Gestion commune des journaux et archives
// Version 1.0
// ==================================================

// --------------------------------------------------
// Recherche des archives, de la plus ancienne
// vers la plus récente
// --------------------------------------------------

function listerArchives(string $fichier): array
{
    $archives = [];

    foreach (glob($fichier . '.*') ?: [] as $chemin) {

        if (!is_file($chemin)) {
            continue;
        }

        $suffixe = substr(
            $chemin,
            strlen($fichier)
        );

        if (preg_match(
            '/^\.(\d+)(?:\.gz)?$/',
            $suffixe,
            $m
        )) {

            $archives[] = [
                'fichier' => $chemin,
                'numero'  => (int)$m[1]
            ];

        } elseif (
            in_array($suffixe, ['.old', '.old.gz'], true)
        ) {

            $archives[] = [
                'fichier' => $chemin,
                'numero'  => 0
            ];
        }
    }

    usort(
        $archives,
        static fn($a, $b) =>
            $b['numero'] <=> $a['numero']
    );

    return array_column($archives, 'fichier');
}

// --------------------------------------------------
// Ouverture d'un journal normal ou compressé
// --------------------------------------------------

function ouvrirJournal(string $fichier)
{
    if (!is_readable($fichier)) {

        throw new RuntimeException(
            "Journal inaccessible : $fichier"
        );
    }

    if (!str_ends_with($fichier, '.gz')) {

        $handle = fopen($fichier, 'rb');

        if ($handle === false) {

            throw new RuntimeException(
                "Impossible d'ouvrir : $fichier"
            );
        }

        return $handle;
    }

    // Décompression vers un flux temporaire.
    // Permet ensuite d'utiliser fgets, ftell et fseek.

    $gzip = gzopen($fichier, 'rb');

    if ($gzip === false) {

        throw new RuntimeException(
            "Impossible de décompresser : $fichier"
        );
    }

    $temp = fopen('php://temp', 'w+b');

    if ($temp === false) {

        gzclose($gzip);

        throw new RuntimeException(
            'Impossible de créer le flux temporaire'
        );
    }

    try {

        while (!gzeof($gzip)) {

            $bloc = gzread($gzip, 65536);

            if ($bloc === false ||
                ($bloc === '' && !gzeof($gzip))) {

                throw new RuntimeException(
                    "Erreur de décompression : $fichier"
                );
            }

            if (fwrite($temp, $bloc) !== strlen($bloc)) {

                throw new RuntimeException(
                    'Erreur d’écriture du flux temporaire'
                );
            }
        }

        rewind($temp);

    } catch (Throwable $e) {

        fclose($temp);
        throw $e;

    } finally {

        gzclose($gzip);
    }

    return $temp;
}
