#!/usr/bin/python3 -I

"""
RASPIFRONTMAIL
Gestion multiserveur du routage SMTP

Version : 1.2

Commandes :
    consulter
    verifier
    simuler
    appliquer

Configuration JSON version 2.
Gestion transactionnelle des serveurs et domaines SMTP.
"""

import os
import re
import sys
import json
import copy
import fcntl
import stat
import shutil
import syslog
import tempfile
import ipaddress
import subprocess

from pathlib import Path
from datetime import datetime


# ============================================================
# Configuration generale
# ============================================================

VERSION = "1.2"

CONFIG = Path("/etc/frontmail/routage-smtp.json")

POSTFIX = Path("/etc/postfix")

MAIN_CF = POSTFIX / "main.cf"

TRANSPORT = POSTFIX / "transport"

TRANSPORT_DB = POSTFIX / "transport.db"

RECIPIENTS = POSTFIX / "relay_recipients"

TRANSPORT_MAP = "hash:/etc/postfix/transport"

RECIPIENT_MAP = "hash:/etc/postfix/relay_recipients"

BACKUPS = Path("/var/backups/frontmail/routage-smtp")

VERROU = Path("/run/lock/frontmail-postfix.lock")

FICHIERS_SAUVEGARDE = (
    CONFIG,
    MAIN_CF,
    TRANSPORT,
    TRANSPORT_DB
)

os.umask(0o077)


# ============================================================
# Fonctions generales
# ============================================================

class ErreurMetier(ValueError):
    def __init__(self, code, message, parametres=None):
        super().__init__(message)
        self.code = code
        self.parametres = parametres or {}


def journal(message, priorite=syslog.LOG_INFO):

    syslog.openlog("frontmail-routage-smtp")
    syslog.syslog(priorite, message)


def date_collecte():

    return datetime.now().astimezone().isoformat()


def retourner(donnees):

    print(json.dumps(
        donnees,
        ensure_ascii=False,
        indent=4
    ))


def commande(*args):

    resultat = subprocess.run(
        args,
        capture_output=True,
        text=True,
        check=True,
        timeout=60,
        cwd="/",
        env={
            "PATH": "/usr/sbin:/usr/bin:/sbin:/bin",
            "LANG": "C"
        }
    )

    return resultat.stdout.strip()


def postconf(parametre):

    return commande(
        "/usr/sbin/postconf",
        "-h",
        parametre
    )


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
# Validation des parametres
# ============================================================

def identifiant_valide(identifiant):

    return (
        isinstance(identifiant, str)
        and bool(re.fullmatch(
            r"srv[0-9]{3,8}",
            identifiant
        ))
    )


def domaine_valide(domaine):

    if not isinstance(domaine, str):
        return False

    if len(domaine) > 253:
        return False

    labels = domaine.split(".")

    if len(labels) < 2:
        return False

    return all(
        re.fullmatch(
            r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?",
            label
        )
        for label in labels

    ) and bool(re.search(r"[a-z]", labels[-1]))


def serveur_valide(serveur):

    if not isinstance(serveur, str):
        return False

    try:

        ipaddress.IPv4Address(serveur)
        return True

    except ValueError:

        return domaine_valide(serveur)


def port_valide(port):

    return (
        type(port) is int
        and 1 <= port <= 65535
    )


def adresse_valide(adresse):

    if not isinstance(adresse, str):
        return False

    if len(adresse) > 254:
        return False

    if adresse.count("@") != 1:
        return False

    local, domaine = adresse.rsplit("@", 1)

    if not 1 <= len(local) <= 64:
        return False

    if local.startswith(".") or local.endswith("."):
        return False

    if ".." in local:
        return False

    if not re.fullmatch(
        r"[a-zA-Z0-9.!#$%&'*+/=?^_`{|}~-]+",
        local
    ):
        return False

    return domaine_valide(domaine)


# ============================================================
# Validation des affectations
# ============================================================

def verifier_serveur_affecte(
    serveurs,
    identifiant,
    destination
):

    if (
        not isinstance(identifiant, str)
        or identifiant not in serveurs
    ):

        raise ErreurMetier(
            'serveur_inconnu',
            f"Serveur inconnu pour {destination}"
        )

    if not serveurs[identifiant]["actif"]:

        raise ErreurMetier(
            'serveur_inactif',
            f"Serveur desactive pour {destination}"
        )


# ============================================================
# Validation de la configuration JSON
# ============================================================

