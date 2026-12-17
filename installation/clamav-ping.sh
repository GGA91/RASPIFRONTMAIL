# Interroger clamd via AF_UNIX sous son propre compte, sans Netcat.
clamd_reponse() {
 /usr/bin/timeout --kill-after=1s 4s /usr/bin/sudo -n -u clamav -- /usr/bin/python3 -I -c '
import socket
import sys
try:
    with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as s:
        s.settimeout(3)
        s.connect("/run/clamav/clamd.ctl")
        s.sendall(b"zPING\0")
        reply = bytearray()
        while len(reply) < 64 and not reply.endswith(b"\0"):
            chunk = s.recv(64 - len(reply))
            if not chunk:
                break
            reply.extend(chunk)
        if reply != b"PONG\0":
            print("Reponse inattendue : " + repr(bytes(reply)), file=sys.stderr)
            sys.exit(2)
        print("PONG")
except PermissionError as exc:
    print("Acces refuse : " + str(exc), file=sys.stderr)
    sys.exit(2)
except (FileNotFoundError, ConnectionRefusedError, ConnectionResetError, TimeoutError) as exc:
    print(type(exc).__name__ + ": " + str(exc), file=sys.stderr)
    sys.exit(1)
except OSError as exc:
    print(type(exc).__name__ + ": " + str(exc), file=sys.stderr)
    sys.exit(2)
'
}
clamd_ping() {
 local rep
 if rep=$(clamd_reponse 2>&1) && [[ $rep == PONG ]]; then
   return 0
 fi
 printf '[ERREUR] PING ClamAV : %s\n' "${rep:-aucune reponse}" >&2
 return 1
}
attendre_clamd() {
 local i rep rc
 for ((i=1;i<=10;i++)); do
   if rep=$(clamd_reponse 2>&1); then
     if [[ $rep == PONG ]]; then
       printf '[OK] ClamAV PING : PONG (tentative %d/10).\n' "$i"
       return 0
     fi
     rc=2
   else
     rc=$?
   fi
   printf '[INFO] ClamAV PING %d/10 : code %d, %s\n' "$i" "$rc" "${rep:-aucune reponse}"
   case "$rc" in
     1|124|137) ;;
     *) echo '[ERREUR] PING ClamAV : erreur non transitoire, arret.' >&2; return 1 ;;
   esac
   if (( i < 10 )); then sleep 1; fi
 done
 printf '[ERREUR] ClamAV PING : 10 tentatives maximum. Derniere reponse : %s\n' "${rep:-aucune reponse}" >&2
 return 1
}
