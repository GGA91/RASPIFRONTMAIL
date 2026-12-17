"""
RASPIFRONTMAIL
Journal transactionnel persistant

Version : 1.0

Module utilise par le moteur de routage SMTP 1.3.
"""

import os
import re
import json
import stat
import hashlib
import tempfile

from pathlib import Path
from datetime import datetime


VERSION = "1.0"

ETAT = Path(
    "/var/lib/frontmail/routage-smtp"
)

BACKUPS = Path(
    "/var/backups/frontmail/routage-smtp"
)

NOM_JOURNAL = "transaction.json"

FICHIERS = (
    "main.cf",
    "transport",
    "transport.db",
    "routage-smtp.json"
)

ACTIONS = {
    "ajouter-serveur",
    "modifier-serveur",
    "supprimer-serveur",
    "activer-serveur",
    "desactiver-serveur",
    "ajouter-domaine",
    "supprimer-domaine",
    "affecter-domaine"
}


# ============================================================
# Fonctions generales
# ============================================================

def date_actuelle():

    return datetime.now().astimezone().isoformat()


def chemin_journal():

    return ETAT / NOM_JOURNAL


def synchroniser_repertoire(repertoire):

    fd = os.open(
        repertoire,
        os.O_RDONLY | os.O_DIRECTORY
    )

    try:

        os.fsync(fd)

    finally:

        os.close(fd)


def verifier_repertoire(repertoire):

    informations = repertoire.lstat()

    if not stat.S_ISDIR(informations.st_mode):

        raise RuntimeError(
            f"Repertoire invalide : {repertoire}"
        )

    if (
        informations.st_uid != 0
        or informations.st_gid != 0
        or stat.S_IMODE(informations.st_mode) != 0o700
    ):

        raise RuntimeError(
            f"Repertoire non securise : {repertoire}"
        )


def verifier_fichier(chemin):

    informations = chemin.lstat()

    if not stat.S_ISREG(informations.st_mode):

        raise RuntimeError(
            f"Fichier non regulier : {chemin}"
        )

    if informations.st_uid != 0:

        raise RuntimeError(
            f"Proprietaire invalide : {chemin}"
        )

    if informations.st_mode & 0o022:

        raise RuntimeError(
            f"Fichier modifiable par un tiers : {chemin}"
        )

    return informations


def sans_doublons(paires):

    resultat = {}

    for cle, valeur in paires:

        if cle in resultat:

            raise ValueError(
                f"Cle JSON dupliquee : {cle}"
            )

        resultat[cle] = valeur

    return resultat


# ============================================================
# Calcul des empreintes
# ============================================================

def empreinte(chemin):

    verifier_fichier(chemin)

    sha256 = hashlib.sha256()

    with chemin.open("rb") as fichier:

        while True:

            bloc = fichier.read(65536)

            if not bloc:
                break

            sha256.update(bloc)

    return sha256.hexdigest()


def informations_fichier(chemin):

    informations = verifier_fichier(
        chemin
    )

    return {
        "sha256": empreinte(chemin),
        "taille": informations.st_size,
        "uid": informations.st_uid,
        "gid": informations.st_gid,
        "mode": stat.S_IMODE(
            informations.st_mode
        )
    }


# ============================================================
# Validation du chemin de sauvegarde
# ============================================================

def verifier_sauvegarde(sauvegarde):

    verifier_repertoire(BACKUPS)

    sauvegarde = Path(sauvegarde)

    if sauvegarde.parent != BACKUPS:

        raise RuntimeError(
            "Chemin de sauvegarde interdit."
        )

    if not re.fullmatch(
        r"[0-9]{8}-[0-9]{6}-[a-zA-Z0-9_]+",
        sauvegarde.name
    ):

        raise RuntimeError(
            "Nom de sauvegarde invalide."
        )

    verifier_repertoire(sauvegarde)

    return sauvegarde


# ============================================================
# Construction du manifeste
# ============================================================

def construire_manifeste(sauvegarde):

    sauvegarde = verifier_sauvegarde(
        sauvegarde
    )

    manifeste = {}

    for nom in FICHIERS:

        manifeste[nom] = informations_fichier(
            sauvegarde / nom
        )

    return manifeste


# ============================================================
# Presence d'une transaction
# ============================================================

def transaction_presente():

    verifier_repertoire(ETAT)

    return os.path.lexists(
        chemin_journal()
    )


