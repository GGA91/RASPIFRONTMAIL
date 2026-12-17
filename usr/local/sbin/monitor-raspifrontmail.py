#!/usr/bin/env python3
#
# Supervision RASPIFRONTMAIL
# ASSYSM - Decembre 2026
# Version 1.0
#
# Envoi SMTP direct vers Exchange avec STARTTLS.
# Aucune dependance au Postfix local pour les alertes.
#

import os
import sys
import json
import ssl
import socket
import shutil
import smtplib
import logging
import configparser
import subprocess
import time

from pathlib import Path
from datetime import datetime
from email.message import EmailMessage
from logging.handlers import RotatingFileHandler


# --------------------------------------------------
# Configuration
# --------------------------------------------------

CONFIG_FILE = "/etc/raspifrontmail-monitor.conf"
HOSTNAME = socket.gethostname().upper()

config = configparser.ConfigParser()

if not config.read(CONFIG_FILE):
    sys.exit("Fichier de configuration introuvable")

SMTP_HOST = config["smtp"]["host"]
SMTP_PORT = config["smtp"].getint("port")
SMTP_FROM = config["smtp"]["sender"]
SMTP_TO = config["smtp"]["recipient"]
SMTP_TIMEOUT = config["smtp"].getint("timeout")

LIMITS = config["thresholds"]

STATE_DIR = Path(config["paths"]["state_directory"])
STATE_FILE = STATE_DIR / "state.json"
LOG_FILE = config["paths"]["logfile"]

CERT_FILE = config["paths"]["certificate"]
CLAMAV_DIR = Path(config["paths"]["clamav_database"])

SERVICES = [
    "postfix",
    "spamd",
    "spamass-milter",
    "clamav-daemon",
    "clamav-milter",
    "clamav-freshclam",
]


# --------------------------------------------------
# Journalisation
# --------------------------------------------------

logger = logging.getLogger("raspifrontmail-monitor")
logger.setLevel(logging.INFO)

handler = RotatingFileHandler(
    LOG_FILE,
    maxBytes=2 * 1024 * 1024,
    backupCount=5
)

handler.setFormatter(logging.Formatter(
    "%(asctime)s - %(levelname)s - %(message)s"
))

logger.addHandler(handler)
logger.addHandler(logging.StreamHandler())

incidents = {}
incident_details = {}
metrics = []
metric_details = []

CATALOG_DIR = Path("/usr/local/lib/frontmail/supervision")

def load_catalog(language):
    with (CATALOG_DIR / (language + ".json")).open(encoding="utf-8") as file:
        data = json.load(file)
    if not isinstance(data, dict) or not all(isinstance(v, str) for v in data.values()):
        raise ValueError("Invalid monitoring dictionary")
    return data

FR = load_catalog("fr")
LANGUAGE = config.get("general", "language", fallback="fr").strip().lower()
CATALOG = FR
if LANGUAGE != "fr":
    try:
        if not LANGUAGE.isascii() or not LANGUAGE.isalpha() or len(LANGUAGE) > 10:
            raise ValueError("Invalid language")
        CATALOG = load_catalog(LANGUAGE)
        if set(CATALOG) != set(FR):
            raise ValueError("Incomplete monitoring dictionary")
    except (OSError, ValueError) as exc:
        logger.warning("Langue de supervision indisponible : %s ; repli fr", exc)
        LANGUAGE = "fr"
        CATALOG = FR

def tr(code, **params):
    return CATALOG[code].format(**params)

def translated_detail(detail, original):
    if isinstance(detail, dict):
        try:
            return tr(detail["code"], **detail["params"])
        except (KeyError, TypeError, ValueError):
            pass
    return original if LANGUAGE == "fr" else tr("legacy", message=original)



# --------------------------------------------------
# Fonctions communes
# --------------------------------------------------

def command(*args):
    return subprocess.check_output(
        args,
        text=True,
        stderr=subprocess.STDOUT,
        timeout=20
    ).strip()


def alert(key, code, **params):
    message = FR[code].format(**params)
    incidents[key] = message
    incident_details[key] = {"code": code, "params": params}
    logger.warning(message)


def metric(code, **params):
    metrics.append(FR[code].format(**params))
    metric_details.append({"code": code, "params": params})


def run_check(name, function):
    try:
        function()
    except Exception as exc:
        alert(
            "check_" + name,
            'check_error', name=name, exc=str(exc)
        )


# --------------------------------------------------
# Controle des services
# --------------------------------------------------

def check_services():
    for service in SERVICES:
        result = subprocess.run(
            ["systemctl", "is-active", service],
            capture_output=True,
            text=True,
            timeout=10
        )

        status = result.stdout.strip()

        metric('service_metric', service=service, status=status)

        if status != "active":
            alert(
                "service_" + service,
                'service_alert', service=service, status=status
            )


# --------------------------------------------------
# Temperature CPU
# --------------------------------------------------

