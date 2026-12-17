"""RASPIFRONTMAIL - transactions RBL sur le seul service smtp/inet."""
import fcntl
import hashlib
import json
import os
import re
import stat
import subprocess
import syslog
import tempfile
from contextlib import contextmanager
from datetime import datetime
from pathlib import Path

import rbl_metier as metier

VERSION = "0.2.0"
ETAT = Path("/var/lib/frontmail/rbl")
BACKUPS = Path("/var/backups/frontmail/rbl")
MASTER = Path("/etc/postfix/master.cf")
NOMS = ("avant.json", "projet.json", "disque.json", "master.cf")
IDENTIFIANT = re.compile(r"[0-9]{8}-[0-9]{6}-[a-zA-Z0-9_]+")
ENV = {"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C"}


def date_actuelle():
    return datetime.now().astimezone().isoformat()


def exiger(condition, message):
    if not condition:
        raise RuntimeError(message)


def repertoire(chemin, prive=True):
    info = chemin.lstat()
    exiger(stat.S_ISDIR(info.st_mode) and info.st_uid == info.st_gid == 0,
           f"Repertoire non securise : {chemin}")
    exiger(not info.st_mode & 0o022 and (not prive or stat.S_IMODE(info.st_mode) == 0o700),
           f"Permissions de repertoire invalides : {chemin}")


def fichier(chemin, prive=True):
    info = chemin.lstat()
    exiger(stat.S_ISREG(info.st_mode), f"Fichier non regulier : {chemin}")
    if prive:
        exiger(info.st_uid == info.st_gid == 0 and stat.S_IMODE(info.st_mode) == 0o600,
               f"Fichier prive non securise : {chemin}")
    return info


def synchroniser(repertoire_path):
    fd = os.open(repertoire_path, os.O_RDONLY | os.O_DIRECTORY)
    try:
        os.fsync(fd)
    finally:
        os.close(fd)


def atomique(chemin, contenu, uid=0, gid=0, mode=0o600):
    fd, nom = tempfile.mkstemp(prefix=".rbl-", dir=chemin.parent)
    temporaire = Path(nom)
    try:
        with os.fdopen(fd, "wb") as sortie:
            os.fchown(sortie.fileno(), uid, gid)
            os.fchmod(sortie.fileno(), mode)
            sortie.write(contenu)
            sortie.flush()
            os.fsync(sortie.fileno())
        os.replace(temporaire, chemin)
        synchroniser(chemin.parent)
    finally:
        temporaire.unlink(missing_ok=True)


def json_bytes(objet):
    return (json.dumps(objet, ensure_ascii=False, indent=4) + "\n").encode("utf-8")


def lire_json(chemin):
    info = fichier(chemin)
    exiger(info.st_size <= 262144, f"Fichier JSON trop volumineux : {chemin}")
    with chemin.open(encoding="utf-8") as entree:
        return json.load(entree, object_pairs_hook=metier.sans_doublons)


def chemin_etat():
    return ETAT / "applique.json"


def chemin_journal():
    return ETAT / "transaction.json"


def initialiser_repertoires():
    exiger(os.geteuid() == 0, "Commande reservee a root")
    for chemin in (ETAT, BACKUPS):
        # Ces parents existent deja sur RASPIFRONTMAIL.
        repertoire(chemin.parent, prive=False)
        chemin.mkdir(mode=0o700, exist_ok=True)
        repertoire(chemin)
        synchroniser(chemin.parent)