def valider_configuration(configuration):

    if not isinstance(configuration, dict):

        raise ValueError(
            "Configuration JSON invalide."
        )

    if (
        type(configuration.get("version")) is not int
        or configuration["version"] != 2
    ):

        raise ValueError(
            "Version de configuration non supportee."
        )

    if set(configuration) != {
        "version",
        "serveurs",
        "domaines",
        "destinataires"
    }:

        raise ValueError(
            "Structure de configuration inattendue."
        )

    serveurs = configuration["serveurs"]

    domaines = configuration["domaines"]

    destinataires = configuration["destinataires"]

    for nom, valeur in (
        ("serveurs", serveurs),
        ("domaines", domaines),
        ("destinataires", destinataires)
    ):

        if not isinstance(valeur, dict):

            raise ValueError(
                f"Section {nom} invalide."
            )

    if not serveurs:

        raise ValueError(
            "Aucun serveur SMTP declare."
        )

    if not domaines:

        raise ValueError(
            "Aucun domaine declare."
        )

    for identifiant, serveur in serveurs.items():

        if not identifiant_valide(identifiant):

            raise ValueError(
                f"Identifiant serveur invalide : {identifiant}"
            )

        if not isinstance(serveur, dict):

            raise ValueError(
                f"Definition serveur invalide : {identifiant}"
            )

        if set(serveur) != {
            "description",
            "serveur",
            "port",
            "actif"
        }:

            raise ValueError(
                f"Parametres serveur invalides : {identifiant}"
            )

        description = serveur["description"]

        if (
            not isinstance(description, str)
            or not description.strip()
            or len(description) > 150
            or any(
                ord(c) < 32 or ord(c) == 127
                for c in description
            )
        ):

            raise ValueError(
                f"Description invalide : {identifiant}"
            )

        if not serveur_valide(serveur["serveur"]):

            raise ValueError(
                f"Adresse SMTP invalide : {identifiant}"
            )

        if not port_valide(serveur["port"]):

            raise ValueError(
                f"Port SMTP invalide : {identifiant}"
            )

        if type(serveur["actif"]) is not bool:

            raise ValueError(
                f"Etat serveur invalide : {identifiant}"
            )

    for domaine, identifiant in domaines.items():

        if not domaine_valide(domaine):

            raise ValueError(
                f"Domaine invalide : {domaine}"
            )

        verifier_serveur_affecte(
            serveurs,
            identifiant,
            domaine
        )

    for adresse, identifiant in destinataires.items():

        if not adresse_valide(adresse):

            raise ValueError(
                f"Adresse invalide : {adresse}"
            )

        if adresse != adresse.lower():

            raise ValueError(
                f"Adresse non normalisee : {adresse}"
            )

        domaine = adresse.rsplit("@", 1)[1]

        if domaine not in domaines:

            raise ValueError(
                f"Domaine non declare : {domaine}"
            )

        verifier_serveur_affecte(
            serveurs,
            identifiant,
            adresse
        )


# ============================================================
# Lecture de la configuration
# ============================================================

def lire_configuration():

    with CONFIG.open(
        "r",
        encoding="utf-8"
    ) as fichier:

        configuration = json.load(
            fichier,
            object_pairs_hook=sans_doublons
        )

    valider_configuration(configuration)

    return configuration


# ============================================================
# Generation des transports
# ============================================================

def transport_serveur(serveur):

    return (
        f"smtp:[{serveur['serveur']}]"
        f":{serveur['port']}"
    )


def generer_transports(configuration):

    transports = {}

    serveurs = configuration["serveurs"]

    for domaine, identifiant in (
        configuration["domaines"].items()
    ):

        transports[domaine] = transport_serveur(
            serveurs[identifiant]
        )

    for adresse, identifiant in (
        configuration["destinataires"].items()
    ):

        transports[adresse] = transport_serveur(
            serveurs[identifiant]
        )

    return transports


# ============================================================
# Lecture des tables Postfix
# ============================================================

def lire_table(contenu):

    entrees = {}

    for ligne in contenu.splitlines():

        ligne = ligne.strip()

        if not ligne or ligne.startswith("#"):
            continue

        elements = ligne.split(None, 1)

        if len(elements) != 2:

            raise ValueError(
                f"Entree Postfix invalide : {ligne}"
            )

        cle = elements[0].lower()

        valeur = elements[1].strip()

        if cle in entrees:

            raise ValueError(
                f"Entree Postfix dupliquee : {cle}"
            )

        entrees[cle] = valeur

    return entrees


