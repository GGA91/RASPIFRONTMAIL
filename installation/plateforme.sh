# Reconnaissance stricte des plateformes pilotes.
identifier_plateforme() {
 case "$1:$2:$3" in
  debian:13:amd64|debian:13:arm64)
   PLATEFORME="Debian 13"
   MIROIRS_DNS=(deb.debian.org security.debian.org)
   ;;
  ubuntu:26.04:amd64)
   PLATEFORME="Ubuntu 26.04 LTS (pilote experimental)"
   MIROIRS_DNS=(archive.ubuntu.com security.ubuntu.com)
   ;;
  *) return 1 ;;
 esac
}
