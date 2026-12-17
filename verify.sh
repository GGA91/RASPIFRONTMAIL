#!/bin/bash
# Verifications sans injection de messages ni modification des configurations.
set -uo pipefail
export PATH=/usr/sbin:/usr/bin:/sbin:/bin LC_ALL=C.UTF-8
umask 077
[[ $EUID == 0 ]] || { echo "Lancer sudo bash verify.sh"; exit 2; }
[[ $# -le 1 && ( $# == 0 || $1 == --initial ) ]] || exit 2
errors=0
check() {
 local name=$1; shift
 if "$@" >/dev/null 2>&1; then printf '[OK] %s\n' "$name"
 else printf '[ERREUR] %s\n' "$name"; ((errors+=1)); fi
}
warn() { printf '[INFO] %s\n' "$*"; }
json_ok() {
 local key=$1; shift
 "$@" | python3 -I -c 'import json,sys; v=json.load(sys.stdin); sys.exit(0 if v.get(sys.argv[1]) is True else 1)' "$key"
}
sql_check() {
 local user=$1 file=$2
 runuser -u "$user" -- php -r 'require $argv[1]; exit(connexionDB()->query("SELECT 1")->fetchColumn()==1?0:1);' "$file"
}
schema_check() {
 [[ $(mariadb -N frontmail_db -e 'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema="frontmail_db" AND TABLE_TYPE="BASE TABLE"') == 13 ]]
}
initial_admin() {
 [[ $(mariadb -N frontmail_db -e "SELECT COUNT(*) FROM utilisateurs WHERE role='administrateur' AND actif=1") -ge 1 ]]
}
smtp_greeting() {
 python3 -I -c 'import smtplib,sys; s=smtplib.SMTP("127.0.0.1",int(sys.argv[1]),timeout=15); c,_=s.ehlo(); s.quit(); sys.exit(0 if c==250 else 1)' "$1"
}
ROOT=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)
source "$ROOT/installation/clamav-ping.sh"
check_php() {
 php -r 'foreach (["pdo_mysql","mbstring","curl","openssl","xml","zip","gd"] as $x) if(!extension_loaded($x)) exit(1);'
}
check_fetchmail() {
 /usr/local/sbin/frontmail-etat-fetchmail | python3 -I -c 'import json,sys; d=json.load(sys.stdin); sys.exit(0 if d.get("dependances_ok") and d.get("sockets_ok") and d.get("surveillance_active") and (d.get("operationnel") or d.get("attente_compte_actif") or d.get("arret_administratif")) else 1)'
}
check_out() {
 runuser -u www-data -- sudo -n /usr/local/sbin/frontmail-etat-smtp-sortant | python3 -I -c 'import json,sys; d=json.load(sys.stdin); sys.exit(0 if d.get("fichiers_securises") and d.get("application",{}).get("configuration_presente") else 1)'
}
check_https_initial() {
 local host
 host=$(python3 -I -c 'import json; print(json.load(open("/var/lib/frontmail-install/settings.json"))["fqdn"])') || return 1
 curl --noproxy '*' --cacert /etc/frontmail/tls/web.crt --resolve "$host:443:127.0.0.1" \
      --connect-timeout 5 --max-time 20 --fail --silent "https://$host/login.php" >/dev/null
}
# Un service oneshot peut etre enabled meme si son timer est disabled.
# Ne pas supposer que ces unites existent sur toutes les distributions.
check_freshclam_ponctuel() {
 local liste unit etat activite
 liste=$(systemctl list-unit-files 'clamav-freshclam*' --no-legend --no-pager) || return 1
 for unit in clamav-freshclam-once.timer clamav-freshclam-once.service; do
   etat=$(awk -v u="$unit" '$1==u {print $2}' <<< "$liste")
   [[ -n $etat ]] || continue
   case "$etat" in
     disabled|masked|masked-runtime) ;;
     *) return 1 ;;
   esac
   activite=$(systemctl show -p ActiveState --value "$unit") || return 1
   [[ $activite == inactive ]] || return 1
 done
}
check_no_failed() { local result; result=$(systemctl --failed --no-legend --plain) || return 1; [[ -z $result ]]; }
check_group() { [[ $(systemctl show frontmail-collecteur.service -p SupplementaryGroups --value) == *clamav* ]]; }
check_compat() { [[ $(systemctl show clamav-milter-fetchmail.service -p PrivateTmp --value) == no && $(systemctl show clamav-milter-fetchmail.service -p NoNewPrivileges --value) == yes ]]; }
check_secret_ownership() {
 local f
 for f in /usr/local /usr/local/sbin /usr/local/lib /usr/local/lib/frontmail /usr/local/lib/frontmail/supervision /usr/local/sbin/frontmail-* /usr/local/sbin/monitor-raspifrontmail.py /usr/local/lib/frontmail/*.py /usr/local/lib/frontmail/supervision/*.json; do
   [[ ! -L "$f" && $(stat -c '%u' "$f") == 0 ]] && [[ $(( 8#$(stat -c '%a' "$f") & 022 )) == 0 ]] || return 1
 done
 python3 -IB -c 'import sys; from pathlib import Path; sys.path.insert(0,sys.argv[1]+"/installation"); from preflight import privileged_files; sys.exit(bool(privileged_files(Path(sys.argv[1]))))' "$ROOT"
}
# Mount namespace of a real www-data Apache worker, then the application's PHP
# code with Apache's php.ini and conf.d. Not a real HTTP request or seccomp clone.
apache_pid() {
 local pid
 pid=$(pgrep -o -u www-data -x apache2) || return 1
 [[ $pid =~ ^[0-9]+$ && -r /proc/$pid/status ]] || return 1
 printf '%s\n' "$pid"
}
apache_ns() {
 local pid
 pid=$(apache_pid) || return 1
 timeout --kill-after=2s 40s nsenter --target "$pid" --mount -- "$@"
}
apache_web() {
 apache_ns /usr/sbin/runuser -u www-data -- "$@"
}
apache_php() {
 local version ini
 version=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;') || return 1
 ini="/etc/php/$version/apache2"
 [[ -f $ini/php.ini && -d $ini/conf.d ]] || return 1
 apache_web /usr/bin/env "PHP_INI_SCAN_DIR=$ini/conf.d" /usr/bin/php -c "$ini/php.ini" -d pcre.jit=0 -r "$1"
}
apache_json() {
 apache_web /usr/bin/sudo -n "$@" | python3 -I -c 'import json,sys; v=json.load(sys.stdin); sys.exit(0 if isinstance(v,dict) and not v.get("erreur") and v.get("succes",True) is not False and v.get("ok",True) is not False else 1)'
}
apache_ecritures() {
 local dir opts
 for dir in /etc/postfix /etc/frontmail /etc/clamav /etc/spamassassin /etc/default; do
   opts=$(apache_ns /usr/bin/findmnt -n -T "$dir" -o OPTIONS) || return 1
   [[ ,$opts, == *,rw,* ]] || return 1
   # Only sudo-authorized engines should be able to modify those directories.
   apache_web /usr/bin/test ! -w "$dir" || return 1
 done
}
apache_protections() {
 local opts
 opts=$(apache_ns /usr/bin/findmnt -n -T /etc/sudoers -o OPTIONS) || return 1
 [[ ,$opts, == *,ro,* ]] || return 1
 [[ $(systemctl show apache2.service -p ProtectSystem --value) == full ]] || return 1
 [[ $(systemctl show apache2.service -p MemoryDenyWriteExecute --value) == yes ]] || return 1
}
# Lecture du cache RBL avec les droits et le namespace du serveur Web.
check_rbl_web() {
 apache_web /usr/bin/python3 -I -c 'import json,time,sys; d=json.load(open("/var/lib/frontmail/rbl-web/etat.json")); sys.exit(0 if d.get("version")==1 and d.get("initialise") is True and d.get("transaction_presente") is False and d.get("postfix_conforme") is True and d.get("brouillon") is False and isinstance(d.get("configuration"),dict) and 0 <= time.time()-d["date_collecte"] <= 180 else 1)'
}
# Passage reel par sudo depuis le namespace Apache, sans mutation.
check_rbl_passerelle() {
 printf '%s\n' '{"action":"verifier"}' | json_ok conforme apache_web /usr/bin/sudo -n /usr/local/sbin/frontmail-rbl-web
}
check_rbl_initial() {
 python3 -I -c 'import json,sys; d=json.load(open("/etc/frontmail/rbl.json")); sys.exit(0 if d=={"version":1,"actif":False,"fournisseurs":[]} else 1)'
}
echo '========== Diagnostic RASPIFRONTMAIL =========='
check 'Modules PHP' check_php
check 'Configuration Apache' apache2ctl configtest
for unit in postfix mariadb apache2 spamd spamass-milter clamav-daemon clamav-freshclam clamav-milter spamass-milter-fetchmail clamav-milter-fetchmail rsyslog; do
 check "Service $unit" systemctl is-active --quiet "$unit"
done
check 'FreshClam permanent active au demarrage' systemctl is-enabled --quiet clamav-freshclam.service
check 'FreshClam ponctuel (service et timer) desactive' check_freshclam_ponctuel
for unit in frontmail-collecteur.timer frontmail-bayes.timer frontmail-fetchmail-watchdog.timer frontmail-retention-antivirus.timer frontmail-retention-fetchmail.timer frontmail-etat-rbl.timer; do
 check "Timer $unit actif" systemctl is-active --quiet "$unit"
 check "Timer $unit active au demarrage" systemctl is-enabled --quiet "$unit"
done
check 'Schema SQL (13 tables)' schema_check
check 'Administrateur actif' initial_admin
check 'Connexion SQL www-data' sql_check www-data /var/www/raspifrontmail/config/database.php
check 'Connexion SQL frontmail' sql_check frontmail /opt/raspifrontmail/scripts/connexion.php
check 'Syntaxe sudoers' visudo -c
check 'Scripts privilegies non modifiables par les groupes/autres' check_secret_ownership
check 'Routage conforme via sudoers Web' json_ok conforme runuser -u www-data -- sudo -n /usr/local/sbin/frontmail-gestion-routage-smtp verifier
check 'SMTP sortant consultable' check_out
check 'Outil DNS RBL (dig)' test -x /usr/bin/dig
check 'Moteur RBL initialise' json_ok initialise /usr/local/sbin/frontmail-gestion-rbl etat
check 'Configuration RBL conforme a Postfix' json_ok conforme /usr/local/sbin/frontmail-gestion-rbl verifier
check 'Apache : etat RBL publie, conforme et recent (namespace)' check_rbl_web
check 'Apache : passerelle Web RBL conforme (namespace)' check_rbl_passerelle
check 'Parametres antispam consultables' runuser -u www-data -- sudo -n /usr/local/sbin/frontmail-parametres-antispam consulter
check 'Parametres antivirus consultables' runuser -u www-data -- sudo -n /usr/local/sbin/frontmail-parametres-antivirus consulter
check 'Verification maintenance antivirus' runuser -u www-data -- sudo -n /usr/local/sbin/frontmail-execution-maintenance verifier
check 'Listes blanches consultables' runuser -u www-data -- sudo -n /usr/local/sbin/frontmail-gestion-listes liste blanche
check 'Listes noires consultables' runuser -u www-data -- sudo -n /usr/local/sbin/frontmail-gestion-listes liste noire
check 'Base Bayes' runuser -u spamass-milter -- env HOME=/var/lib/spamass-milter sa-learn --dump magic
check 'RecupMail (actif, en attente ou arret administratif)' check_fetchmail
# These tests reproduce the Ubuntu sudoers masking failure before an installation
# can be marked complete. HTTP browser-level tests remain part of the manual recipe.
check 'Apache : consultation routage via PHP (namespace)' apache_php 'require "/var/www/raspifrontmail/includes/routage_smtp.php"; consulterRoutageSMTP();'
check 'Apache : consultation SMTP sortant via PHP (namespace)' apache_php 'require "/var/www/raspifrontmail/includes/smtp_sortant.php"; consulterEtatSMTP();'
check 'Apache : supervision RecupMail via PHP (namespace)' apache_php 'require "/var/www/raspifrontmail/includes/fetchmail.php"; consulterEtatFetchmail(); consulterComptesFetchmail();'
check 'Apache : lecture domaines et destinataires Postfix' apache_web /usr/bin/php -r 'foreach (["/etc/postfix/main.cf","/etc/postfix/relay_recipients"] as $f) if(file($f)===false) exit(1);'
check 'Apache : consultation antispam (namespace)' apache_json /usr/local/sbin/frontmail-parametres-antispam consulter
check 'Apache : consultation antivirus (namespace)' apache_json /usr/local/sbin/frontmail-parametres-antivirus consulter
check 'Apache : consultation liste blanche (namespace)' apache_web /usr/bin/sudo -n /usr/local/sbin/frontmail-gestion-listes liste blanche
check 'Apache : consultation liste noire (namespace)' apache_web /usr/bin/sudo -n /usr/local/sbin/frontmail-gestion-listes liste noire
check 'Apache : chemins moteurs montes en rw, non modifiables par www-data' apache_ecritures
if [[ $(. /etc/os-release; printf '%s' "$ID") == ubuntu ]]; then
 check 'Apache : sudoers en lecture seule et durcissement conserve' apache_protections
fi
check 'ClamAV PING' clamd_ping
for socket in /var/spool/postfix/clamav/clamav-milter.ctl /var/spool/postfix/spamass/spamass.sock /var/spool/postfix/clamav-fetchmail/clamav-milter.ctl /var/spool/postfix/spamass-fetchmail/spamass.sock; do
 check "Socket Milter $socket" runuser -u postfix -- test -S "$socket"
 check "Acces Postfix $socket" runuser -u postfix -- test -w "$socket"
done
check 'SMTP local 25 EHLO' smtp_greeting 25
check 'SMTP local 2525 EHLO' smtp_greeting 2525
check 'Compatibilite Milter/AppArmor' check_compat
check 'Acces collecteur aux journaux ClamAV' check_group
check 'Journal SMTP present et non vide' test -s /var/log/mail.log
check 'Aucune unite systemd en echec' check_no_failed
if [[ ${1:-} == --initial ]]; then
 check 'RBL initialement desactivees, sans fournisseur' check_rbl_initial
 check 'HTTPS initial (certificat genere, sans ignorer TLS)' check_https_initial
 check 'Collecte generale initiale' test "$(systemctl show frontmail-collecteur.service -p Result --value)" = success
 check 'Donnees etat_systeme inserees' test "$(mariadb -N frontmail_db -e 'SELECT COUNT(*) FROM etat_systeme')" -gt 0
 check 'Donnees Bayes inserees' test "$(mariadb -N frontmail_db -e 'SELECT COUNT(*) FROM etat_bayes WHERE collecte_ok=1')" -gt 0
 check 'Collecte Bayes initiale' test "$(systemctl show frontmail-bayes.service -p Result --value)" = success
fi
warn 'Tests PHP CLI dans le namespace de montage Apache, pas de requete HTTP authentifiee ni de modification depuis le Web.'
warn 'Pas de test de distribution, EICAR, GTUBE ou restauration de transaction; a valider en laboratoire.'
if (( errors )); then echo "$errors verification(s) en echec."; exit 1; fi
echo 'Verification du socle reussie.'