class TransactionPresente(RuntimeError):
    code = "transaction_presente"


def exiger_absence_transaction():

    if transaction_presente():

        raise TransactionPresente(
            "Transaction interrompue presente. "
            "Recuperation obligatoire."
        )


# ============================================================
# Validation du journal
# ============================================================

def valider_journal(transaction):

    if not isinstance(transaction, dict):

        raise ValueError(
            "Journal transactionnel invalide."
        )

    champs = {
        "version",
        "etat",
        "date_debut",
        "action",
        "identifiant",
        "domaine",
        "sauvegarde",
        "transports_modifies",
        "domaines_modifies",
        "domaine_ajoute",
        "fichiers"
    }

    if set(transaction) != champs:

        raise ValueError(
            "Structure du journal inattendue."
        )

    if (
        type(transaction["version"]) is not int
        or transaction["version"] != 1
    ):

        raise ValueError(
            "Version du journal non supportee."
        )

    if transaction["etat"] != "en_cours":

        raise ValueError(
            "Etat transactionnel invalide."
        )

    if (
        not isinstance(transaction["action"], str)
        or transaction["action"] not in ACTIONS
    ):

        raise ValueError(
            "Action transactionnelle invalide."
        )

    date = datetime.fromisoformat(
        transaction["date_debut"]
    )

    if date.tzinfo is None:

        raise ValueError(
            "Date transactionnelle sans fuseau."
        )

    for champ in (
        "transports_modifies",
        "domaines_modifies",
        "domaine_ajoute"
    ):

        if type(transaction[champ]) is not bool:

            raise ValueError(
                f"Indicateur invalide : {champ}"
            )

    if (
        transaction["domaine_ajoute"]
        and not transaction["domaines_modifies"]
    ):

        raise ValueError(
            "Indicateurs transactionnels incoherents."
        )

    action = transaction["action"]

    modification_domaines = action in {
        "ajouter-domaine",
        "supprimer-domaine"
    }

    if (
        transaction["domaines_modifies"]
        != modification_domaines
        or transaction["domaine_ajoute"]
        != (action == "ajouter-domaine")
    ):

        raise ValueError(
            "Action et indicateurs incoherents."
        )

    if (
        modification_domaines
        and not transaction["transports_modifies"]
    ):

        raise ValueError(
            "Modification des domaines sans transport."
        )

    identifiant = transaction["identifiant"]

    if (
        not isinstance(identifiant, str)
        or not re.fullmatch(
            r"srv[0-9]{3,8}",
            identifiant
        )
    ):

        raise ValueError(
            "Identifiant serveur invalide."
        )

    domaine = transaction["domaine"]

    if action in {
        "ajouter-domaine",
        "supprimer-domaine",
        "affecter-domaine"
    }:

        if (
            not isinstance(domaine, str)
            or not domaine
            or len(domaine) > 253
        ):

            raise ValueError(
                "Domaine transactionnel invalide."
            )

    elif domaine is not None:

        raise ValueError(
            "Domaine transactionnel inattendu."
        )

    if not isinstance(
        transaction["sauvegarde"], str
    ):

        raise ValueError(
            "Chemin de sauvegarde invalide."
        )

    fichiers = transaction["fichiers"]

    if (
        not isinstance(fichiers, dict)
        or set(fichiers) != set(FICHIERS)
    ):

        raise ValueError(
            "Manifeste incomplet."
        )

    for nom, informations in fichiers.items():

        if not isinstance(informations, dict):

            raise ValueError(
                f"Manifeste invalide : {nom}"
            )

        if set(informations) != {
            "sha256",
            "taille",
            "uid",
            "gid",
            "mode"
        }:

            raise ValueError(
                f"Metadonnees invalides : {nom}"
            )

        if (
            not isinstance(
                informations["sha256"],
                str
            )
            or not re.fullmatch(
                r"[a-f0-9]{64}",
                informations["sha256"]
            )
        ):

            raise ValueError(
                f"Empreinte invalide : {nom}"
            )

        for champ in (
            "taille",
            "uid",
            "gid",
            "mode"
        ):

            valeur = informations[champ]

            if (
                type(valeur) is not int
                or valeur < 0
            ):

                raise ValueError(
                    f"Metadonnee invalide : {nom}/{champ}"
                )

        if informations["uid"] != 0:

            raise ValueError(
                f"Proprietaire invalide : {nom}"
            )

        if (
            informations["mode"] > 0o777
            or informations["mode"] & 0o022
        ):

            raise ValueError(
                f"Permissions invalides : {nom}"
            )


