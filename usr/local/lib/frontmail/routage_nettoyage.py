"""
RASPIFRONTMAIL
Module de nettoyage des fichiers temporaires du routage SMTP.

Version : 1.0

Les fonctions de ce module doivent etre appelees
sous le verrou commun frontmail-postfix.lock.

Aucune modification des fichiers de configuration actifs.
"""

import os
import re
import stat

from pathlib import Path
from datetime import datetime

import routage_metier as metier
import routage_transaction as transaction


VERSION = "1.0"


# ============================================================
# Repertoires autorises
# ============================================================

FRONTMAIL = Path("/etc/frontmail")
POSTFIX = Path("/etc/postfix")
ETAT = Path("/var/lib/frontmail/routage-smtp")


# ============================================================
# Expressions regulieres
#
# Les suffixes de huit caracteres correspondent aux noms
# generes par tempfile.mkstemp().
# ============================================================

SUFFIXE = r"[a-z0-9_]{8}"

MODELES_FRONTMAIL = (
    re.compile(
        r"\.routage-smtp\.json\.frontmail-" + SUFFIXE
    ),
    re.compile(
        r"\.routage-smtp\.json\.restore-" + SUFFIXE
    ),
)

MODELES_POSTFIX = (
    re.compile(
        r"\.transport\.frontmail-" + SUFFIXE
    ),
    re.compile(
        r"\.transport\.frontmail-" + SUFFIXE + r"\.db"
    ),
    re.compile(
        r"\.transport\.restore-" + SUFFIXE
    ),
    re.compile(
        r"\.transport\.db\.restore-" + SUFFIXE
    ),
    re.compile(
        r"\.main\.cf\.restore-" + SUFFIXE
    ),
)

MODELES_ETAT = (
    re.compile(
        r"\.transaction-" + SUFFIXE
    ),
)


# ============================================================
# Fonctions communes
# ============================================================

def date_collecte():

    return datetime.now().astimezone().isoformat()


def journal(message):

    metier.journal(
        f"Nettoyage temporaires : {message}"
    )


def repertoires_autorises():

    return (
        (FRONTMAIL, MODELES_FRONTMAIL),
        (POSTFIX, MODELES_POSTFIX),
        (ETAT, MODELES_ETAT),
    )


def nom_autorise(nom, modeles):

    return any(
        modele.fullmatch(nom)
        for modele in modeles
    )


def verifier_repertoire(repertoire):

    informations = repertoire.lstat()

    if not stat.S_ISDIR(informations.st_mode):

        raise RuntimeError(
            f"Repertoire non conforme : {repertoire}"
        )

    if informations.st_uid != 0:

        raise RuntimeError(
            f"Repertoire non proprietaire root : {repertoire}"
        )

    if informations.st_mode & 0o022:

        raise RuntimeError(
            f"Repertoire accessible en ecriture : {repertoire}"
        )


def analyser_fichier(fichier):

    informations = fichier.lstat()

    raisons = []

    if not stat.S_ISREG(informations.st_mode):

        raisons.append(
            "Fichier non regulier"
        )

    if informations.st_uid != 0:

        raisons.append(
            "Proprietaire different de root"
        )

    if informations.st_nlink != 1:

        raisons.append(
            "Nombre de liens physiques non conforme"
        )

    if informations.st_mode & 0o022:

        raisons.append(
            "Permissions en ecriture non conformes"
        )

    if informations.st_mode & 0o7000:

        raisons.append(
            "Permissions speciales non autorisees"
        )

    return {
        "fichier": str(fichier),
        "nom": fichier.name,
        "taille": informations.st_size,
        "uid": informations.st_uid,
        "gid": informations.st_gid,
        "mode": format(
            stat.S_IMODE(informations.st_mode),
            "04o"
        ),
        "inode": informations.st_ino,
        "peripherique": informations.st_dev,
        "supprimable": not raisons,
        "raisons": raisons,
    }


# ============================================================
# Inventaire des fichiers temporaires
# ============================================================

def inventorier():

    fichiers = []

    for repertoire, modeles in repertoires_autorises():

        verifier_repertoire(repertoire)

        for fichier in sorted(repertoire.iterdir()):

            if not nom_autorise(
                fichier.name,
                modeles
            ):

                continue

            try:

                informations = analyser_fichier(
                    fichier
                )

            except FileNotFoundError:

                continue

            fichiers.append(informations)

    supprimables = [
        fichier
        for fichier in fichiers
        if fichier["supprimable"]
    ]

    refuses = [
        fichier
        for fichier in fichiers
        if not fichier["supprimable"]
    ]

    return {
        "version_module": VERSION,
        "date_collecte": date_collecte(),
        "transaction_presente":
            transaction.transaction_presente(),
        "nombre_fichiers": len(fichiers),
        "nombre_supprimables": len(supprimables),
        "nombre_refuses": len(refuses),
        "taille_supprimable": sum(
            fichier["taille"]
            for fichier in supprimables
        ),
        "fichiers": fichiers,
    }


# ============================================================
# Nettoyage securise
# ============================================================

def nettoyer():

    transaction.exiger_absence_transaction()

    inventaire = inventorier()

    supprimes = []
    refuses = []
    erreurs = []

    octets_libres = 0

    repertoires_modifies = set()

    try:

        for entree in inventaire["fichiers"]:

            fichier = Path(entree["fichier"])

            if not entree["supprimable"]:

                refuses.append(entree)

                journal(
                    f"Fichier refuse : {fichier} - "
                    + ", ".join(entree["raisons"])
                )

                continue

            try:

                # Nouveau controle avant suppression.

                actuel = analyser_fichier(fichier)

                if not actuel["supprimable"]:

                    raise RuntimeError(
                        "Fichier devenu non conforme"
                    )

                if (
                    actuel["inode"] != entree["inode"]
                    or actuel["peripherique"]
                    != entree["peripherique"]
                ):

                    raise RuntimeError(
                        "Identite du fichier modifiee"
                    )

                fichier.unlink()

                repertoires_modifies.add(
                    fichier.parent
                )

                supprimes.append(str(fichier))

                octets_libres += actuel["taille"]

                journal(
                    f"Fichier supprime : {fichier}"
                )

            except (OSError, RuntimeError) as erreur:

                erreurs.append({
                    "fichier": str(fichier),
                    "erreur": str(erreur),
                })

                journal(
                    f"Erreur suppression : "
                    f"{fichier} - {erreur}"
                )

    finally:

        for repertoire in sorted(
            repertoires_modifies
        ):

            try:

                metier.synchroniser_repertoire(
                    repertoire
                )

            except OSError as erreur:

                erreurs.append({
                    "repertoire": str(repertoire),
                    "erreur": str(erreur),
                })

    resultat = {
        "succes": not erreurs and not refuses,
        "version_module": VERSION,
        "date_collecte": date_collecte(),
        "nombre_fichiers":
            inventaire["nombre_fichiers"],
        "nombre_supprimes": len(supprimes),
        "nombre_refuses": len(refuses),
        "nombre_erreurs": len(erreurs),
        "octets_libres": octets_libres,
        "fichiers_supprimes": supprimes,
        "fichiers_refuses": refuses,
        "erreurs": erreurs,
    }

    journal(
        f"Inventories={resultat['nombre_fichiers']} - "
        f"Supprimes={resultat['nombre_supprimes']} - "
        f"Refuses={resultat['nombre_refuses']} - "
        f"Erreurs={resultat['nombre_erreurs']} - "
        f"Octets={octets_libres}"
    )

    return resultat
    