def lire_domaines_postfix():

    domaines = [
        domaine.lower()
        for domaine in re.split(
            r"[\s,]+",
            postconf("relay_domains")
        )
        if domaine
    ]

    if not all(
        domaine_valide(d)
        for d in domaines
    ):

        raise ValueError(
            "Configuration relay_domains inattendue."
        )

    if len(domaines) != len(set(domaines)):

        raise ValueError(
            "Domaines Postfix dupliques."
        )

    return set(domaines)


# ============================================================
# Comparaison des configurations
# ============================================================

def comparer_tables(attendu, actuel, source):

    erreurs = []

    for cle, valeur in attendu.items():

        if cle not in actuel:

            erreurs.append(
                f"{source} : entree absente : {cle}"
            )

        elif actuel[cle] != valeur:

            erreurs.append(
                f"{source} : {cle} : "
                f"attendu={valeur}, "
                f"actuel={actuel[cle]}"
            )

    for cle in actuel:

        if cle not in attendu:

            erreurs.append(
                f"{source} : entree non declaree : {cle}"
            )

    return erreurs


# ============================================================
# Verification globale JSON / Postfix
# ============================================================

def verifier_configuration(configuration):

    erreurs = []

    if postconf("transport_maps") != TRANSPORT_MAP:

        erreurs.append(
            "Parametre transport_maps inattendu."
        )

    if postconf("relay_recipient_maps") != RECIPIENT_MAP:

        erreurs.append(
            "Parametre relay_recipient_maps inattendu."
        )

    parents = re.split(
        r"[\s,]+",
        postconf("parent_domain_matches_subdomains")
    )

    if "relay_domains" in parents:

        erreurs.append(
            "Autorisation implicite des sous-domaines."
        )

    domaines_json = set(
        configuration["domaines"]
    )

    domaines_postfix = lire_domaines_postfix()

    for domaine in sorted(
        domaines_json - domaines_postfix
    ):

        erreurs.append(
            f"Domaine absent de Postfix : {domaine}"
        )

    for domaine in sorted(
        domaines_postfix - domaines_json
    ):

        erreurs.append(
            f"Domaine absent du JSON : {domaine}"
        )

    attendus = generer_transports(configuration)

    transports_source = lire_table(
        TRANSPORT.read_text(encoding="utf-8")
    )

    transports_compiles = lire_table(
        commande(
            "/usr/sbin/postmap",
            "-s",
            TRANSPORT_MAP
        )
    )

    erreurs.extend(
        comparer_tables(
            attendus,
            transports_source,
            "transport"
        )
    )

    erreurs.extend(
        comparer_tables(
            attendus,
            transports_compiles,
            "transport.db"
        )
    )

    if configuration["destinataires"]:

        destinataires_source = lire_table(
            RECIPIENTS.read_text(
                encoding="utf-8"
            )
        )

        destinataires_compiles = lire_table(
            commande(
                "/usr/sbin/postmap",
                "-s",
                RECIPIENT_MAP
            )
        )

        for adresse in configuration["destinataires"]:

            if (
                adresse not in destinataires_source
                or adresse not in destinataires_compiles
            ):

                erreurs.append(
                    f"Destinataire non autorise : {adresse}"
                )

    return {
        "version_moteur": VERSION,
        "date_collecte": date_collecte(),
        "conforme": not erreurs,
        "nombre_serveurs": len(
            configuration["serveurs"]
        ),
        "nombre_domaines": len(
            configuration["domaines"]
        ),
        "nombre_destinataires_specifiques": len(
            configuration["destinataires"]
        ),
        "nombre_transports": len(attendus),
        "erreurs": erreurs
    }


# ============================================================
# Consultation
# ============================================================

def consulter(configuration):

    return {
        "version_moteur": VERSION,
        "date_collecte": date_collecte(),
        "configuration": configuration,
        "transports": generer_transports(configuration)
    }


# ============================================================
# Lecture des demandes JSON
# ============================================================

def lire_demande():

    contenu = sys.stdin.read(65537)

    if len(contenu) > 65536:

        raise ValueError(
            "Demande JSON trop volumineuse."
        )

    demande = json.loads(
        contenu,
        object_pairs_hook=sans_doublons
    )

    if not isinstance(demande, dict):

        raise ValueError(
            "Demande JSON invalide."
        )

    return demande


# ============================================================
# Gestion des identifiants
# ============================================================

def nouvel_identifiant(serveurs):

    numeros = [
        int(identifiant[3:])
        for identifiant in serveurs
    ]

    numero = max(numeros, default=0) + 1

    return f"srv{numero:03d}"


# ============================================================
# Recherche des dependances serveur
# ============================================================

