#!/usr/bin/python3
"""Generateur de configuration initiale, sans mot de passe SQL."""
import json, os, re, secrets, sys, ipaddress
from pathlib import Path
from zoneinfo import ZoneInfo
import importlib.util

def put(p, data, mode=0o600):
    p=Path(p)
    # No symlink following; caller owns the target tree.
    fd=os.open(p, os.O_WRONLY|os.O_CREAT|os.O_TRUNC|os.O_NOFOLLOW, mode)
    with os.fdopen(fd,"w",encoding="utf-8") as f:
        os.fchmod(f.fileno(),mode)
        f.write(data)

def fqdn(s):
    return len(s)<=253 and len(s.split("."))>=2 and all(re.fullmatch(r"[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?", l) for l in s.split(".")) and bool(re.search("[a-z]",s.split(".")[-1]))

def main():
    action, state, root=sys.argv[1:]; state=Path(state); root=Path(root)
    if action=="init":
        def ask(label, validate, default=None):
            while True:
                val=input(label+(f" [{default}]" if default else "")+": ").strip() or default or ""
                if validate(val): return val
                print("Valeur invalide, recommencer.")
        hostname=ask("Nom DNS HTTPS complet du frontal",fqdn)
        domain=ask("Premier domaine de messagerie (distinct du nom du frontal)",lambda s:fqdn(s) and s!=hostname)
        def backend_ok(s):
            if s==hostname or s==domain or s=="localhost": return False
            try:
                ip=ipaddress.IPv4Address(s)
                return not (ip.is_loopback or ip.is_unspecified or ip.is_multicast or ip.is_link_local)
            except ValueError: return fqdn(s)
        backend=ask("Serveur SMTP de destination (IPv4 ou DNS, pas ce frontal)",backend_ok)
        port=int(ask("Port SMTP destination",lambda s:s.isascii() and s.isdigit() and 1<=int(s)<=65535,"25"))
        email=ask("Adresse du compte administrateur",lambda s:len(s)<=254 and bool(re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._+%-]{0,63}@[a-zA-Z0-9.-]+",s)) and fqdn(s.split("@")[1].lower())).lower()
        def admin_net_ok(s):
            try:
                n=ipaddress.ip_network(s,strict=False)
                return n.prefixlen>0 and not (n.is_multicast or n.is_unspecified)
            except ValueError: return False
        admin_net=str(ipaddress.ip_network(ask("IP ou reseau autorise a administrer (ex. 192.168.1.0/24)",admin_net_ok),strict=False))
        zone=Path("/etc/timezone").read_text().strip() if Path("/etc/timezone").exists() else "UTC"
        if Path("/etc/localtime").is_symlink():
            resolved=str(Path("/etc/localtime").resolve())
            if "/zoneinfo/" in resolved: zone=resolved.split("/zoneinfo/",1)[1]
        try: ZoneInfo(zone)
        except Exception: zone="UTC"
        data=dict(fqdn=hostname,domain=domain,backend=backend,port=port,email=email,timezone=zone,admin_net=admin_net)
        print(f"Frontal {hostname}, domaine {domain}, destination {backend}:{port}. SMTP local uniquement. Administration HTTPS : {admin_net}.")
        if input("Confirmer cette installation sur une machine dediee (oui): ")!="oui": raise SystemExit("Annule.")
        put(state/"admin-initial.txt",email+"\n"+secrets.token_urlsafe(24)+"\n")
        put(state/"settings.json",json.dumps(data,indent=2)+"\n")
    else:
        d=json.loads((state/"settings.json").read_text())
        if action=="route":
            conf={"version":2,"serveurs":{"srv001":{"description":"Serveur SMTP initial","serveur":d["backend"],"port":d["port"],"actif":True}},"domaines":{d["domain"]:"srv001"},"destinataires":{}}
            # Validate using the shipped business logic before touching Postfix.
            lib=root/"usr/local/lib/frontmail/routage_metier.py"
            spec=importlib.util.spec_from_file_location("routage_metier",lib)
            module=importlib.util.module_from_spec(spec); spec.loader.exec_module(module)
            module.valider_configuration(conf)
            put("/etc/frontmail/routage-smtp.json",json.dumps(conf,indent=4)+"\n",0o640)
            put("/etc/postfix/transport","".join(k+" "+v+"\n" for k,v in module.generer_transports(conf).items()),0o644)
        elif action=="php":
            def q(s): return "'"+s.replace("\\","\\\\").replace("'","\\'")+"'"
            for rel,out,user in [("opt/raspifrontmail/scripts/connexion.example.php","/opt/raspifrontmail/scripts/connexion.php","frontmail"),("var/www/raspifrontmail/config/database.example.php","/var/www/raspifrontmail/config/database.php","www-data")]:
                txt=(root/rel).read_text().replace("dbname=frontmail;","dbname=frontmail_db;").replace("'frontmail_collector'",q(user)).replace("'frontmail_user'",q(user)).replace("'REPLACE_WITH_DATABASE_PASSWORD'","''")
                put(out,txt,0o640)
            for rel,out,replacements in [
                ("opt/raspifrontmail/scripts/configuration.example.php","/opt/raspifrontmail/scripts/configuration.php",{"'UTC'":q(d["timezone"])}),
                ("var/www/raspifrontmail/config/application.example.php","/var/www/raspifrontmail/config/application.php",{"'https://frontmail.example.com'":q("https://"+d["fqdn"]),"'UTC'":q(d["timezone"])})]:
                txt=(root/rel).read_text()
                for old,new in replacements.items(): txt=txt.replace(old,new)
                put(out,txt,0o640)
        else: raise SystemExit("Action inconnue")
if __name__=="__main__": main()
