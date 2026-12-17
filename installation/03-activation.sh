web() {
 # HTTPS local bootstrap: no certificate or private key from the repository.
 install -d -o root -g root -m 0700 /etc/frontmail/tls
 if [[ ! -s /etc/frontmail/tls/web.key || ! -s /etc/frontmail/tls/web.crt ]]; then
   openssl req -x509 -newkey rsa:3072 -sha256 -nodes -days 365 \
     -subj "/CN=$FQDN" -addext "subjectAltName=DNS:$FQDN" \
     -keyout /etc/frontmail/tls/web.key -out /etc/frontmail/tls/web.crt
 fi
 chmod 0600 /etc/frontmail/tls/web.key
 chmod 0644 /etc/frontmail/tls/web.crt
 cat > /etc/apache2/sites-available/raspifrontmail.conf <<HTTP
<VirtualHost *:80>
    ServerName $FQDN
    Redirect permanent / https://$FQDN/
</VirtualHost>
HTTP
 cat > /etc/apache2/sites-available/raspifrontmail-ssl.conf <<HTTP
<VirtualHost *:443>
    ServerName $FQDN
    DocumentRoot /var/www/raspifrontmail/public_html
    SSLEngine on
    php_admin_value pcre.jit 0
    SSLCertificateFile /etc/frontmail/tls/web.crt
    SSLCertificateKeyFile /etc/frontmail/tls/web.key
    <Directory /var/www/raspifrontmail/public_html>
        Options -Indexes
        AllowOverride None
        Require ip 127.0.0.1 ::1 $ADMIN_NET
        DirectoryIndex index.php
    </Directory>
    <FilesMatch "^\\.">
        Require all denied
    </FilesMatch>
    ErrorLog \${APACHE_LOG_DIR}/raspifrontmail-error.log
    CustomLog \${APACHE_LOG_DIR}/raspifrontmail-access.log combined
</VirtualHost>
HTTP
 chmod 0644 /etc/apache2/sites-available/raspifrontmail*.conf
 a2enmod ssl
 a2dissite 000-default default-ssl
 a2ensite raspifrontmail raspifrontmail-ssl
 apache2ctl configtest
 # Do not open firewall ports: the operator must restrict management access to a trusted LAN.
}

# Le paquet peut activer a la fois le timer ET le service ponctuel au boot.
# Arreter et desactiver les deux, si presents, avant de lancer le daemon.
desactiver_freshclam_ponctuel() {
 local unit liste etat
 liste=$(systemctl list-unit-files 'clamav-freshclam*' --no-legend --no-pager) || return 1
 for unit in clamav-freshclam-once.timer clamav-freshclam-once.service; do
   etat=$(awk -v u="$unit" '$1==u {print $2}' <<< "$liste")
   [[ -n $etat ]] || continue
   case "$etat" in
     masked|masked-runtime) systemctl stop "$unit" || return 1 ;;
     *) systemctl disable --now "$unit" || return 1 ;;
   esac
 done
}

activation() {
 systemctl daemon-reload
 desactiver_freshclam_ponctuel
 systemctl enable clamav-freshclam.service
 systemctl start clamav-freshclam.service
 # Wait for the normal update daemon; never run two freshclam processes.
 local ok=0
 for ((i=0;i<120;i++)); do
   if compgen -G '/var/lib/clamav/main.c[vl]d' >/dev/null && compgen -G '/var/lib/clamav/daily.c[vl]d' >/dev/null; then ok=1; break; fi
   ((i%12!=0)) || echo "Attente des signatures ClamAV ($((i*5)) s)..."
   sleep 5
 done
 [[ $ok == 1 ]] || { echo "Signatures absentes: journalctl -u clamav-freshclam -n 40; relancer --resume."; return 1; }
 systemctl enable clamav-daemon.socket clamav-daemon.service
 systemctl start clamav-daemon.socket clamav-daemon.service
 attendre_clamd
 systemctl enable --now spamd.service
 # Debian SysV-generated units: enable and start separately.
 systemctl enable spamass-milter.service clamav-milter.service
 systemctl start spamass-milter.service clamav-milter.service
 systemctl enable --now spamass-milter-fetchmail.service clamav-milter-fetchmail.service
 systemctl enable --now postfix.service
 systemctl enable --now apache2.service
 systemctl reload apache2.service
 systemctl enable --now frontmail-fetchmail.service
 systemctl start frontmail-collecteur.service frontmail-bayes.service
 systemctl enable --now frontmail-collecteur.timer frontmail-bayes.timer \
   frontmail-fetchmail-watchdog.timer frontmail-retention-antivirus.timer frontmail-retention-fetchmail.timer
 systemctl start frontmail-retention-antivirus.service
 # Optional standalone mail monitor is deployed but neither configured nor enabled.
}

# Phase dediee, apres le demarrage de Postfix. Reprise sans ecraser le JSON.
initialiser_rbl() {
 systemctl is-active --quiet postfix.service
 test -x /usr/bin/dig || { echo "dig absent : installer bind9-dnsutils."; return 1; }
 install -d -o root -g root -m 0755 /var/lib/frontmail
 install -d -o root -g root -m 0700 /var/lib/frontmail/rbl /var/backups/frontmail/rbl
 if [[ ! -e /etc/frontmail/rbl.json && ! -L /etc/frontmail/rbl.json ]]; then
   install -o root -g root -m 0600 "$ROOT/installation/rbl.example.json" /etc/frontmail/rbl.json
 fi
 [[ -f /etc/frontmail/rbl.json && ! -L /etc/frontmail/rbl.json ]] || return 1
 [[ $(stat -c '%u:%g:%a' /etc/frontmail/rbl.json) == 0:0:600 ]] || return 1
 /usr/local/sbin/frontmail-gestion-rbl initialiser
 /usr/local/sbin/frontmail-gestion-rbl verifier
 systemctl start frontmail-etat-rbl.service
 systemctl enable --now frontmail-etat-rbl.timer
 systemctl is-active --quiet frontmail-etat-rbl.timer
}

# Also executed after a resume where activation.ok already exists (pilot 0.2).
finaliser_antivirus() {
 # Reprise : activation.ok peut dater d'avant un reboot ou une correction.
 desactiver_freshclam_ponctuel
 systemctl enable --now clamav-freshclam.service
 systemctl is-active --quiet clamav-freshclam.service
 systemctl is-active --quiet clamav-daemon.service
 clamd_ping
 systemctl start clamav-milter.service
 systemctl is-active --quiet clamav-milter.service
 test -S /var/spool/postfix/clamav/clamav-milter.ctl
 # Retain the journal; clear only a residual failure of the obsolete updater,
 # after verifying the permanent updater and actual scanner.
 if systemctl is-failed --quiet clamav-freshclam-once.service; then
   echo "[INFO] Echec anterieur de FreshClam ponctuel (service remplace par le daemon permanent):"
   journalctl -b -u clamav-freshclam-once.service -n 25 --no-pager
   systemctl reset-failed clamav-freshclam-once.service
 fi
}