def dependances(configuration, identifiant):

    return {
        "domaines": [
            domaine
            for domaine, serveur in
            configuration["domaines"].items()
            if serveur == identifiant
        ],
        "destinataires": [
            adresse
            for adresse, serveur in
            configuration["destinataires"].items()
            if serveur == identifiant
        ]
    }


# ============================================================
# Controle des dependances d'un domaine
# ============================================================

def appartient_domaine(adresse, domaine):

    if "@" not in adresse:
        return False

    domaine_adresse = adresse.rsplit("@", 1)[1]

    return (
        domaine_adresse == domaine
        or domaine_adresse.endswith("." + domaine)
    )


def verifier_destinataires_domaine(domaine):

    source = lire_table(
        RECIPIENTS.read_text(
            encoding="utf-8"
        )
    )

    compile = lire_table(
        commande(
            "/usr/sbin/postmap",
            "-s",
            RECIPIENT_MAP
        )
    )

    destinataires = set()

    for adresse in set(source) | set(compile):

        if not adresse_valide(adresse):

            raise ValueError(
                "Entree destinataire non reconnue."
            )

        if appartient_domaine(adresse, domaine):

            destinataires.add(adresse)

    if destinataires:

        raise ErreurMetier(
            'domaine_destinataires',
            "Suppression interdite : "
            f"{len(destinataires)} destinataire(s) declare(s).",
            {"nombre": len(destinataires)}
        )


def verifier_file_attente(domaine):

    contenu = commande(
        "/usr/sbin/postqueue",
        "-j"
    )

    for ligne in contenu.splitlines():

        message = json.loads(ligne)

        for destinataire in message["recipients"]:

            adresse = destinataire["address"].lower()

            if appartient_domaine(
                adresse,
                domaine
            ):

                raise ErreurMetier(
                    'domaine_file_attente',
                    "Suppression interdite : "
                    "messages presents dans la file d'attente."
                )


def verifier_suppression_domaine(
    configuration,
    domaine
):

    domaines = configuration["domaines"]

    if domaine not in domaines:

        raise ErreurMetier(
            'domaine_inconnu',
            "Ce domaine n'existe pas."
        )

    if len(domaines) <= 1:

        raise ErreurMetier(
            'dernier_domaine',
            "Suppression du dernier domaine interdite."
        )

    sous_domaines = [
        d for d in domaines
        if d.endswith("." + domaine)
    ]

    if sous_domaines:

        raise ErreurMetier(
            'domaine_sous_domaines',
            "Suppression interdite : "
            "des sous-domaines sont encore declares."
        )

    for adresse in configuration["destinataires"]:

        if appartient_domaine(adresse, domaine):

            raise ErreurMetier(
                'domaine_routes_individuelles',
                "Suppression interdite : "
                "routes individuelles encore declarees."
            )

    verifier_destinataires_domaine(domaine)

    verifier_file_attente(domaine)


# ============================================================
# Preparation d'une modification
# ============================================================

