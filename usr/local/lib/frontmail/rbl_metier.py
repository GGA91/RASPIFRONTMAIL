"""RASPIFRONTMAIL - logique metier RBL (phase 1, lecture seule)."""
import ipaddress
import json
import re
import subprocess
from pathlib import Path

VERSION = "0.1.0"
CONFIGURATION = Path("/etc/frontmail/rbl.json")
PARAMETRE = "smtp/inet/smtpd_client_restrictions"
MAX_FOURNISSEURS = 16
ZONE = re.compile(r"(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?")
IDENTIFIANT = re.compile(r"[a-z][a-z0-9_-]{0,31}")
FILTRE = re.compile(r"(127\.\d{1,3}\.\d{1,3}\.)((?:\d{1,3})|(?:\[[0-9.;]+\]))")


def exiger(condition, message):
    if not condition:
        raise ValueError(message)


def ipv4(texte):
    exiger(isinstance(texte, str), "Adresse IPv4 attendue")
    return ipaddress.IPv4Address(texte)


def codes_filtre(expression):
    exiger(isinstance(expression, str), "Filtre RBL obligatoire")
    m = FILTRE.fullmatch(expression)
    exiger(m, "Filtre RBL invalide (exemple : 127.0.0.[2..11])")
    prefixe, fin = m.groups()
    base = ipv4(prefixe + "0")
    exiger(not str(base).startswith("127.255."), "Plage de codes d'erreur interdite")
    codes = set()
    for valeur in fin.strip("[]").split(";"):
        bornes = valeur.split("..")
        exiger(len(bornes) in (1, 2) and all(x.isdecimal() for x in bornes),
               "Intervalle de codes invalide")
        debut, fin_nombre = int(bornes[0]), int(bornes[-1])
        exiger(1 <= debut <= fin_nombre <= 254, "Intervalle de codes hors limites")
        codes.update(str(ipv4(prefixe + str(n))) for n in range(debut, fin_nombre + 1))
    return codes


def sans_doublons(paires):
    resultat = {}
    for cle, valeur in paires:
        exiger(cle not in resultat, f"Cle JSON dupliquee : {cle}")
        resultat[cle] = valeur
    return resultat


def valider(configuration):
    exiger(isinstance(configuration, dict), "Configuration JSON invalide")
    exiger(set(configuration) == {"version", "actif", "fournisseurs"}, "Cles de configuration invalides")
    exiger(type(configuration["version"]) is int and configuration["version"] == 1, "Version JSON non supportee")
    exiger(type(configuration["actif"]) is bool, "Activation globale invalide")
    fournisseurs = configuration["fournisseurs"]
    exiger(isinstance(fournisseurs, list) and len(fournisseurs) <= MAX_FOURNISSEURS,
           "Liste des fournisseurs invalide")
    identifiants, zones = set(), set()
    for f in fournisseurs:
        exiger(isinstance(f, dict) and set(f) == {
            "id", "nom", "zone", "actif", "mode", "filtre_reponse",
            "test_positif", "test_negatif", "codes_test_attendus", "site_web"
        }, "Cles fournisseur invalides")
        exiger(isinstance(f["id"], str) and IDENTIFIANT.fullmatch(f["id"]), "Identifiant invalide")
        exiger(f["id"] not in identifiants, "Identifiant fournisseur duplique")
        identifiants.add(f["id"])
        exiger(isinstance(f["nom"], str) and 1 <= len(f["nom"].strip()) <= 100, "Nom invalide")
        exiger(isinstance(f["zone"], str) and ZONE.fullmatch(f["zone"]), "Zone DNS invalide")
        exiger(f["zone"] not in zones, "Zone DNS dupliquee")
        zones.add(f["zone"])
        exiger(type(f["actif"]) is bool and f["mode"] in ("observation", "protection"), "Mode fournisseur invalide")
        codes = codes_filtre(f["filtre_reponse"])
        positif, negatif = ipv4(f["test_positif"]), ipv4(f["test_negatif"])
        exiger(positif != negatif, "Les adresses de test doivent etre distinctes")
        # La phase 1 accepte uniquement les adresses de test loopback publiees par le fournisseur.
        exiger(positif.is_loopback and negatif.is_loopback, "Adresses de test loopback attendues")
        attendus = f["codes_test_attendus"]
        exiger(isinstance(attendus, list) and attendus, "Codes du test positif obligatoires")
        exiger(all(isinstance(x, str) and x in codes for x in attendus), "Codes de test incompatibles avec le filtre")
        exiger(isinstance(f["site_web"], str) and f["site_web"].startswith("https://")
               and len(f["site_web"]) <= 255, "URL HTTPS attendue")
    return configuration


def lire_configuration():
    with CONFIGURATION.open(encoding="utf-8") as fichier:
        return valider(json.load(fichier, object_pairs_hook=sans_doublons))


