# RASPIFRONTMAIL — installation 1.0.0

**Version 1.0.0 du 17 décembre 2026. Installation et redémarrage de la RC3 validés sur Raspberry Pi 5 ARM64 avec SSD vierge, sans intervention manuelle. Le code fonctionnel de l’installateur est inchangé ; les essais de bout en bout et la portabilité AMD64 restent à compléter avant mise en production sur les configurations concernées.**

L'installation actuelle cible Debian 13 AMD64 et ARM64 ainsi qu'Ubuntu 26.04 AMD64 (expérimental). Les reprises et consultations Web des pilotes précédents sur AMD64 sont des acquis de développement, pas une validation complète de cette version.

Sur Raspberry Pi 5, utiliser un système 64 bits minimal, sur un SSD dédié. Vérifier :

```bash
cat /etc/os-release
dpkg --print-architecture
ps -p 1 -o comm=
```

Le contrôle de plateforme accepte exactement `debian:13:amd64`, `debian:13:arm64` et `ubuntu:26.04:amd64`. Si Raspberry Pi OS est identifié autrement dans /etc/os-release, arrêter et adapter le détecteur après vérification ; ne pas falsifier l'identité du système.

## Préparation

- Machine dédiée, Debian 13 ou Ubuntu 26.04 minimale avec systemd, 4 Gio de RAM au minimum (le contrôle exige 3 500 000 kB MemTotal), au moins 5 Gio libres sur les systèmes de fichiers utilisés (10–20 Gio recommandés pour une VM), accès APT et CDN ClamAV.
- Aucun serveur Postfix, MariaDB, Apache, ClamAV, spamd ou Fetchmail déjà installé. Cette version ne migre pas un serveur existant.
- DNS du frontal résolu sur le LAN, premier domaine de messagerie et véritable serveur SMTP de destination distinct du frontal.
- Une adresse e-mail administrateur et une adresse IP ou un CIDR du réseau d'administration.
- Copie restaurable du disque virtuel (VM arrêtée) ou image du SSD avant l'essai. Ne pas installer sur le disque de référence ou le frontal de production.

Sur le système **vierge**, sous un compte autorisé à employer sudo :

```bash
sudo apt update
sudo apt install git python3 sudo
git clone https://github.com/GGA91/RASPIFRONTMAIL.git
cd RASPIFRONTMAIL
git checkout v1.0.0
cat VERSION
```

Le clonage HTTPS ne nécessite pas de compte GitHub ni de clé SSH pour accéder au dépôt public.

```bash
sudo bash install.sh --check
# Continuer seulement si le contrôle réussit ET si une copie restaurable existe.
sudo bash install.sh
```

Le contrôle des empreintes compare etc/, opt/, usr/ et var/ au snapshot audité. Ne pas contourner ce contrôle ; toute évolution du dépôt doit être revue et accompagnée d'un nouveau manifeste. Le mode --check vérifie aussi la résolution DNS des miroirs publics prévus (pas leur accessibilité HTTP). Le précontrôle détecte les permissions dangereuses des répertoires parents, les ACL par défaut, les vestiges Frontmail et les paquets serveur préexistants, avant toute modification. Un refus ne supprime ni ne répare automatiquement les fichiers ou ACL. Une reprise incomplète contrôle les scripts déjà présents. Pour une installation terminée, utiliser verify.sh, pas install.sh --check. Les scripts d'installation sont eux-mêmes des programmes privilégiés : les lire et n'utiliser qu'une révision de confiance.

## Paquets installés automatiquement

Ne pas installer ces paquets serveur manuellement avant le précontrôle. L'installateur utilise APT et installe Postfix en premier, puis les autres composants :

| Fonction | Paquets APT |
| --- | --- |
| SMTP | `postfix`, `postfix-pcre`, `libsasl2-modules` |
| Web / PHP | `apache2`, `libapache2-mod-php`, `php-cli`, `php-mysql`, `php-mbstring`, `php-curl`, `php-gd`, `php-xml`, `php-zip` |
| Base de données | `mariadb-server`, `mariadb-client` |
| Antispam | `spamassassin`, `spamd`, `spamc`, `spamass-milter` |
| Antivirus | `clamav`, `clamav-daemon`, `clamdscan`, `clamav-freshclam`, `clamav-milter` |
| RecupMail | `fetchmail` |
| DNS et réseau | `bind9-dnsutils`, `iproute2`, `netcat-openbsd`, `curl`, `ufw` |
| TLS | `ca-certificates`, `openssl`, `ssl-cert` |
| Système | `rsyslog`, `python3`, `sudo`, `acl`, `util-linux`, `logrotate` |

Les dépendances transitives sont résolues par APT. Aucun paquet Python externe n'est installé par le script. Les noms de paquets correspondent aux distributions ciblées ; les autres familles Linux ne sont pas prises en charge par cet installateur.

## Paramètres demandés