def preparer_modification(configuration, demande):

    verification = verifier_configuration(
        configuration
    )

    if not verification["conforme"]:

        raise ErreurMetier(
            'configuration_incoherente',
            "Configuration actuelle incoherente : "
            + " ; ".join(verification["erreurs"])
        )

    nouvelle = copy.deepcopy(configuration)

    action = demande.get("action")

    identifiant = demande.get("identifiant")

    domaine = demande.get("domaine")

    serveurs = nouvelle["serveurs"]

    domaines = nouvelle["domaines"]

    champs_attendus = {
        "ajouter-serveur": {
            "action", "serveur"
        },
        "modifier-serveur": {
            "action", "identifiant", "serveur"
        },
        "supprimer-serveur": {
            "action", "identifiant"
        },
        "activer-serveur": {
            "action", "identifiant"
        },
        "desactiver-serveur": {
            "action", "identifiant"
        },
        "affecter-domaine": {
            "action", "identifiant", "domaine"
        },
        "ajouter-domaine": {
            "action", "identifiant", "domaine"
        },
        "supprimer-domaine": {
            "action", "domaine"
        }
    }

    if (
        not isinstance(action, str)
        or action not in champs_attendus
    ):

        raise ValueError(
            "Action inconnue."
        )

    if set(demande) != champs_attendus[action]:

        raise ValueError(
            "Parametres de demande inattendus."
        )

    # Validation des demandes portant sur un domaine

    if action in (
        "ajouter-domaine",
        "supprimer-domaine",
        "affecter-domaine"
    ):

        if not domaine_valide(domaine):

            raise ErreurMetier(
                'nom_domaine_invalide',
                "Nom de domaine invalide."
            )

    # Ajout d'un serveur

    if action == "ajouter-serveur":

        identifiant = nouvel_identifiant(serveurs)

        serveurs[identifiant] = demande["serveur"]

    # Suppression d'un domaine

    elif action == "supprimer-domaine":

        verifier_suppression_domaine(
            configuration,
            domaine
        )

        identifiant = domaines[domaine]

        del domaines[domaine]

    else:

        if (
            not identifiant_valide(identifiant)
            or identifiant not in serveurs
        ):

            raise ErreurMetier(
                'serveur_inconnu',
                "Serveur SMTP inconnu."
            )

        if action == "modifier-serveur":

            serveurs[identifiant] = demande["serveur"]

        elif action in (
            "supprimer-serveur",
            "desactiver-serveur"
        ):

            utilisation = dependances(
                nouvelle,
                identifiant
            )

            if (
                utilisation["domaines"]
                or utilisation["destinataires"]
            ):

                raise ErreurMetier(
                    'serveur_utilise',
                    "Operation interdite : "
                    "serveur SMTP encore utilise."
                )

            if action == "supprimer-serveur":

                del serveurs[identifiant]

            else:

                serveurs[identifiant]["actif"] = False

        elif action == "activer-serveur":

            serveurs[identifiant]["actif"] = True

        elif action == "ajouter-domaine":

            if domaine in domaines:

                raise ErreurMetier(
                    'domaine_existant',
                    "Ce domaine existe deja."
                )

            verifier_serveur_affecte(
                serveurs,
                identifiant,
                domaine
            )

            domaines[domaine] = identifiant

        elif action == "affecter-domaine":

            if domaine not in domaines:

                raise ErreurMetier(
                    'domaine_inconnu',
                    "Domaine inconnu."
                )

            verifier_serveur_affecte(
                serveurs,
                identifiant,
                domaine
            )

            domaines[domaine] = identifiant

    # Validation complete de la nouvelle configuration

    valider_configuration(nouvelle)

    anciens_transports = generer_transports(
        configuration
    )

    nouveaux_transports = generer_transports(
        nouvelle
    )

    modifications = []

    for cle in sorted(
        set(anciens_transports)
        | set(nouveaux_transports)
    ):

        avant = anciens_transports.get(cle)

        apres = nouveaux_transports.get(cle)

        if avant != apres:

            modifications.append({
                "destination": cle,
                "avant": avant,
                "apres": apres
            })

    anciens_domaines = set(
        configuration["domaines"]
    )

    nouveaux_domaines = set(
        nouvelle["domaines"]
    )

    return {
        "action": action,
        "identifiant": identifiant,
        "domaine": domaine,
        "configuration_proposee": nouvelle,
        "transports_proposes": nouveaux_transports,
        "modifications_transport": modifications,
        "domaines_ajoutes": sorted(
            nouveaux_domaines - anciens_domaines
        ),
        "domaines_supprimes": sorted(
            anciens_domaines - nouveaux_domaines
        )
    }


# ============================================================
# Simulation
# ============================================================

def simuler(configuration, demande):

    resultat = preparer_modification(
        configuration,
        demande
    )

    journal(
        f"Simulation {resultat['action']} - "
        f"serveur={resultat['identifiant']} - "
        f"domaine={resultat['domaine']} - "
        f"routes modifiees="
        f"{len(resultat['modifications_transport'])}"
    )

    return {
        "succes": True,
        "version_moteur": VERSION,
        "simulation": True,
        "configuration_modifiee": False,
        "date_collecte": date_collecte(),
        **resultat
    }


# ============================================================
# Synchronisation disque
# ============================================================

def synchroniser_fichier(chemin):

    with chemin.open("rb") as fichier:

        os.fsync(fichier.fileno())


def synchroniser_repertoire(repertoire):

    descripteur = os.open(
        repertoire,
        os.O_RDONLY | os.O_DIRECTORY
    )

    try:

        os.fsync(descripteur)

    finally:

        os.close(descripteur)


# ============================================================
# Preparation des fichiers temporaires
# ============================================================

def verifier_fichier_regulier(chemin):

    informations = chemin.lstat()

    if not stat.S_ISREG(informations.st_mode):

        raise RuntimeError(
            f"Fichier non regulier : {chemin}"
        )

    return informations


def reprendre_permissions(source, destination):

    informations = verifier_fichier_regulier(
        source
    )

    os.chown(
        destination,
        informations.st_uid,
        informations.st_gid
    )

    os.chmod(
        destination,
        stat.S_IMODE(informations.st_mode)
    )