def check_temperature():
    path = Path("/sys/class/thermal/thermal_zone0/temp")
    temperature = int(path.read_text().strip()) / 1000

    metric('cpu_temperature', temperature=temperature)

    if temperature >= LIMITS.getfloat("temperature"):
        alert(
            "temperature",
            'cpu_temperature_alert', temperature=temperature
        )


# --------------------------------------------------
# Charge CPU
# --------------------------------------------------

def check_cpu():
    load1, load5, load15 = os.getloadavg()

    metric(
        'load', load1=load1, load5=load5, load15=load15
    )

    if load5 >= LIMITS.getfloat("load5"):
        alert(
            "cpu_load",
            'load_alert', load5=load5
        )


# --------------------------------------------------
# Memoire RAM
# --------------------------------------------------

def check_memory():
    memory = {}

    with open("/proc/meminfo") as file:
        for line in file:
            key, value = line.split(":", 1)
            memory[key] = int(value.split()[0])

    total = memory["MemTotal"]
    available = memory["MemAvailable"]

    percent = available * 100 / total

    metric('memory', percent=percent)

    if percent < LIMITS.getfloat("memory_available"):
        alert(
            "memory",
            'memory_alert', percent=percent
        )


# --------------------------------------------------
# Occupation disque
# --------------------------------------------------

def check_disk():
    total, used, free = shutil.disk_usage("/")

    # Calcul comparable a df (hors blocs reserves).
    percent = used * 100 / (used + free)

    metric('disk', percent=percent)

    if percent >= LIMITS.getfloat("disk_usage"):
        alert(
            "disk",
            'disk_alert', percent=percent
        )


# --------------------------------------------------
# File d'attente Postfix
# --------------------------------------------------

def check_queue():

    # Ne pas interroger la file si Postfix est arrete.
    if "service_postfix" in incidents:
        metric('queue_suspended')
        return

    output = command("postqueue", "-j")

    messages = [
        json.loads(line)
        for line in output.splitlines()
        if line.strip()
    ]

    count = len(messages)

    metric('queue', count=count)

    if count >= LIMITS.getint("queue_count", fallback=50):
        alert(
            "queue_count",
            'queue_alert', count=count
        )

    if messages:
        oldest = min(
            message["arrival_time"]
            for message in messages
        )

        age = (time.time() - oldest) / 60

        metric('queue_age', age=age)

        if age >= LIMITS.getfloat("queue_age_minutes", fallback=30.0):
            alert(
                "queue_age",
                'queue_age_alert', age=age
            )

# --------------------------------------------------
# Controle SpamAssassin
# --------------------------------------------------

def check_spamd():
    with socket.create_connection(
        ("127.0.0.1", 783),
        timeout=5
    ) as sock:

        sock.sendall(b"PING SPAMC/1.5\r\n\r\n")

        response = sock.makefile("rb").readline(4096)

        if b"PONG" not in response:
            raise RuntimeError(
                f"Reponse spamd incorrecte : {response!r}"
            )

    metric('spamd_ok')


# --------------------------------------------------
# Controle ClamAV
# --------------------------------------------------

def check_clamd():
    with socket.socket(
        socket.AF_UNIX,
        socket.SOCK_STREAM
    ) as sock:

        sock.settimeout(5)
        sock.connect("/run/clamav/clamd.ctl")
        sock.sendall(b"nPING\n")

        response = sock.makefile("rb").readline(4096)

        if response.strip() != b"PONG":
            raise RuntimeError(
                f"Reponse clamd incorrecte : {response!r}"
            )

    metric('clamd_ok')


# --------------------------------------------------
# Fraicheur des signatures ClamAV
# --------------------------------------------------

def check_clamav_database():
    output = command(
        "journalctl",
        "-b",
        "-u", "clamav-freshclam.service",
        "-o", "json",
        "--no-pager"
    )

    last_success = None

    for line in output.splitlines():
        entry = json.loads(line)
        message = entry.get("MESSAGE", "")

        if (
            "bytecode.cvd database is up-to-date" in message
            or "bytecode.cvd updated" in message
            or "bytecode.cld updated" in message
            or "bytecode.cld database is up-to-date" in message
        ):
            last_success = int(
                entry["__MONOTONIC_TIMESTAMP"]
            ) / 1000000

    if last_success is None:
        alert(
            "clamav_database",
            'freshclam_missing'
        )
        return

    uptime = float(
        Path("/proc/uptime").read_text().split()[0]
    )

    age = (uptime - last_success) / 3600

    metric('freshclam_age', age=age)

    if age >= LIMITS.getfloat("clamav_check_hours"):
        alert(
            "clamav_database",
            'freshclam_alert', age=age
        )

# --------------------------------------------------
# Expiration certificat SSL
# --------------------------------------------------