# ============================================================
# Lecture du journal
# ============================================================

def lire_transaction():

    if not transaction_presente():

        return None

    journal = chemin_journal()

    informations = verifier_fichier(journal)

    if (
        informations.st_gid != 0
        or stat.S_IMODE(informations.st_mode) != 0o600
    ):

        raise RuntimeError(
            "Permissions du journal invalides."
        )

    if informations.st_size > 65536:

        raise RuntimeError(
            "Journal transactionnel trop volumineux."
        )

    with journal.open(
        "r",
        encoding="utf-8"
    ) as fichier:

        transaction = json.load(
            fichier,
            object_pairs_hook=sans_doublons
        )

    valider_journal(transaction)

    return transaction


# ============================================================
# Verification de l'integrite d'une sauvegarde
# ============================================================

def verifier_integrite_sauvegarde(transaction):

    valider_journal(transaction)

    sauvegarde = verifier_sauvegarde(
        transaction["sauvegarde"]
    )

    manifeste = construire_manifeste(
        sauvegarde
    )

    for nom in FICHIERS:

        if (
            manifeste[nom]
            != transaction["fichiers"][nom]
        ):

            raise RuntimeError(
                f"Sauvegarde corrompue : {nom}"
            )

    return sauvegarde


# ============================================================
# Creation atomique du journal persistant
# ============================================================

def commencer_transaction(
    sauvegarde,
    action,
    identifiant,
    domaine,
    transports_modifies,
    domaines_modifies,
    domaine_ajoute
):

    exiger_absence_transaction()

    sauvegarde = verifier_sauvegarde(
        sauvegarde
    )

    transaction = {
        "version": 1,
        "etat": "en_cours",
        "date_debut": date_actuelle(),
        "action": action,
        "identifiant": identifiant,
        "domaine": domaine,
        "sauvegarde": str(sauvegarde),
        "transports_modifies": transports_modifies,
        "domaines_modifies": domaines_modifies,
        "domaine_ajoute": domaine_ajoute,
        "fichiers": construire_manifeste(
            sauvegarde
        )
    }

    valider_journal(transaction)

    fd, nom = tempfile.mkstemp(
        prefix=".transaction-",
        dir=ETAT
    )

    temporaire = Path(nom)

    try:

        with os.fdopen(
            fd,
            "w",
            encoding="utf-8"
        ) as fichier:

            os.fchown(
                fichier.fileno(),
                0,
                0
            )

            os.fchmod(
                fichier.fileno(),
                0o600
            )

            json.dump(
                transaction,
                fichier,
                ensure_ascii=False,
                indent=4
            )

            fichier.write("\n")

            fichier.flush()

            os.fsync(fichier.fileno())

        # Creation sans ecraser un journal existant.

        os.link(
            temporaire,
            chemin_journal()
        )

        temporaire.unlink()

        synchroniser_repertoire(ETAT)

        verification = lire_transaction()

        if verification != transaction:

            raise RuntimeError(
                "Journal persistant non conforme."
            )

        return transaction

    finally:

        temporaire.unlink(missing_ok=True)


# ============================================================
# Cloture de la transaction
# ============================================================

def terminer_transaction(transaction):

    actuelle = lire_transaction()

    if actuelle is None:

        raise RuntimeError(
            "Journal transactionnel absent."
        )

    if actuelle != transaction:

        raise RuntimeError(
            "Journal transactionnel modifie."
        )

    chemin_journal().unlink()

    synchroniser_repertoire(ETAT)


# ============================================================
# Consultation de l'etat transactionnel
# ============================================================

def consulter_etat():

    transaction = lire_transaction()

    if transaction is None:

        return {
            "version_module": VERSION,
            "transaction_presente": False,
            "recuperation_necessaire": False
        }

    sauvegarde_conforme = True

    erreur = None

    try:

        verifier_integrite_sauvegarde(
            transaction
        )

    except Exception as exception:

        sauvegarde_conforme = False

        erreur = str(exception)

    return {
        "version_module": VERSION,
        "transaction_presente": True,
        "recuperation_necessaire": True,
        "sauvegarde_conforme": sauvegarde_conforme,
        "erreur": erreur,
        "transaction": transaction
    }
