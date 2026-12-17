# Ubuntu 26.04: conserver le durcissement Apache, mais autoriser sudo et les
# remplacements atomiques des configurations effectivement gerees par Frontmail.
compatibilite_web() {
 [[ $ID == ubuntu ]] || return 0
 local target=/etc/systemd/system/apache2.service.d/frontmail-compatibilite.conf
 local vendor=/usr/lib/systemd/system/apache2.service
 local p
 local expected=( /boot /root -/etc/sudoers -/etc/sudoers.d -/etc/ssh -/etc/apt -/etc/.git -/etc/.svn )
 # Refuser une evolution inconnue du fournisseur plutot que perdre des protections.
 local observed sorted_expected sorted_observed
 observed=$(sed -n 's/^InaccessiblePaths=//p' "$vendor")
 sorted_expected=$(printf '%s\n' "${expected[@]}" | LC_ALL=C sort)
 sorted_observed=$(printf '%s\n' "$observed" | LC_ALL=C sort)
 [[ $sorted_expected == "$sorted_observed" ]] || {
   echo "[ERREUR] Liste InaccessiblePaths Apache fournisseur inattendue. Examiner $vendor." >&2; return 1;
 }
 # Refuser un autre override local portant sur ces restrictions.
 # Le seul fichier Frontmail propre a cette phase peut etre remplace a la reprise.
 local dropins
 dropins=$(systemctl show apache2.service -p DropInPaths --value)
 for p in $dropins; do
   [[ $p == "$target" ]] && continue
   if grep -Eq '^[[:space:]]*(InaccessiblePaths|ProtectSystem|ReadWritePaths|ReadOnlyPaths|NoNewPrivileges)=' "$p"; then
     echo "[ERREUR] Surcharge Apache concurrente : $p" >&2; return 1
   fi
 done
 install -D -o root -g root -m 0644 "$ROOT/installation/systemd/apache2.service.d/frontmail-compatibilite.conf" "$target"
 # Une simple recharge ne recree pas le namespace de montage.
 apache2ctl configtest
 systemctl daemon-reload
 systemctl restart apache2.service
 systemctl is-active --quiet apache2.service
}