def check_certificate():
    output = command(
        "openssl", "x509",
        "-in", CERT_FILE,
        "-noout", "-enddate"
    )

    expiration = ssl.cert_time_to_seconds(
        output.split("=", 1)[1]
    )

    remaining = (expiration - time.time()) / 86400

    metric('certificate', remaining=remaining)

    if remaining <= LIMITS.getfloat("certificate_days"):
        alert(
            "certificate",
            'certificate_alert', remaining=remaining
        )


# --------------------------------------------------
# Connexion directe Exchange
# --------------------------------------------------

def connect_exchange():
    smtp = smtplib.SMTP(
        SMTP_HOST,
        SMTP_PORT,
        timeout=SMTP_TIMEOUT
    )

    try:
        smtp.ehlo()
        smtp.starttls(
            context=ssl.create_default_context()
        )
        smtp.ehlo()
        return smtp

    except Exception:
        smtp.close()
        raise


def check_exchange():
    with connect_exchange() as smtp:
        code, response = smtp.noop()

        if code != 250:
            raise RuntimeError(
                f"Exchange NOOP : {code} {response!r}"
            )

        metric('smtp_ok')


# --------------------------------------------------
# Envoi des alertes
# --------------------------------------------------

def send_mail(subject, body):
    message = EmailMessage()

    message["From"] = SMTP_FROM
    message["To"] = SMTP_TO
    message["Subject"] = f"[{HOSTNAME}] {subject}"

    message.set_content(body)

    with connect_exchange() as smtp:
        smtp.send_message(message)

    logger.info("Mail transmis a Exchange : %s", subject)


# --------------------------------------------------
# Memorisation des incidents
# --------------------------------------------------

def load_state():
    if not STATE_FILE.exists():
        return {"active": {}, "pending": []}

    return json.loads(STATE_FILE.read_text())


def save_state(state):
    temporary = STATE_FILE.with_suffix(".tmp")

    temporary.write_text(
        json.dumps(state, indent=4, ensure_ascii=False)
    )

    temporary.chmod(0o600)
    temporary.replace(STATE_FILE)


def process_notifications():
    state = load_state()
    previous = state["active"]
    pending = state["pending"]
    previous_details = state.get("active_details", {})

    timestamp = datetime.now().astimezone().isoformat(
        timespec="seconds"
    )

    # Nouveaux incidents
    for key in incidents.keys() - previous.keys():
        pending.append({
            "date": timestamp,
            "type": "ALERTE",
            "message": incidents[key],
            "detail": incident_details[key]
        })

    # Incidents resolus
    for key in previous.keys() - incidents.keys():
        pending.append({
            "date": timestamp,
            "type": "RETOUR NORMAL",
            "message": previous[key],
            "detail": previous_details.get(key)
        })

    state["active"] = incidents
    state["active_details"] = incident_details

    # Sauvegarde avant toute tentative SMTP.
    save_state(state)

    if not pending:
        return

    body = [
        tr("host", hostname=HOSTNAME),
        "",
        tr("events"),
        "-------------------------",
        ""
    ]

    for event in pending:
        event_type = {"ALERTE": "event_alert", "RETOUR NORMAL": "event_recovery"}.get(event["type"])
        label = tr(event_type) if event_type else event["type"]
        message = translated_detail(event.get("detail"), event["message"])
        body.append(f"{event['date']} - {label} : {message}")

    body.extend([
        "",
        tr("active"),
        "----------------------------",
        ""
    ])

    body.extend(
        [translated_detail(incident_details.get(key), message)
         for key, message in incidents.items()] if incidents
        else [tr("none")]
    )

    body.extend([
        "",
        tr("server_status"),
        "---------------",
        ""
    ])

    body.extend(translated_detail(detail, original)
                for detail, original in zip(metric_details, metrics))

    subject = (
        tr("subject_alert")
        if incidents
        else tr("subject_recovery")
    )

    try:
        send_mail(subject, "\n".join(body))

    except Exception as exc:
        logger.error(
            "Envoi impossible, notifications conservees : %s",
            exc
        )
        return

    pending.clear()
    save_state(state)


# --------------------------------------------------
# Programme principal
# --------------------------------------------------

def main():
    logger.info("Debut du controle de %s", HOSTNAME)

    if "--test-mail" in sys.argv:
        send_mail(
            tr("subject_test"),
            tr("body_test")
        )
        return

    checks = [
        ("services", check_services),
        ("temperature", check_temperature),
        ("cpu", check_cpu),
        ("memory", check_memory),
        ("disk", check_disk),
        ("queue", check_queue),
        ("spamd", check_spamd),
        ("clamd", check_clamd),
        ("clamav_database", check_clamav_database),
        ("certificate", check_certificate),
        ("exchange", check_exchange),
    ]

    for name, function in checks:
        run_check(name, function)

    for message in metrics:
        logger.info(message)

    process_notifications()

    if incidents:
        logger.warning(
            "Fin du controle : %d incident(s)",
            len(incidents)
        )
    else:
        logger.info("Fin du controle : tout est normal")


if __name__ == "__main__":
    main()