L'installation demande le nom DNS HTTPS, le domaine de messagerie, le serveur SMTP aval et son port, l'adresse du premier administrateur, puis son réseau d'administration (IP/CIDR). Le moteur de routage 1.3.1 exige au moins un domaine affecté à un serveur actif ; aucun domaine fictif n'est imposé. Le premier domaine diffère du nom DNS du frontal. Vérifier que le serveur aval ne pointe pas vers ce frontal (boucle SMTP). Aucun destinataire n'est précréé.

Les trois comptes SQL utilisent unix_socket, conformément à la VM validée. Le mot de passe web initial est aléatoire et reste dans un fichier root 0600, jamais dans le journal :

```bash
sudo head -n 1 /var/lib/frontmail-install/admin-initial.txt # Identifiant
sudo tail -n 1 /var/lib/frontmail-install/admin-initial.txt # Mot de passe initial
sudo openssl x509 -in /etc/frontmail/tls/web.crt -noout -fingerprint -sha256
```

Comparer l'empreinte du certificat autosigné depuis le navigateur avant de saisir le mot de passe. Le certificat bootstrap a une durée de 365 jours. Installer un certificat de confiance avant mise en production. Se connecter sur https://NOM-DNS/ depuis le réseau d'administration autorisé. Modifier le mot de passe puis supprimer le fichier initial :

```bash
sudo rm /var/lib/frontmail-install/admin-initial.txt
```

Cette installation ne modifie pas le pare-feu, n'autorise pas de flux entrant sur SMTP depuis le réseau et n'active ni relais SMTP sortant configuré, ni compte RecupMail, ni superviseur par courriel autonome. Les RBL sont initialisées mais désactivées, sans fournisseur préconfiguré. Le port 2525 reste exclusivement en boucle locale. Le serveur Web est accessible seulement au réseau fourni et à localhost via la configuration Apache ; le pare-feu doit également être adapté au réseau réel. Ne pas exposer l'administration publiquement.

### Mise en service SMTP (après validation fonctionnelle)

Configurer les domaines, les destinataires autorisés et le serveur SMTP aval dans le Web. Valider le routage, assurer DNS et pare-feu, puis choisir l'interface d'écoute du port 25. Ce changement est volontairement hors installation initiale. Il nécessite un redémarrage Postfix et un test de refus des destinataires/domaines inconnus et du relais non autorisé (pas simplement un contrôle de démarrage). Le relais sortant authentifié et les comptes RecupMail sont configurés ensuite dans le Web. Les secrets ne figurent pas dans Git.

## Listes de réputation IP (RBL/DNSBL)

Le fichier initial `/etc/frontmail/rbl.json` est généré à partir de `installation/rbl.example.json` ; aucune liste ni clé propre à un fournisseur n'est imposée. L'installation initialise le moteur, vérifie la conformité de Postfix et active la publication de l'état par timer systemd, sans activer de blocage RBL.

Contrôles en lecture :

```bash
sudo /usr/local/sbin/frontmail-gestion-rbl etat
sudo /usr/local/sbin/frontmail-gestion-rbl verifier
systemctl list-timers frontmail-etat-rbl.timer --all
```

La page Postfix donne accès à l'administration Web des RBL (rbl.php). L'administrateur peut ajouter, modifier ou supprimer les fournisseurs, régler l'activation générale et choisir leur mode. La passerelle privilégiée frontmail-rbl-web reçoit une requête JSON sans argument via une règle sudoers dédiée. Le diagnostic verify.sh vérifie également cette passerelle dans le contexte Apache, sans modifier la configuration. Avant d'activer une liste, configurer un fournisseur compatible avec le résolveur DNS et ses conditions d'utilisation, vérifier ses réponses DNS, puis tester en mode observation. Le moteur limite ses modifications au service SMTP entrant `smtp/inet`, et non au service local RecupMail sur le port 2525. Les configurations et sauvegardes réelles restent hors Git.

## Diagnostic et reprise

```bash
sudo bash verify.sh
sudo systemctl --failed --no-pager
sudo tail -n 100 /var/log/raspifrontmail-install.log
```

En cas d'erreur, les phases terminées sont marquées dans /var/lib/frontmail-install/. L'installateur s'arrête avec un nom de phase et un code d'erreur. Corriger la cause et relancer **uniquement sur la même installation incomplète**, avant toute utilisation réelle :

```bash
sudo bash install.sh --resume
```

La phase d'installation interrompue recommence ; les cartes/configurations initiales de la phase messagerie peuvent être réécrites. Cette reprise n'est ni une migration, ni une restauration transactionnelle globale. Une fois l'installation marquée terminée, toute relance est refusée, y compris --check. Restaurer une copie du disque virtuel ou du SSD vierge pour repartir à zéro ; ne pas effacer à la main les marqueurs sur un serveur utilisé.