def preparer_fichier(destination, contenu):

    verifier_fichier_regulier(destination)

    descripteur, nom = tempfile.mkstemp(
        prefix=f".{destination.name}.frontmail-",
        dir=destination.parent
    )

    temporaire = Path(nom)

    try:

        with os.fdopen(
            descripteur,
            "w",
            encoding="utf-8"
        ) as fichier:

            fichier.write(contenu)

            fichier.flush()

            os.fsync(fichier.fileno())

        reprendre_permissions(
            destination,
            temporaire
        )

        synchroniser_fichier(temporaire)

        return temporaire

    except BaseException:

        temporaire.unlink(missing_ok=True)

        raise


def remplacer_fichier(temporaire, destination):

    os.replace(
        temporaire,
        destination
    )

    synchroniser_repertoire(
        destination.parent
    )


# ============================================================
# Sauvegarde transactionnelle
# ============================================================

def sauvegarder_configuration():

    informations = BACKUPS.lstat()

    if (
        not stat.S_ISDIR(informations.st_mode)
        or informations.st_uid != 0
        or stat.S_IMODE(informations.st_mode) != 0o700
    ):

        raise RuntimeError(
            "Repertoire de sauvegarde non securise."
        )

    sauvegarde = Path(tempfile.mkdtemp(
        prefix=datetime.now().strftime(
            "%Y%m%d-%H%M%S-"
        ),
        dir=BACKUPS
    ))

    os.chmod(sauvegarde, 0o700)

    try:

        for source in FICHIERS_SAUVEGARDE:

            verifier_fichier_regulier(source)

            destination = (
                sauvegarde / source.name
            )

            shutil.copy2(
                source,
                destination
            )

            reprendre_permissions(
                source,
                destination
            )

            synchroniser_fichier(destination)

        synchroniser_repertoire(sauvegarde)

        synchroniser_repertoire(BACKUPS)

    except BaseException:

        journal(
            f"Echec sauvegarde : {sauvegarde}",
            syslog.LOG_ERR
        )

        raise

    journal(
        f"Sauvegarde transactionnelle : {sauvegarde}"
    )

    return sauvegarde


# ============================================================
# Restauration d'un fichier
# ============================================================

def restaurer_fichier(source, destination):

    verifier_fichier_regulier(source)

    descripteur, nom = tempfile.mkstemp(
        prefix=f".{destination.name}.restore-",
        dir=destination.parent
    )

    os.close(descripteur)

    temporaire = Path(nom)

    try:

        shutil.copy2(
            source,
            temporaire
        )

        reprendre_permissions(
            source,
            temporaire
        )

        synchroniser_fichier(temporaire)

        remplacer_fichier(
            temporaire,
            destination
        )

    finally:

        temporaire.unlink(missing_ok=True)


# ============================================================
# Restauration transactionnelle
# ============================================================

def restaurer_configuration(
    sauvegarde,
    configuration_initiale,
    transports_modifies,
    domaines_modifies,
    domaine_ajoute
):

    # Annulation d'un ajout :
    # retirer d'abord l'autorisation du nouveau domaine.

    if domaines_modifies and domaine_ajoute:

        restaurer_fichier(
            sauvegarde / MAIN_CF.name,
            MAIN_CF
        )

    # Restaurer ensuite les transports.

    if transports_modifies:

        restaurer_fichier(
            sauvegarde / TRANSPORT.name,
            TRANSPORT
        )

        restaurer_fichier(
            sauvegarde / TRANSPORT_DB.name,
            TRANSPORT_DB
        )

    # Annulation d'une suppression :
    # restaurer l'autorisation apres le transport.

    if domaines_modifies and not domaine_ajoute:

        restaurer_fichier(
            sauvegarde / MAIN_CF.name,
            MAIN_CF
        )

    restaurer_fichier(
        sauvegarde / CONFIG.name,
        CONFIG
    )

    configuration_restauree = lire_configuration()

    if (
        configuration_restauree
        != configuration_initiale
    ):

        raise RuntimeError(
            "Le JSON restaure est non conforme."
        )

    verification = verifier_configuration(
        configuration_restauree
    )

    if not verification["conforme"]:

        raise RuntimeError(
            "Configuration restauree non conforme : "
            + " ; ".join(verification["erreurs"])
        )

    if transports_modifies or domaines_modifies:

        commande(
            "/usr/sbin/postfix",
            "check"
        )

        commande(
            "/usr/sbin/postfix",
            "reload"
        )

    journal(
        f"Configuration restauree : {sauvegarde}",
        syslog.LOG_WARNING
    )


