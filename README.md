# RASPIFRONTMAIL

## Frontal de messagerie SMTP

**Version 1.0.0 — 17 décembre 2026. Installation automatisée validée sur Raspberry Pi 5 ARM64 (Debian 13). Les essais fonctionnels et de portabilité restant à réaliser sont documentés dans VALIDATION.md.**

RASPIFRONTMAIL est une solution de protection, de filtrage, de routage et de supervision des messageries électroniques fonctionnant sous Linux.

Placée en amont d'un serveur de messagerie, elle analyse les messages entrants, bloque les virus et les courriers indésirables, puis transmet les messages autorisés au serveur de destination.

**RASPIFRONTMAIL n'est pas un serveur de boîtes aux lettres.** Il ne conserve pas les messages comme un serveur de messagerie classique et ne fournit pas de service de consultation POP3, IMAP ou Webmail aux utilisateurs. Le stockage définitif des messages et leur consultation restent du ressort du serveur de destination.

Le frontal assure la transmission par SMTP vers un ou plusieurs serveurs de messagerie internes, notamment :

- Microsoft Exchange ;
- un NAS hébergeant un serveur de messagerie (par exemple Synology Mail Server) ;
- un serveur SMTP hébergé dans le cloud, sous réserve de compatibilité avec les exigences de réception et de transport du service ;
- tout autre serveur de messagerie disposant d'une réception SMTP, et proposant éventuellement POP3 ou IMAP à ses utilisateurs.

Le module RecupMail (Fetchmail) permet également de relever les messages auprès de messageries externes POP3 ou IMAP, de les filtrer puis de les transmettre aux serveurs de destination par SMTP.

La file d'attente et les messages placés en quarantaine peuvent être conservés temporairement sur le frontal, jusqu'à leur distribution ou à une décision de l'administrateur.

## Fonctionnalités

- Réception et relais SMTP
- Filtrage antispam avec SpamAssassin
- Administration Web des listes de réputation IP (RBL/DNSBL) : ajout, modification et suppression des fournisseurs, observation, protection, diagnostic DNS et suivi dans Postfix
- Protection antivirus avec ClamAV
- Apprentissage bayésien
- Routage SMTP multidomaine et multiserveur
- Gestion des destinataires
- Configuration SMTP sortante
- RecupMail : récupération de messages POP3 et IMAP avec Fetchmail
- Gestion de la file d'attente et de la quarantaine
- Supervision des services système
- Surveillance des ressources matérielles
- Administration sécurisée par interface Web
- Gestion des utilisateurs et des droits
- Journalisation des événements
- Interface multilingue français et anglais

## Technologies utilisées

- Linux Debian et Ubuntu
- Postfix
- SpamAssassin
- ClamAV
- Fetchmail
- Apache
- PHP
- MariaDB
- Python 3
- systemd
- JavaScript
- CSS

## Plateformes

| Distribution | Architecture | Essais précédents | Installation 1.0.0 |
| --- | --- | --- | --- |
| Debian 13 (Trixie) | AMD64 (x86-64) | Application et reprise du pilote 0.3 validées | À tester sur système vierge |
| Ubuntu 26.04 LTS | AMD64 (x86-64) | Application et consultation Web validées avec les pilotes précédents | À tester sur système vierge (support expérimental) |
| Debian 13 / Raspberry Pi 5 | ARM64 (aarch64) | Installation intégrale RC3 sur SSD vierge, sans correction manuelle ; diagnostic réussi avant et après redémarrage | Validée sur le code installateur de la RC3, inchangé fonctionnellement |

Le projet n'est pas limité au Raspberry Pi. L'installateur reconnaît strictement Debian 13 AMD64/ARM64 et Ubuntu 26.04 AMD64 ; il contrôle notamment l'identifiant de distribution. Sur Raspberry Pi OS 64 bits, vérifier cette identification avant installation (voir le guide).

Les validations des versions pilotes AMD64 ne constituent pas une recette de la 1.0.0. La validation ARM64 porte sur l’installation et le diagnostic du socle ; les tests de bout en bout sont distincts.

## Installation

RASPIFRONTMAIL est destiné à une machine dédiée, utilisant une distribution et une architecture prises en charge.

Prévoir au minimum 4 Gio de mémoire vive (8 Gio conseillés pour le Raspberry Pi 5 de recette), un accès aux dépôts de paquets et aux mises à jour ClamAV, ainsi qu'une configuration réseau et DNS opérationnelle.

Récupérer la version depuis le dépôt Git (tag `v1.0.0`). Depuis la racine du clone :

```bash
sudo bash install.sh --check
```

Le précontrôle ne modifie pas le système. Il vérifie notamment les ressources disponibles, l'intégrité des sources, les permissions et l'absence d'installation incompatible.

Sur une machine vierge dédiée, après sauvegarde et si le précontrôle réussit :

```bash
sudo bash install.sh
```

L'installateur déploie les composants nécessaires, configure les services et effectue un diagnostic final. Il ne doit pas servir à écraser une installation existante.

Pour diagnostiquer une installation existante :

```bash
sudo bash verify.sh
```

Consulter [INSTALLATION.md](INSTALLATION.md) pour les prérequis, les modalités d'installation et de reprise, et [VALIDATION.md](VALIDATION.md) pour les essais de recette.

## Organisation du dépôt

- `etc/` : configurations et services système
- `opt/` : collecteurs et structure SQL
- `usr/` : scripts et bibliothèques système
- `var/` : application Web
- `installation/` : composants de l'installateur
- `install.sh` : installation automatisée
- `verify.sh` : diagnostic d'une installation existante
- `VERSION` : version globale du projet
- `CHANGELOG.md` : historique des évolutions
- `LICENSE` : texte de la licence GNU AGPL v3

## État du projet

Version 1.0.0 : première version définitive issue de la RC3, sans modification fonctionnelle de l'application ou de l'installateur. Installation automatisée validée sur Raspberry Pi 5 ARM64 avec SSD vierge, puis redémarrage et diagnostic réussis. Les essais de distribution SMTP, de filtrage de bout en bout, de restauration et de recette AMD64 sur système vierge restent à compléter.

Voir [CHANGELOG.md](CHANGELOG.md) pour les évolutions et [VALIDATION.md](VALIDATION.md) pour les essais.

## Sécurité

Les identifiants, mots de passe, clés privées, certificats et données d'exploitation ne sont pas destinés à être intégrés dans ce dépôt. Les configurations propres à chaque installation, notamment `/etc/frontmail/rbl.json`, sont exclues de Git.

## Licence

RASPIFRONTMAIL est distribué sous licence **GNU Affero General Public License version 3.0 (AGPL-3.0-only)**.

Copyright © 2026 GGA91.

Le texte intégral de la licence est disponible dans le fichier [LICENSE](LICENSE).

Le logiciel est fourni en l'état, sans garantie de fonctionnement, de disponibilité ou d'adéquation à un usage particulier, dans les limites prévues par la législation applicable.

Aucun engagement de maintenance, d'assistance à l'installation ou de support technique individuel n'est fourni par l'auteur.

L'installation et l'exploitation de RASPIFRONTMAIL nécessitent des compétences en administration Linux, en réseaux et en messagerie électronique.

Les composants tiers restent soumis à leurs licences respectives.

## Auteur

GGA91
