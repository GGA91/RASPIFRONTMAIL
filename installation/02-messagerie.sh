# Configuration initiale: no mail accepted outside loopback until explicitly commissioned.
option_clamav() {
 local f=$1 key=$2 val=$3
 # file from Debian package, preserve other distribution defaults
 sed -i -E "/^[[:space:]]*$key[[:space:]]+/d" "$f"
 printf '%s %s\n' "$key" "$val" >> "$f"
}
messagerie() {
 systemctl stop postfix.service clamav-milter.service clamav-daemon.service clamav-daemon.socket 2>/dev/null || true
 systemctl stop spamass-milter.service spamd.service 2>/dev/null || true
 # Copies for manual analysis, not an automatic system rollback.
 install -d -m 0700 "$STATE/avant"
 for f in /etc/postfix/main.cf /etc/postfix/master.cf /etc/spamassassin/local.cf /etc/default/spamass-milter /etc/clamav/clamd.conf /etc/clamav/clamav-milter.conf; do
   [[ -e "$STATE/avant/$(basename "$f")" ]] || cp -a "$f" "$STATE/avant/"
 done
 printf '%s\n' "$FQDN" > /etc/mailname
 chmod 0644 /etc/mailname
 python3 -IB "$ROOT/installation/configurer.py" route "$STATE" "$ROOT"
 chown root:root /etc/frontmail/routage-smtp.json /etc/postfix/transport
 install -o root -g root -m 0644 /dev/null /etc/postfix/relay_recipients
 install -o root -g root -m 0600 /dev/null /etc/postfix/frontmail_sasl_passwd
 for f in relay_recipients transport frontmail_sasl_passwd; do postmap "hash:/etc/postfix/$f"; done
 chmod 0644 /etc/postfix/{transport,relay_recipients}.db
 chmod 0600 /etc/postfix/frontmail_sasl_passwd{,.db}
 cat > /etc/frontmail/smtp-sortant.json <<'JSON'
{"adresse_expediteur":"","nom_expediteur":"RASPIFRONTMAIL","destinataire_notifications":""}
JSON
 chmod 0600 /etc/frontmail/smtp-sortant.json
 cat > /etc/postfix/fetchmail_header_checks <<'MAP'
/^X-Spam-Flag:[[:space:]]*YES/ HOLD Frontmail - Spam Fetchmail
MAP
 chmod 0644 /etc/postfix/fetchmail_header_checks
 postconf -e "myhostname = $FQDN" 'mydestination = $myhostname, localhost' \
   'inet_interfaces = loopback-only' 'inet_protocols = ipv4' 'mynetworks = 127.0.0.0/8' \
   "relay_domains = $DOMAIN" 'relay_recipient_maps = hash:/etc/postfix/relay_recipients' \
   'transport_maps = hash:/etc/postfix/transport' \
   'parent_domain_matches_subdomains = debug_peer_list,fast_flush_domains,mynetworks,permit_mx_backup_networks,qmqpd_authorized_clients,smtpd_access_maps' \
   'smtpd_relay_restrictions = reject_unauth_destination' 'smtpd_reject_unlisted_recipient = yes' \
   'smtpd_client_restrictions =' \
   'smtpd_milters = unix:clamav/clamav-milter.ctl, unix:spamass/spamass.sock' \
   'non_smtpd_milters =' 'milter_default_action = tempfail' 'relayhost =' 'default_transport = smtp' 'relay_transport = relay' \
   'disable_vrfy_command = yes'
 postconf -M '127.0.0.1:2525/inet=127.0.0.1:2525 inet n - y - - smtpd' \
   'fetchmail-cleanup/unix=fetchmail-cleanup unix n - y - 0 cleanup' \
   'frontmail-out/unix=frontmail-out unix - - y - - smtp'
 postconf -P '127.0.0.1:2525/inet/syslog_name=postfix/fetchmail' \
   '127.0.0.1:2525/inet/cleanup_service_name=fetchmail-cleanup' \
   '127.0.0.1:2525/inet/smtpd_milters=unix:clamav-fetchmail/clamav-milter.ctl,unix:spamass-fetchmail/spamass.sock' \
   '127.0.0.1:2525/inet/smtpd_relay_restrictions=reject_unauth_destination' \
   '127.0.0.1:2525/inet/smtpd_recipient_restrictions=reject_unlisted_recipient' \
   '127.0.0.1:2525/inet/smtpd_reject_unlisted_recipient=yes' \
   '127.0.0.1:2525/inet/milter_default_action=tempfail' \
   'fetchmail-cleanup/unix/syslog_name=postfix/fetchmail-cleanup' \
   'fetchmail-cleanup/unix/header_checks=' \
   'fetchmail-cleanup/unix/milter_header_checks=regexp:/etc/postfix/fetchmail_header_checks' \
   'frontmail-out/unix/smtp_tls_security_level=encrypt' \
   'frontmail-out/unix/smtp_tls_wrappermode=no' 'frontmail-out/unix/smtp_sasl_auth_enable=no'
 cat > /etc/spamassassin/local.cf <<'SA'
required_score 6.0
report_safe 0
use_bayes 1
bayes_auto_learn 1
normalize_charset 1
add_header all Status _YESNO_, score=_SCORE_ required=_REQD_ tests=_TESTS_
add_header all Level _STARS(*)_
SA
 chmod 0644 /etc/spamassassin/local.cf
 install -o root -g root -m 0644 /dev/null /etc/spamassassin/frontmail_whitelist.cf
 install -o root -g root -m 0644 /dev/null /etc/spamassassin/frontmail_blacklist.cf
 sed -i '/^OPTIONS=/d' /etc/default/spamass-milter
 cat >> /etc/default/spamass-milter <<'SA'
OPTIONS="-m -r 8 -- -u spamass-milter -s 5242880 -x -X"
SA
 cat > /etc/default/spamass-milter-fetchmail <<'SA'
OPTIONS="-m -- -u spamass-milter -s 5242880 -x -X"
SA
 chmod 0644 /etc/default/spamass-milter*
 # Preserve packaging-specific clamd options; normalize required directives.
 local f=/etc/clamav/clamd.conf
 for item in 'LocalSocket /var/run/clamav/clamd.ctl' 'LocalSocketGroup clamav' 'LocalSocketMode 660' \
   'LogFile /var/log/clamav/clamav.log' 'LogTime true' 'LogFileMaxSize 0' \
   'LogFileUnlock false' 'MaxFileSize 25M' 'MaxScanSize 100M' 'StreamMaxLength 25M' \
   'MaxThreads 4' 'MaxRecursion 16' 'MaxFiles 10000' 'MaxScanTime 120000' 'AlertExceedsMax true'; do
    option_clamav "$f" "${item%% *}" "${item#* }"
 done
 chmod 0644 "$f"; chown root:root "$f"
 cat > /etc/clamav/clamav-milter.conf <<'AV'
MilterSocket /var/spool/postfix/clamav/clamav-milter.ctl
FixStaleSocket true
User clamav
ReadTimeout 120
Foreground false
PidFile /var/run/clamav/clamav-milter.pid
ClamdSocket unix:/var/run/clamav/clamd.ctl
OnClean Accept
OnInfected Reject
OnFail Defer
AddHeader Replace
LogSyslog true
LogFacility LOG_LOCAL6
LogVerbose false
LogInfected Basic
LogClean Basic
LogRotate false
SupportMultipleRecipients false
TemporaryDirectory /tmp
LogFile /var/log/clamav/clamav-milter.log
LogTime true
LogFileUnlock false
LogFileMaxSize 0
MilterSocketGroup postfix
MilterSocketMode 660
MaxFileSize 25M
RejectMsg Message rejected by RASPIFRONTMAIL antivirus
AV
 cat > /etc/clamav/clamav-milter-fetchmail.conf <<'AV'
MilterSocket /var/spool/postfix/clamav-fetchmail/clamav-milter.ctl
MilterSocketGroup postfix
MilterSocketMode 660
FixStaleSocket true
Foreground true
ReadTimeout 120
ClamdSocket unix:/var/run/clamav/clamd.ctl
OnClean Accept
OnInfected Quarantine
OnFail Defer
AddHeader Replace
LogSyslog true
LogFacility LOG_LOCAL6
LogVerbose false
LogInfected Full
LogClean Basic
SupportMultipleRecipients false
TemporaryDirectory /tmp
MaxFileSize 25M
AV
 chown root:root /etc/clamav/clamav-milter{,-fetchmail}.conf
 chmod 0644 /etc/clamav/clamav-milter{,-fetchmail}.conf
 install -d -o clamav -g clamav -m 0755 /var/log/clamav
 for f in clamav.log clamav-milter.log freshclam.log; do
   if [[ ! -e /var/log/clamav/$f ]]; then install -o clamav -g clamav -m 0640 /dev/null "/var/log/clamav/$f"; fi
   chown clamav:clamav "/var/log/clamav/$f"; chmod 0640 "/var/log/clamav/$f"
 done
 # The service-specific collector drop-in grants access even when package logrotate uses adm.
 if ! grep -qsE '^[[:space:]]*mail\.\*[[:space:]]+-?/var/log/mail.log' /etc/rsyslog.conf /etc/rsyslog.d/*.conf; then
   printf 'mail.* -/var/log/mail.log\n' > /etc/rsyslog.d/30-frontmail-mail.conf
   chmod 0644 /etc/rsyslog.d/30-frontmail-mail.conf
 fi
 if [[ ! -e /var/log/mail.log ]]; then
   # Ubuntu rsyslog can drop privileges to syslog; retain adm read access.
   local log_owner=root
   if [[ $ID == ubuntu ]] && getent passwd syslog >/dev/null; then log_owner=syslog; fi
   install -o "$log_owner" -g adm -m 0640 /dev/null /var/log/mail.log
 fi
 systemctl enable --now rsyslog.service
 systemctl restart rsyslog.service
 printf '# Aucun compte RecupMail configure.\n' > /etc/frontmail/fetchmail/fetchmailrc
 chown fetchmail:nogroup /etc/frontmail/fetchmail/fetchmailrc
 chmod 0600 /etc/frontmail/fetchmail/fetchmailrc
 runuser -u spamass-milter -- env HOME=/var/lib/spamass-milter spamassassin --lint
 runuser -u spamass-milter -- env HOME=/var/lib/spamass-milter sa-learn --sync
 postfix check
}