def nom_requete(adresse, zone):
    return ".".join(reversed(str(ipv4(adresse)).split("."))) + "." + zone + "."


def analyser_dig(sortie, code_retour):
    statut = re.search(r"status:\s*([A-Z]+)", sortie)
    duree = re.search(r"Query time:\s*(\d+)\s*msec", sortie)
    serveur = re.search(r"^;; SERVER:\s*(\S+)", sortie, re.M)
    codes = []
    for ligne in sortie.splitlines():
        champs = ligne.split()
        if len(champs) == 5 and not ligne.startswith(";") and champs[2:4] == ["IN", "A"]:
            try:
                codes.append(str(ipv4(champs[4])))
            except ValueError:
                raise ValueError("Enregistrement A inattendu dans la reponse DNS")
    return {
        "statut_dns": statut.group(1) if statut and code_retour == 0 else "ERREUR",
        "codes": sorted(set(codes)),
        "duree_ms": int(duree.group(1)) if duree else None,
        "serveur_dns": serveur.group(1) if serveur else None,
        "code_retour": code_retour,
    }


def interroger(adresse, zone):
    requete = nom_requete(adresse, zone)
    try:
        processus = subprocess.run(
            ["/usr/bin/dig", "-r", "+time=3", "+tries=1", "+noall", "+comments", "+answer", "+stats", requete, "A"],
            capture_output=True, text=True, timeout=6, check=False,
            env={"PATH": "/usr/bin:/bin", "LC_ALL": "C"},
        )
        resultat = analyser_dig(processus.stdout, processus.returncode)
    except subprocess.TimeoutExpired:
        resultat = {"statut_dns": "TIMEOUT", "codes": [], "duree_ms": None, "serveur_dns": None, "code_retour": None}
    resultat["requete"] = requete
    return resultat


def qualifier(reponse, fournisseur):
    statut, codes = reponse["statut_dns"], set(reponse["codes"])
    if statut == "NXDOMAIN" and not codes:
        return "non_repertorie"
    if statut != "NOERROR":
        return "erreur_dns"
    if not codes:
        return "reponse_vide"
    if any(code.startswith("127.255.255.") for code in codes):
        return "erreur_fournisseur"
    if not codes <= codes_filtre(fournisseur["filtre_reponse"]):
        return "codes_inattendus"
    return "repertorie"


def tester_fournisseur(f):
    positif = interroger(f["test_positif"], f["zone"])
    negatif = interroger(f["test_negatif"], f["zone"])
    positif["etat"] = qualifier(positif, f)
    negatif["etat"] = qualifier(negatif, f)
    ok = (positif["etat"] == "repertorie"
          and set(f["codes_test_attendus"]) <= set(positif["codes"])
          and negatif["etat"] == "non_repertorie")
    return {"id": f["id"], "nom": f["nom"], "zone": f["zone"], "conforme": ok,
            "positif": positif, "negatif": negatif}


def rechercher(adresse, fournisseurs):
    ip = ipv4(adresse)
    exiger(ip.is_global and not ip.is_multicast and not ip.is_reserved,
           "Seules les adresses IPv4 publiques sont interrogees")
    resultats = []
    for f in fournisseurs:
        reponse = interroger(str(ip), f["zone"])
        reponse["etat"] = qualifier(reponse, f)
        resultats.append({"id": f["id"], "nom": f["nom"], "zone": f["zone"], **reponse})
    return resultats


def construire_restrictions(configuration):
    if not configuration["actif"]:
        return None
    actifs = [f for f in configuration["fournisseurs"] if f["actif"]]
    if not actifs:
        return None
    jetons = ["permit_mynetworks"]
    for f in actifs:
        if f["mode"] == "observation":
            jetons.append("warn_if_reject")
        jetons.extend(["reject_rbl_client", f'{f["zone"]}={f["filtre_reponse"]}'])
    return ",".join(jetons)


def restrictions_actuelles():
    p = subprocess.run(["/usr/sbin/postconf", "-P"], capture_output=True, text=True,
                       timeout=10, check=True, env={"PATH": "/usr/sbin:/usr/bin:/bin", "LC_ALL": "C"})
    for ligne in p.stdout.splitlines():
        cle, separateur, valeur = ligne.partition("=")
        if separateur and cle.strip() == PARAMETRE:
            return valeur.strip()
    return None


def normaliser(valeur):
    return re.sub(r"[,\s]+", ",", valeur.strip()) if valeur is not None else None


def simuler(configuration):
    actuelle = restrictions_actuelles()
    attendue = construire_restrictions(configuration)
    return {"parametre": PARAMETRE, "actuelle": actuelle, "attendue": attendue,
            "conforme": normaliser(actuelle) == normaliser(attendue),
            "lecture_seule": True,
            "action": "aucune" if normaliser(actuelle) == normaliser(attendue) else "ecart_a_examiner"}