# ============================================================
# Generation du fichier transport
# ============================================================

def contenu_transport(transports):

    lignes = [
        "# RASPIFRONTMAIL",
        "# Routage SMTP multiserveur",
        "# Fichier genere automatiquement",
        "# Ne pas modifier manuellement",
        ""
    ]

    for destination in sorted(transports):

        lignes.append(
            f"{destination:<40} "
            f"{transports[destination]}"
        )

    return "\n".join(lignes) + "\n"


# ============================================================
# Mise a jour des domaines Postfix
# ============================================================

def appliquer_domaines(configuration):

    domaines = list(
        configuration["domaines"]
    )

    commande(
        "/usr/sbin/postconf",
        "-e",
        "relay_domains = " + ", ".join(domaines)
    )

    synchroniser_fichier(MAIN_CF)

    synchroniser_repertoire(POSTFIX)

    if lire_domaines_postfix() != set(domaines):

        raise RuntimeError(
            "Mise a jour relay_domains non conforme."
        )


# ============================================================
# Application transactionnelle
# ============================================================

def appliquer(configuration, demande):

    resultat = preparer_modification(
        configuration,
        demande
    )

    nouvelle = resultat[
        "configuration_proposee"
    ]

    transports = resultat[
        "transports_proposes"
    ]

    transports_modifies = bool(
        resultat["modifications_transport"]
    )

    domaines_modifies = bool(
        resultat["domaines_ajoutes"]
        or resultat["domaines_supprimes"]
    )

    domaine_ajoute = bool(
        resultat["domaines_ajoutes"]
    )

    domaine_supprime = bool(
        resultat["domaines_supprimes"]
    )

    postfix_a_recharger = (
        transports_modifies
        or domaines_modifies
    )

    configuration_modifiee = (
        nouvelle != configuration
    )

    if not configuration_modifiee:

        journal(
            f"Operation sans modification : "
            f"{resultat['action']}"
        )

        return {
            "succes": True,
            "version_moteur": VERSION,
            "simulation": False,
            "configuration_modifiee": False,
            "transports_modifies": False,
            "domaines_modifies": False,
            "postfix_recharge": False,
            "sauvegarde": None,
            "date_collecte": date_collecte(),
            **resultat
        }

    # Verification initiale Postfix

    commande(
        "/usr/sbin/postfix",
        "check"
    )

    sauvegarde = sauvegarder_configuration()

    journal(
        f"Debut transaction {resultat['action']} - "
        f"serveur={resultat['identifiant']} - "
        f"domaine={resultat['domaine']} - "
        f"sauvegarde={sauvegarde}"
    )

    temporaires = []

    application_commencee = False

    try:

        # Preparation du JSON

        contenu_json = json.dumps(
            nouvelle,
            ensure_ascii=False,
            indent=4
        ) + "\n"

        json_temporaire = preparer_fichier(
            CONFIG,
            contenu_json
        )

        temporaires.append(json_temporaire)

        with json_temporaire.open(
            "r",
            encoding="utf-8"
        ) as fichier:

            json_verifie = json.load(
                fichier,
                object_pairs_hook=sans_doublons
            )

        valider_configuration(json_verifie)

        if json_verifie != nouvelle:

            raise RuntimeError(
                "JSON temporaire non conforme."
            )

        # Preparation du transport Postfix

        if transports_modifies:

            transport_temporaire = (
                preparer_fichier(
                    TRANSPORT,
                    contenu_transport(transports)
                )
            )

            temporaires.append(
                transport_temporaire
            )

            db_temporaire = Path(
                str(transport_temporaire) + ".db"
            )

            temporaires.append(db_temporaire)

            commande(
                "/usr/sbin/postmap",
                f"hash:{transport_temporaire}"
            )

            reprendre_permissions(
                TRANSPORT_DB,
                db_temporaire
            )

            synchroniser_fichier(db_temporaire)

            table_compilee = lire_table(
                commande(
                    "/usr/sbin/postmap",
                    "-s",
                    f"hash:{transport_temporaire}"
                )
            )

            erreurs = comparer_tables(
                transports,
                table_compilee,
                "transport temporaire"
            )

            if erreurs:

                raise RuntimeError(
                    "Compilation non conforme : "
                    + " ; ".join(erreurs)
                )

        # Nouveau controle avant suppression effective

        if domaine_supprime:

            verifier_suppression_domaine(
                configuration,
                resultat["domaine"]
            )

        application_commencee = True

        # Suppression :
        # retirer le domaine avant son transport.

        if domaine_supprime:

            appliquer_domaines(nouvelle)

        # Mise en production des transports

        if transports_modifies:

            remplacer_fichier(
                transport_temporaire,
                TRANSPORT
            )

            remplacer_fichier(
                db_temporaire,
                TRANSPORT_DB
            )

        # Ajout :
        # autoriser le domaine apres son transport.

        if domaine_ajoute:

            appliquer_domaines(nouvelle)

        # Mise en production du JSON

        remplacer_fichier(
            json_temporaire,
            CONFIG
        )

        # Verification apres application

        configuration_appliquee = (
            lire_configuration()
        )

        if configuration_appliquee != nouvelle:

            raise RuntimeError(
                "Configuration appliquee non conforme."
            )

        verification = verifier_configuration(
            configuration_appliquee
        )

        if not verification["conforme"]:

            raise RuntimeError(
                "Verification finale en echec : "
                + " ; ".join(verification["erreurs"])
            )

        # Rechargement uniquement si necessaire

        if postfix_a_recharger:

            commande(
                "/usr/sbin/postfix",
                "check"
            )

            commande(
                "/usr/sbin/postfix",
                "reload"
            )

        journal(
            f"Transaction terminee : "
            f"{resultat['action']} - "
            f"serveur={resultat['identifiant']} - "
            f"domaine={resultat['domaine']} - "
            f"routes modifiees="
            f"{len(resultat['modifications_transport'])}"
        )

        return {
            "succes": True,
            "version_moteur": VERSION,
            "simulation": False,
            "configuration_modifiee": True,
            "transports_modifies": transports_modifies,
            "domaines_modifies": domaines_modifies,
            "postfix_recharge": postfix_a_recharger,
            "sauvegarde": str(sauvegarde),
            "date_collecte": date_collecte(),
            **resultat
        }

    except BaseException as erreur:

        journal(
            f"Echec transaction : {erreur}",
            syslog.LOG_ERR
        )

        if not application_commencee:

            raise RuntimeError(
                "Preparation impossible. "
                "Configuration de production inchangee."
            ) from erreur

        try:

            restaurer_configuration(
                sauvegarde,
                configuration,
                transports_modifies,
                domaines_modifies,
                domaine_ajoute
            )

        except BaseException as restauration:

            journal(
                f"ECHEC RESTAURATION : {restauration} - "
                f"sauvegarde={sauvegarde}",
                syslog.LOG_CRIT
            )

            raise RuntimeError(
                "Restauration impossible. "
                "Intervention requise. "
                f"Sauvegarde : {sauvegarde}"
            ) from restauration

        raise RuntimeError(
            "Transaction annulee. "
            "Configuration restauree."
        ) from erreur

    finally:

        for temporaire in temporaires:

            try:

                temporaire.unlink(missing_ok=True)

            except OSError as erreur:

                journal(
                    f"Nettoyage temporaire impossible : "
                    f"{temporaire} : {erreur}",
                    syslog.LOG_WARNING
                )