@contextmanager
def verrou():
    initialiser_repertoires()
    fd = os.open(ETAT / "verrou", os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
    try:
        info = os.fstat(fd)
        exiger(stat.S_ISREG(info.st_mode) and info.st_uid == info.st_gid == 0
               and stat.S_IMODE(info.st_mode) == 0o600, "Verrou RBL non securise")
        fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
        yield
    finally:
        os.close(fd)


def journal_present():
    return os.path.lexists(chemin_journal())


def lire_appliquee():
    exiger(os.path.lexists(chemin_etat()), "Moteur non initialise : executer initialiser")
    return metier.valider(lire_json(chemin_etat()))


def commandes(arguments):
    resultat = subprocess.run(arguments, capture_output=True, text=True,
                              env=ENV, timeout=60, check=False)
    exiger(resultat.returncode == 0,
           f"Echec de {arguments[0]} : {resultat.stderr.strip()[:1200]} (code {resultat.returncode})")
    return resultat.stdout.strip()


def verifier_contexte():
    exiger(commandes(["/usr/sbin/postconf", "-h", "config_directory"]) == "/etc/postfix",
           "Repertoire de configuration Postfix inattendu")
    service = commandes(["/usr/sbin/postconf", "-M", "smtp/inet"]).splitlines()
    champs = service[0].split() if service else []
    exiger(len(champs) >= 8 and champs[7] == "smtpd", "Service SMTP direct non reconnu")
    exiger(not commandes(["/usr/sbin/postconf", "-h", "smtpd_client_restrictions"]),
           "Restrictions clientes globales non vides : intervention manuelle requise")
    info = fichier(MASTER, prive=False)
    exiger(info.st_uid == 0 and not info.st_mode & 0o022, "master.cf non securise")
    fichier(metier.CONFIGURATION, prive=False)
    exiger(not os.listxattr(metier.CONFIGURATION, follow_symlinks=False),
           "Attributs etendus sur rbl.json : migration manuelle requise pour les conserver")
    commandes(["/usr/sbin/postfix", "status"])


def verifier_actuelle(configuration):
    attendue = metier.construire_restrictions(configuration)
    actuelle = metier.restrictions_actuelles()
    exiger(metier.normaliser(actuelle) == metier.normaliser(attendue),
           "Configuration Postfix modifiee hors du moteur RBL : aucune ecriture autorisee")


def verifier_dns(configuration):
    if not configuration["actif"]:
        return []
    resultats = [metier.tester_fournisseur(f) for f in configuration["fournisseurs"] if f["actif"]]
    exiger(all(r["conforme"] for r in resultats), "Tests DNS RBL non conformes : application refusee")
    return resultats


def empreinte(chemin):
    fichier(chemin)
    return hashlib.sha256(chemin.read_bytes()).hexdigest()


def sauvegarde_valide(identifiant, manifeste_attendu=None):
    exiger(isinstance(identifiant, str) and IDENTIFIANT.fullmatch(identifiant),
           "Identifiant de sauvegarde invalide")
    repertoire(BACKUPS)
    dossier = BACKUPS / identifiant
    repertoire(dossier)
    manifeste = lire_json(dossier / "manifeste.json")
    exiger(set(manifeste) == set(NOMS), "Manifeste incomplet")
    if manifeste_attendu is not None:
        exiger(manifeste == manifeste_attendu, "Manifeste different du journal")
    for nom in NOMS:
        exiger(manifeste[nom] == empreinte(dossier / nom), f"Sauvegarde corrompue : {nom}")
    return dossier, manifeste


def sauvegarder_interne(avant, projet, disque):
    dossier = Path(tempfile.mkdtemp(prefix=datetime.now().strftime("%Y%m%d-%H%M%S-"), dir=BACKUPS))
    for nom, contenu in (("avant.json", avant), ("projet.json", projet), ("disque.json", disque)):
        atomique(dossier / nom, json_bytes(contenu))
    atomique(dossier / "master.cf", MASTER.read_bytes())
    manifeste = {nom: empreinte(dossier / nom) for nom in NOMS}
    atomique(dossier / "manifeste.json", json_bytes(manifeste))
    synchroniser(BACKUPS)
    sauvegarde_valide(dossier.name, manifeste)
    return dossier.name, manifeste


def commencer(avant, projet, disque, action):
    exiger(not journal_present(), "Transaction interrompue : recuperation obligatoire")
    identifiant, manifeste = sauvegarder_interne(avant, projet, disque)
    transaction = {"version": 1, "etat": "en_cours", "date_debut": date_actuelle(),
                   "action": action, "sauvegarde": identifiant, "fichiers": manifeste}
    atomique(chemin_journal(), json_bytes(transaction))
    return transaction


def lire_transaction():
    transaction = lire_json(chemin_journal())
    exiger(isinstance(transaction, dict) and set(transaction) == {
        "version", "etat", "date_debut", "action", "sauvegarde", "fichiers"
    } and transaction["version"] == 1 and transaction["etat"] == "en_cours",
        "Journal transactionnel invalide")
    sauvegarde_valide(transaction["sauvegarde"], transaction["fichiers"])
    return transaction


def terminer(transaction):
    exiger(lire_transaction() == transaction, "Journal transactionnel modifie")
    chemin_journal().unlink()
    synchroniser(ETAT)


def definir_restrictions(configuration):
    actuelle = metier.restrictions_actuelles()
    attendue = metier.construire_restrictions(configuration)
    if metier.normaliser(actuelle) == metier.normaliser(attendue):
        return False
    if attendue is None:
        commandes(["/usr/sbin/postconf", "-PX", metier.PARAMETRE])
    else:
        commandes(["/usr/sbin/postconf", "-P", metier.PARAMETRE + "=" + attendue])
    verifier_actuelle(configuration)
    return True


def valider_recharger():
    commandes(["/usr/sbin/postfix", "check"])
    commandes(["/usr/bin/systemctl", "reload", "postfix"])
    commandes(["/usr/sbin/postfix", "status"])


def ecrire_configuration(configuration):
    # Conserver proprietaire et permissions de developpement de rbl.json.
    info = fichier(metier.CONFIGURATION, prive=False)
    exiger(not os.listxattr(metier.CONFIGURATION, follow_symlinks=False),
           "Attributs etendus sur rbl.json : ecriture refusee")
    atomique(metier.CONFIGURATION, json_bytes(configuration),
             info.st_uid, info.st_gid, stat.S_IMODE(info.st_mode))


def recuperer_interne(transaction):
    dossier, _ = sauvegarde_valide(transaction["sauvegarde"], transaction["fichiers"])
    avant = metier.valider(lire_json(dossier / "avant.json"))
    projet = metier.valider(lire_json(dossier / "projet.json"))
    disque = metier.valider(lire_json(dossier / "disque.json"))
    # Ne jamais ecraser une modification externe survenue pendant la transaction.
    actuelle = metier.normaliser(metier.restrictions_actuelles())
    exiger(actuelle in (metier.normaliser(metier.construire_restrictions(avant)),
                       metier.normaliser(metier.construire_restrictions(projet))),
           "Restriction modifiee hors transaction : recuperation manuelle requise")
    exiger(lire_appliquee() in (avant, projet), "Etat applique divergent")
    exiger(metier.lire_configuration() in (avant, projet, disque), "JSON modifie hors transaction")
    definir_restrictions(avant)
    # Recharger meme si le fichier contient deja la valeur anterieure :
    # le demon pouvait encore utiliser la nouvelle valeur.
    valider_recharger()
    verifier_actuelle(avant)
    ecrire_configuration(avant)
    atomique(chemin_etat(), json_bytes(avant))
    terminer(transaction)
    return {"recuperee": True, "sauvegarde": transaction["sauvegarde"]}


def initialiser():
    with verrou():
        exiger(not journal_present(), "Transaction interrompue")
        configuration = metier.lire_configuration()
        verifier_contexte()
        verifier_actuelle(configuration)
        if os.path.lexists(chemin_etat()):
            exiger(lire_appliquee() == configuration, "Etat deja initialise avec une autre configuration")
            return {"initialise": True, "modifie": False}
        verifier_dns(configuration)
        atomique(chemin_etat(), json_bytes(configuration))
        return {"initialise": True, "modifie": False, "adoption_configuration_existante": True}


def appliquer_interne(projet, avant, disque, action):
    metier.valider(projet)
    exiger(not journal_present(), "Transaction interrompue : recuperation obligatoire")
    verifier_contexte()
    verifier_actuelle(avant)
    if projet == avant and disque == avant:
        return {"conforme": True, "modifie": False, "action": "aucune"}
    # Un diagnostic est obligatoire avant toute activation d'un fournisseur.
    # La desactivation globale ne necessite aucune requete DNS.
    diagnostics = verifier_dns(projet)
    verifier_actuelle(avant)
    exiger(metier.lire_configuration() == disque, "JSON modifie pendant la validation")
    transaction = commencer(avant, projet, disque, action)
    try:
        modifie = definir_restrictions(projet)
        if modifie:
            valider_recharger()
        verifier_actuelle(projet)
        exiger(metier.lire_configuration() == disque, "JSON modifie pendant l'application")
        ecrire_configuration(projet)
        atomique(chemin_etat(), json_bytes(projet))
        terminer(transaction)
    except Exception as erreur:
        if not journal_present():
            raise RuntimeError(f"Cloture incertaine : verifier l'etat : {erreur}") from erreur
        try:
            recuperer_interne(transaction)
        except Exception as erreur_recuperation:
            raise RuntimeError(f"Application echouee : {erreur}; recuperation necessaire : {erreur_recuperation}") from erreur
        raise RuntimeError(f"Application echouee, configuration precedente restauree : {erreur}") from erreur
    syslog.openlog("frontmail-gestion-rbl")
    syslog.syslog(syslog.LOG_INFO, f"Action RBL {action}, sauvegarde {transaction['sauvegarde']}")
    return {"conforme": True, "modifie": True, "postfix_modifie": modifie,
            "sauvegarde": transaction["sauvegarde"], "diagnostics": diagnostics}


def modifier(action, parametres):
    with verrou():
        exiger(not journal_present(), "Transaction interrompue : recuperation obligatoire")
        avant = lire_appliquee()
        disque = metier.lire_configuration()
        # Les commandes d'action ne doivent pas appliquer un brouillon inattendu.
        if action != "appliquer":
            exiger(disque == avant, "JSON en cours de modification : utiliser appliquer ou corriger le JSON")
        projet = json.loads(json.dumps(disque))
        if action in ("activer", "desactiver"):
            projet["actif"] = action == "activer"
        elif action == "mode":
            identifiant, mode = parametres
            exiger(mode in ("observation", "protection", "desactive"), "Mode inconnu")
            choix = [f for f in projet["fournisseurs"] if f["id"] == identifiant]
            exiger(len(choix) == 1, "Fournisseur inconnu")
            choix[0]["actif"] = mode != "desactive"
            if mode != "desactive":
                choix[0]["mode"] = mode
        elif action == "restaurer":
            dossier, _ = sauvegarde_valide(parametres[0])
            projet = metier.valider(lire_json(dossier / "avant.json"))
        elif action != "appliquer":
            raise ValueError("Action transactionnelle inconnue")
        return appliquer_interne(projet, avant, disque, action)


def sauvegarder():
    with verrou():
        exiger(not journal_present(), "Transaction interrompue")
        avant = lire_appliquee()
        verifier_contexte()
        verifier_actuelle(avant)
        disque = metier.lire_configuration()
        identifiant, _ = sauvegarder_interne(avant, avant, disque)
        return {"sauvegarde": identifiant, "modifie": False}


def recuperer():
    with verrou():
        exiger(journal_present(), "Aucune transaction a recuperer")
        verifier_contexte()
        return recuperer_interne(lire_transaction())


def etat():
    if not os.path.lexists(ETAT):
        return {"initialise": False, "transaction_presente": False}
    repertoire(ETAT)
    info = {"initialise": os.path.lexists(chemin_etat()), "transaction_presente": journal_present()}
    if info["transaction_presente"]:
        transaction = lire_transaction()
        info["recuperation_necessaire"] = True
        info["sauvegarde"] = transaction["sauvegarde"]
    elif info["initialise"]:
        info["configuration_appliquee"] = lire_appliquee()
    return info
