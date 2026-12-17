# Functions used by install.sh
paquets() {
 export DEBIAN_FRONTEND=noninteractive
 printf '%s\n' "postfix postfix/main_mailer_type select Local only" "postfix postfix/mailname string $FQDN" | debconf-set-selections
 apt-get -o APT::Update::Error-Mode=any update
 # spamass-milter does not guarantee that the Postfix system account already
 # exists during its postinst. Complete Postfix configuration first.
 apt-get install -y --no-install-recommends postfix postfix-pcre libsasl2-modules
 id postfix >/dev/null
 getent group postfix >/dev/null
 apt-get install -y --no-install-recommends \
  apache2 libapache2-mod-php php-cli php-mysql php-mbstring php-curl php-gd php-xml php-zip \
  mariadb-server mariadb-client \
  spamassassin spamd spamc spamass-milter clamav clamav-daemon clamdscan clamav-freshclam clamav-milter \
  fetchmail rsyslog python3 sudo acl ca-certificates openssl curl ssl-cert iproute2 util-linux netcat-openbsd bind9-dnsutils ufw logrotate
 # Stop SMTP before changing its configuration, and the distribution Fetchmail unit.
 systemctl stop postfix.service
 if systemctl cat fetchmail.service >/dev/null 2>&1; then systemctl disable --now fetchmail.service; fi
}

comptes() {
 if ! getent passwd frontmail >/dev/null; then
   useradd --system --user-group --no-create-home --shell /usr/sbin/nologin frontmail
 fi
 getent group frontmail >/dev/null
 for u in www-data fetchmail spamass-milter clamav postfix; do id "$u" >/dev/null; done
 usermod -d /var/lib/spamass-milter spamass-milter
 install -d -o spamass-milter -g spamass-milter -m 0700 /var/lib/spamass-milter /var/lib/spamass-milter/.spamassassin
 install -d -o fetchmail -g nogroup -m 0700 /var/lib/fetchmail
 install -d -o root -g www-data -m 0750 /etc/frontmail
 setfacl -m u:fetchmail:--x /etc/frontmail
 install -d -o fetchmail -g nogroup -m 0700 /etc/frontmail/fetchmail
 # Le parent doit etre traversable par le Web; les sous-repertoires prives restent en 0700.
 install -d -o root -g root -m 0755 /var/lib/frontmail
 install -d -o root -g root -m 0700 /var/lib/frontmail/routage-smtp /var/lib/frontmail/transactions/fetchmail
 install -d -o root -g root -m 0700 /var/backups/frontmail
 for d in postfix routage-smtp smtp-sortant fetchmail antispam listes antivirus rbl; do
   install -d -o root -g root -m 0700 "/var/backups/frontmail/$d"
 done
 install -d -o clamav -g postfix -m 0750 /var/spool/postfix/{clamav,clamav-fetchmail}
 install -d -o spamass-milter -g postfix -m 0750 /var/spool/postfix/spamass-fetchmail
}

sources() {
 # Production permissions: never expose sudo/root-executed files to editing by www-data.
 install -d -o root -g root -m 0755 /usr/local/lib/frontmail /usr/local/lib/frontmail/supervision /opt/raspifrontmail
 install -o root -g root -m 0644 "$ROOT"/usr/local/lib/frontmail/*.py /usr/local/lib/frontmail/
 install -o root -g root -m 0644 "$ROOT"/usr/local/lib/frontmail/supervision/*.json /usr/local/lib/frontmail/supervision/
 for f in "$ROOT"/usr/local/sbin/frontmail-* "$ROOT"/usr/local/sbin/monitor-raspifrontmail.py; do
   [[ $(basename "$f") != frontmail-export-github ]] || continue
   install -o root -g root -m 0755 "$f" /usr/local/sbin/
 done
 # The Git development export helper is intentionally not deployed.
 for d in opt/raspifrontmail var/www/raspifrontmail; do
   while IFS= read -r -d '' dir; do
     install -d -o root -g root -m 0755 "/$d${dir#"$ROOT/$d"}"
   done < <(find "$ROOT/$d" -type d -print0)
   while IFS= read -r -d '' f; do
     install -o root -g root -m 0644 "$f" "/$d${f#"$ROOT/$d"}"
   done < <(find "$ROOT/$d" -type f -print0)
 done
 python3 -IB "$ROOT/installation/configurer.py" php "$STATE" "$ROOT"
 chown root:frontmail /opt/raspifrontmail/scripts/{connexion,configuration}.php
 chown root:www-data /var/www/raspifrontmail/config/{database,application}.php
 for f in "$ROOT"/etc/sudoers.d/frontmail-*; do
   visudo -cf "$f"
   install -o root -g root -m 0440 "$f" /etc/sudoers.d/
 done
 install -o root -g root -m 0440 "$ROOT/installation/frontmail-routage-smtp" /etc/sudoers.d/
 visudo -c
 while IFS= read -r -d '' f; do
   install -D -o root -g root -m 0644 "$f" "/etc/systemd/system/${f#"$ROOT/etc/systemd/system/"}"
 done < <(find "$ROOT/etc/systemd/system" -type f -print0)
 for f in frontmail-recuperation-routage.service postfix.service.d/frontmail-recuperation.conf clamav-milter-fetchmail.service.d/compatibilite.conf frontmail-collecteur.service.d/clamav.conf; do
   install -D -o root -g root -m 0644 "$ROOT/installation/systemd/$f" "/etc/systemd/system/$f"
 done
 find /var/www/raspifrontmail /opt/raspifrontmail -type f -name '*.php' -print0 | xargs -0 -r -n1 php -l >/dev/null
 systemctl daemon-reload
}

base() {
 systemctl enable --now mariadb.service
 mariadb -e "CREATE DATABASE IF NOT EXISTS frontmail_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
 # On restart of an incomplete fresh install, preserve tables already created.
 sed 's/^CREATE TABLE /CREATE TABLE IF NOT EXISTS /' "$ROOT/opt/raspifrontmail/sql/schema.sql" | mariadb frontmail_db
 mariadb < "$ROOT/installation/droits.sql"
 # Read the generated password from a root-only file, never from argv or output.
 if [[ $(mariadb -N frontmail_db -e 'SELECT COUNT(*) FROM utilisateurs') == 0 ]]; then
   php "$ROOT/installation/creer-admin.php" "$STATE/admin-initial.txt"
 fi
}