# ============================================================
# Programme principal
# ============================================================

def main():

    if os.geteuid() != 0:

        raise PermissionError(
            "Execution root obligatoire."
        )

    if len(sys.argv) != 2:

        raise ValueError(
            "Une commande est attendue."
        )

    action = sys.argv[1]

    if action not in (
        "consulter",
        "verifier",
        "simuler",
        "appliquer"
    ):

        raise ValueError(
            "Commande non autorisee."
        )

    demande = None

    if action in (
        "simuler",
        "appliquer"
    ):

        demande = lire_demande()

    with VERROU.open("a") as verrou:

        fcntl.flock(
            verrou,
            fcntl.LOCK_EX
        )

        configuration = lire_configuration()

        if action == "consulter":

            retourner(
                consulter(configuration)
            )

        elif action == "verifier":

            resultat = verifier_configuration(
                configuration
            )

            retourner(resultat)

            if not resultat["conforme"]:

                return 1

        elif action == "simuler":

            retourner(
                simuler(
                    configuration,
                    demande
                )
            )

        elif action == "appliquer":

            retourner(
                appliquer(
                    configuration,
                    demande
                )
            )

    return 0


if __name__ == "__main__":

    try:

        sys.exit(main())

    except Exception as erreur:

        journal(
            str(erreur),
            syslog.LOG_ERR
        )

        retourner({
            "succes": False,
            "version_moteur": VERSION,
            "erreur": str(erreur)
        })

        sys.exit(1)