| Phase en échec | Contrôle à effectuer |
|---|---|
| paquets | DNS, accès Internet APT, espace, état dpkg |
| comptes/sources | permissions, présence des paquets, visudo, intégrité du dépôt |
| base | journalctl -u mariadb, droits et schéma, aucun serveur préexistant |
| messagerie | postfix check, spamassassin --lint, fichiers /etc |
| web | apache2ctl configtest, a2ensite, certificat, DNS |
| compatibilite-web | Ubuntu : unité Apache fournisseur, drop-ins locaux, journal Apache |
| activation | journalctl -u clamav-freshclam, -u clamav-daemon, -u postfix ; premier téléchargement des signatures |
| rbl | disponibilité de dig, conformité Postfix, état publié, journalctl -u frontmail-etat-rbl.service |
| finalisation-antivirus | disponibilité de clamd et du Milter SMTP, journal FreshClam |
| diagnostic | sudo bash verify.sh, journalctl du service signalé |

L'attente des premières signatures ClamAV est bornée à 10 minutes ; en cas de problème CDN ou Internet, diagnostiquer freshclam puis reprendre. Aucun téléchargement parallèle forcé.

Sur les distributions qui fournissent les unités FreshClam ponctuelles, l'installateur désactive le service clamav-freshclam-once.service ET son timer avant de lancer clamav-freshclam.service. La RC2 avait désactivé le timer sans désactiver le service : au redémarrage ARM64, les deux instances se disputaient le verrou du journal. Après désactivation du service ponctuel, le daemon et le diagnostic ont fonctionné y compris après redémarrage. Cette correction est intégrée à la RC3 ; verify.sh vérifie également l'activation du daemon au démarrage et l'absence d'activation ou d'activité du mécanisme ponctuel.

## Choix de la version

- Scripts privilégiés déployés root:root, droits Web limités ; le dépôt source reste éditable par le développeur.
- Compatibilité AppArmor du seul Milter RecupMail : PrivateTmp=false, NoNewPrivileges conservé. Pas de désactivation globale d'AppArmor.
- Collecteur membre des groupes supplémentaires adm et clamav via systemd.
- Limites ClamAV initiales : 25 Mio fichier/flux/Milter, 100 Mio scan, quatre threads ; AlertExceedsMax activé. Seuil antispam 6, rejet SMTP 8, apprentissage automatique actif. Aucun réglage de langue antispam imposé.
- Superviseur courriel autonome non activé (configuration SMTP et température facultative reportées).
- Aucune mise à jour automatique du code applicatif. Ubuntu 26.04 AMD64 est expérimental ; autres versions Ubuntu refusées. Reprise 0.6 et consultation Web validées sur Ubuntu après ajustement manuel des permissions et de la surcharge Apache. La recette 1.0.0 sur AMD64 doit être rejouée sur une copie vierge.

## Apache Ubuntu 26.04 : compatibilité administration
La phase `compatibilite-web` installe une surcharge dédiée uniquement sur Ubuntu. Elle ne modifie pas l'unité fournisseur, vérifie que la liste InaccessiblePaths correspond à l'unité observée sur la VM, et refuse les autres surcharges locales concurrentes. Un redémarrage Apache est nécessaire pour prendre en compte son espace de montage. La surcharge retire uniquement le masquage de sudoers et sudoers.d, sans changer leurs droits. ProtectSystem=full, MemoryDenyWriteExecute, PrivateTmp et les autres exclusions restent en vigueur. PCRE JIT est désactivé dans le vhost Frontmail pour éviter l'avertissement de mémoire exécutable.

Les seules nouvelles exceptions en écriture au montage en lecture seule de /etc sont /etc/postfix, /etc/frontmail, /etc/clamav, /etc/spamassassin et /etc/default. Ce dernier répertoire est nécessaire car le moteur antispam remplace son fichier spamass-milter par renommage atomique ; autoriser le fichier seul ne suffit pas. Ces exceptions concernent les processus privilégiés autorisés : elles ne donnent pas de droit d’écriture Unix à www-data et ne changent aucune règle sudoers. Elles diminuent néanmoins le cloisonnement des sous-processus root d'Apache. Les modifications Web n'ont pas encore été testées avec ces exceptions. Ne pas utiliser en production tant que la recette complète n'est pas validée.

verify.sh contrôle les appels PHP aux véritables bibliothèques Web depuis l’espace de montage d'un processus Apache www-data et avec la configuration PHP Apache. Il vérifie également les montages d'écriture attendus et l'absence de droit d'écriture direct de www-data sur ces cinq répertoires. Ce test n'hérite pas du filtre seccomp ni de tous les attributs du processus Apache et ne remplace pas un test HTTP authentifié. Sur une installation déjà terminée, ne pas utiliser cet installateur comme une mise à niveau automatique ; conserver le système existant et tester cette version sur une copie vierge.

## Support

Projet fourni en l'état, sans assistance individuelle. Pour un signalement reproductible, préciser la version Git, la distribution et l'architecture, la phase en échec, et le résultat de verify.sh. Examiner et anonymiser les journaux avant tout partage ; ne jamais publier les mots de passe, les fichiers de comptes de messagerie, les clés privées ou des messages reçus.
