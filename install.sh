#!/bin/bash
# RASPIFRONTMAIL - installateur Debian 13 / Ubuntu 26.04, version 1.0.0
set -Eeuo pipefail
umask 077
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C.UTF-8
unset BASH_ENV ENV CDPATH PYTHONPATH PYTHONHOME
ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
STATE=/var/lib/frontmail-install
LOG=/var/log/raspifrontmail-install.log
die() { printf '[ERREUR] %s\n' "$*" >&2; exit 1; }
[[ $EUID == 0 ]] || die "Lancer sudo bash install.sh."
[[ $# -le 1 && ( $# == 0 || $1 == --resume || $1 == --check ) ]] || die "Usage: install.sh [--check|--resume]"
MODE=${1:-install}
[[ -f $ROOT/opt/raspifrontmail/sql/schema.sql && -f $ROOT/installation/configurer.py && -f $ROOT/verify.sh && -f $ROOT/installation/rbl.example.json ]] || die "Extraire le paquet installateur a la racine du depot."
# shellcheck disable=SC1091
source /etc/os-release
ARCH=$(dpkg --print-architecture)
source "$ROOT/installation/plateforme.sh"
identifier_plateforme "$ID" "$VERSION_ID" "$ARCH" || die "Plateforme non prise en charge: $ID $VERSION_ID $ARCH."
export ID VERSION_ID ARCH
[[ $(ps -p 1 -o comm=) == systemd ]] || die "systemd doit etre PID 1."
# Verifier le manifeste des sources de cette version avant toute installation.
(
 cd "$ROOT"
 sha256sum --quiet -c installation/sources.sha256 &&
 diff -u <(awk '{print $2}' installation/sources.sha256 | LC_ALL=C sort) <(find etc opt usr var -type f | LC_ALL=C sort) &&
 [[ -z $(find etc opt usr var -type l -print -quit) ]]
) || die "Les sources ne correspondent pas au manifeste de cette version. Ne pas installer."

[[ $(awk '/MemTotal/{print $2}' /proc/meminfo) -ge 3500000 ]] || die "4 Gio de RAM recommandes (minimum controle: 3,34 Gio utilisables)."
for m in / /var /usr; do
  [[ $(df -Pk "$m" | awk 'END{print $4}') -ge 5242880 ]] || die "Moins de 5 Gio libres sur $m."
done
# Resolution DNS des depots officiels (pas un test de telechargement).
for host in "${MIROIRS_DNS[@]}"; do
 timeout 15 getent ahosts "$host" >/dev/null || die "Resolution DNS impossible: $host. Corriger le reseau avant installation."
done
command -v python3 >/dev/null || die "Installer python3 avant le controle."
python3 -IB "$ROOT/installation/preflight.py" "$ROOT" "$MODE" "$STATE" || die "Precontrole refuse : aucune modification."
if [[ $MODE == --check ]]; then
 printf '[OK] %s, %s, systemd, memoire, espace, DNS des depots et integrite des sources. Aucune modification.\n' "$PLATEFORME" "$ARCH"
 exit 0
fi
install -d -o root -g root -m 0700 "$STATE"
exec 9>"$STATE/lock"
flock -n 9 || die "Une installation est deja en cours."
[[ ! -e $STATE/complete ]] || die "Installation deja terminee. Utiliser verify.sh; aucune reinstallation automatique."
if [[ $MODE == install ]]; then
 [[ ! -e $STATE/settings.json ]] || die "Installation incomplete: relancer avec --resume."
 python3 -IB "$ROOT/installation/preflight.py" "$ROOT" "$MODE" "$STATE" || die "Precontrole refuse."
 [[ -t 0 ]] || die "Terminal interactif requis."
 command -v python3 >/dev/null || die "Installer python3 d'abord: apt install python3."
 echo "Installation sur serveur dedie $PLATEFORME. Aucun port de pare-feu ne sera ouvert."
 echo "ATTENTION: version 1.0.0; disposer d'une sauvegarde restaurable avant de confirmer."
 echo "Le relais exige un domaine et un serveur SMTP de destination reels."
 python3 -IB "$ROOT/installation/configurer.py" init "$STATE" "$ROOT"
else
 [[ -f $STATE/settings.json ]] || die "Aucune installation incomplete a reprendre."
fi
touch "$LOG"; chmod 0600 "$LOG"; chown root:root "$LOG"
exec > >(tee -a "$LOG") 2>&1
PHASE=initialisation
trap 'rc=$?; printf "[ERREUR] Phase %s, ligne %s, code %s. Journal: %s\n" "$PHASE" "$LINENO" "$rc" "$LOG" >&2; exit "$rc"' ERR
step() {
 PHASE=$1; shift
 if [[ -f $STATE/$PHASE.ok ]]; then echo "[OK] $PHASE (deja terminee)"; return; fi
 printf '\n========== %s ==========\n' "$PHASE"
 "$@"
 touch "$STATE/$PHASE.ok"
 echo "[OK] $PHASE"
}
# Les valeurs sont lues sans eval ni source du fichier de configuration.
setting() { python3 -I -c 'import json,sys; print(json.load(open(sys.argv[1]))[sys.argv[2]])' "$STATE/settings.json" "$1"; }
FQDN=$(setting fqdn); DOMAIN=$(setting domain); BACKEND=$(setting backend); PORT=$(setting port); ZONE=$(setting timezone); ADMIN_NET=$(setting admin_net)
export ROOT STATE FQDN DOMAIN BACKEND PORT ZONE ADMIN_NET
source "$ROOT/installation/01-systeme.sh"
source "$ROOT/installation/02-messagerie.sh"
source "$ROOT/installation/clamav-ping.sh"
source "$ROOT/installation/03-activation.sh"
source "$ROOT/installation/apache-compat.sh"
step paquets paquets
step comptes comptes
step sources sources
step base base
step messagerie messagerie
step web web
step compatibilite-web compatibilite_web
step activation activation
step rbl initialiser_rbl
PHASE=finalisation-antivirus
finaliser_antivirus
PHASE=diagnostic
bash "$ROOT/verify.sh" --initial
touch "$STATE/complete"
echo "Installation initiale terminee. Interface: https://$FQDN/"
echo "Pour consulter les identifiants (ne pas les partager):"
printf "  Identifiant : sudo head -n 1 %s/admin-initial.txt\n" "$STATE"
printf "  Mot de passe initial : sudo tail -n 1 %s/admin-initial.txt\n" "$STATE"
echo "Le certificat HTTPS est autosigne: verifier son empreinte avant de se connecter."
echo "SMTP port 25 limite a localhost. Relais sortant, RecupMail sans compte et RBL: inactifs."
echo "Journal: $LOG"
