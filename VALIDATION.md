# RASPIFRONTMAIL — plan de recette et résultats 1.0.0

Date de préparation : 17 décembre 2026.

**Le 17 décembre 2026, la RC3 a passé l'installation initiale et le diagnostic après redémarrage sur Raspberry Pi 5 ARM64, SSD vierge, sans correctif manuel.** La version 1.0.0 reprend ses sources et son installateur sans modification fonctionnelle. Les essais de bout en bout restent à compléter ; les cases non cochées ci-dessous représentent le protocole à suivre et non des résultats validés.

## 1. Plateformes et suivi

| Plateforme | Architecture | Support prévu | Installation 1.0.0 | Recette fonctionnelle 1.0.0 |
| --- | --- | --- | --- | --- |
| Raspberry Pi 5, 8 Gio, SSD vierge, Debian 13.8 (Trixie) | ARM64 | Cible prioritaire | Validée sur RC3, code fonctionnel identique | À compléter |
| Debian 13 | AMD64 | Cible | À faire | À faire |
| Ubuntu 26.04 | AMD64 | Expérimental | À faire | À faire |

Pour chaque essai, noter la date, le modèle ou le type de machine, la distribution, le noyau, l'architecture, la mémoire, l'identifiant du commit Git, les versions des paquets, le résultat de chaque contrôle et les anomalies. Ne pas publier les identifiants, les secrets, les IP/domaines privés ou les traces contenant des données personnelles.

Les résultats sont propres au commit et à la plateforme testés. Un résultat positif sur ARM64 ne valide pas automatiquement AMD64 ou Ubuntu.

## 2. Contrôles déjà réalisés pour la préparation RC3

- Syntaxe des huit scripts shell : install.sh, verify.sh et modules de installation/.
- Concordance exacte entre les fichiers applicatifs exportés et la liste d'exportation.
- Manifeste SHA256 régénéré, 187 fichiers vérifiés.
- Passerelle RBL : appel en lecture seule sous www-data réussi sur le serveur de développement. Syntaxe PHP de rbl.php et syntaxe de la règle sudoers contrôlées.
- Configuration RBL initiale : JSON version 1, inactive, sans fournisseur ; modèle contrôlé avec la logique métier.
- Exclusion de /etc/frontmail/rbl.json des sources Git.

Les premiers essais de la RC1 ont mis en évidence l'absence de formulaire d'administration RBL. La RC2 a été installée avec succès sur un Raspberry Pi 5 ARM64 à SSD vierge ; l'interface et le diagnostic complet ont fonctionné. Au premier redémarrage, FreshClam permanent a échoué à cause du verrou du journal détenu par le service ponctuel encore activé. Après désactivation du service ponctuel et de son timer, le diagnostic a réussi avant et après redémarrage, sans unité en échec. La RC3 intègre cette correction dans l'installateur. La RC3 a ensuite été clonée et installée sur un nouveau SSD vierge (Debian 13.8 arm64) sans correctif manuel ; le diagnostic initial et celui après redémarrage ont réussi, aucune unité systemd en échec. La concurrence du programme ponctuel FreshClam pendant l'installation APT a été traitée automatiquement par l'installateur. Le reste de la recette fonctionnelle demeure à effectuer.

| Contrôle observé le 17 décembre 2026 | Résultat RC3 ARM64 |
| --- | --- |
| Précontrôle et intégrité des sources | Réussi |
| Installation complète sur SSD vierge | Réussi |
| Diagnostic initial, y compris HTTPS local et collecte SQL | Réussi |
| Redémarrage et nouveau diagnostic | Réussi |
| FreshClam permanent activé, unités ponctuelles désactivées | Réussi |
| Unités systemd en échec après redémarrage | Aucune |
| Livraisons SMTP, EICAR, GTUBE, restauration et recette HTTP exhaustive | Non attestés sur cette installation |

## 3. Préparation de la machine de recette

- [ ] Machine dédiée, système 64 bits minimal, SSD ou disque virtuel vierge ; aucun serveur de production concerné.
- [ ] Copie restaurable du système de base ; VM arrêtée pour la copie du disque virtuel.
- [ ] Réseau, DNS, dépôts APT et accès au CDN ClamAV opérationnels.
- [ ] Serveur SMTP aval et domaine de test distincts de la production ; pas de modification des enregistrements MX publics.
- [ ] Accès HTTPS au dépôt public GitHub.

Sur le système vierge :

```bash
cat /etc/os-release
dpkg --print-architecture
uname -r
free -h
df -h / /var /usr
ps -p 1 -o comm=
```

Le détecteur accepte exactement debian:13:amd64, debian:13:arm64 et ubuntu:26.04:amd64. Si le système Raspberry Pi est identifié autrement, noter le résultat et interrompre l'essai ; ne pas modifier artificiellement /etc/os-release.

Récupérer le tag de version après sa publication :

```bash
sudo apt update
sudo apt install git python3 sudo
git clone https://github.com/GGA91/RASPIFRONTMAIL.git
cd RASPIFRONTMAIL
git checkout v1.0.0
cat VERSION
git rev-parse HEAD
sha256sum --quiet -c installation/sources.sha256
```

La version doit être 1.0.0. Aucun paquet serveur ne doit être installé manuellement en préparation.

## 4. Installation et diagnostic initial

```bash
sudo bash install.sh --check
```

- [ ] Précontrôle accepté sans modification du système.
- [ ] Aucune différence entre les sources et le manifeste.
- [ ] Aucun paquet serveur ou vestige incompatible.
- [ ] Sur une copie de test distincte, vérifier que les situations incompatibles sont refusées sans correction automatique.

Après réussite du précontrôle et seulement sur la machine vierge de recette :

```bash
sudo bash install.sh
```

Noter chaque phase : paquets, comptes, sources, base, messagerie, web, compatibilite-web, activation, rbl, finalisation-antivirus, diagnostic.

- [ ] Installation terminée sans correctif manuel de configuration ni de permissions.
- [ ] Premier téléchargement des signatures et activation des quatre milters.
- [ ] Diagnostic final de l'installateur réussi.
- [ ] Aucun secret dans le journal d'installation ou dans Git.
- [ ] SMTP initialement limité à la boucle locale ; relais sortant non configuré, aucun compte RecupMail, RBL désactivées.
- [ ] Une nouvelle installation sur un système marqué terminé est refusée.

```bash
sudo bash verify.sh
sudo systemctl --failed --no-pager
sudo ss -lntp
sudo systemctl list-timers --all
```

La commande verify.sh doit réussir ; les éventuels services échoués doivent être expliqués. Le port 25 doit initialement écouter seulement en boucle locale et le port 2525 rester local même après mise en service SMTP.

En cas d'erreur, conserver la phase, le code et les journaux anonymisés. Corriger la cause dans le dépôt et recommencer sur une copie vierge pour la recette principale. Les tests de --resume sont séparés ; ne pas effacer les marqueurs à la main.

## 5. Administration Web

- [ ] Accès HTTPS depuis le réseau d'administration autorisé ; vérification préalable de l'empreinte du certificat initial.
- [ ] Redirection HTTP vers HTTPS ; refus depuis un réseau non autorisé.
- [ ] Connexion initiale, changement du mot de passe, suppression du fichier admin-initial.txt après changement réussi.
- [ ] Navigation dans toutes les pages et consultation des états de service.
- [ ] Français et anglais : menus, tableaux, erreurs, confirmations, dates et nombres ; conservation de la préférence linguistique.
- [ ] Création d'un administrateur et d'un utilisateur de consultation ; contrôle des droits des deux rôles et refus des opérations non autorisées.
- [ ] Déconnexion, expiration/invalidation de session, changement du mot de passe et réinitialisation avec SMTP de test si configuré.
- [ ] Modifications via les véritables requêtes HTTP, pas seulement via CLI ; vérifier l'absence de nouveaux refus Apache/AppArmor sur Ubuntu.

## 6. Messagerie, filtrage et routage

Utiliser exclusivement des messages et comptes de laboratoire, avec des destinataires de test explicitement autorisés. EICAR et GTUBE sont les fichiers/chaînes de test standard inoffensifs pour les contrôles antivirus et antispam, pas des logiciels malveillants réels.

| Contrôle | Résultat attendu | Résultat 1.0.0 |
| --- | --- | --- |
| SMTP 25, message légitime local | Transmission au SMTP aval de test | À faire |
| SMTP 25, EICAR | Rejet antivirus | À faire |
| SMTP 25, GTUBE | Rejet antispam | À faire |
| SMTP 2525, EICAR et GTUBE | Mise en attente HOLD selon le filtre correspondant | À faire |
| File d'attente et quarantaine | Visibilité, actions autorisées, suppression des seuls messages de test | À faire |
| Paramètres antispam | Application, vérification, retour aux valeurs initiales | À faire |
| Bayes et listes blanche/noire | Apprentissage et opérations via le Web | À faire |
| Paramètres et sauvegardes antivirus | Modification, sauvegarde et restauration sur la machine de test | À faire |
| Domaines, destinataires et plusieurs serveurs SMTP | Ajout, modification, suppression ; tables Postfix conformes | À faire |
| Récupération du routage | Sans transaction et après interruption contrôlée sur une copie de laboratoire | À faire |

Lorsque les tests locaux sont réussis, effectuer la mise en service volontaire du port 25 sur le réseau de laboratoire conformément à INSTALLATION.md. Ne pas exposer l'administration publiquement. Tester depuis un client distinct et non approuvé comme relais :

- [ ] Destinataire autorisé : transmission au bon SMTP aval, sans boucle.
- [ ] Domaine non autorisé, destinataire inconnu et tentative de relais tiers : refus.
- [ ] Service 2525 toujours limité à localhost.
- [ ] Journaux et tableau de bord cohérents avec les messages transmis, rejetés et mis en attente.

## 7. RBL / DNSBL

### État initial

```bash
sudo /usr/local/sbin/frontmail-gestion-rbl etat
sudo /usr/local/sbin/frontmail-gestion-rbl verifier
systemctl is-enabled frontmail-etat-rbl.timer
systemctl is-active frontmail-etat-rbl.timer
systemctl list-timers frontmail-etat-rbl.timer --all
sudo postconf -h smtpd_client_restrictions
sudo stat -c '%U:%G %a' /etc/frontmail/rbl.json
```

- [ ] Moteur initialisé, configuration conforme, aucune transaction en attente.
- [ ] Configuration initiale inactive, liste de fournisseurs vide.
- [ ] Fichier de configuration root:root, mode 600 ; aucun secret dans l'état publié.
- [ ] Restriction client globale initialement vide ; ne pas ajouter de règle RBL au service RecupMail.
- [ ] Timer activé et actif ; après deux cycles, état publié récent et lisible par l'interface Web.
- [ ] La page Postfix affiche un état cohérent en français et anglais, sans erreur PHP.
- [ ] Le lien vers rbl.php fonctionne ; l'interface d'administration des fournisseurs est disponible dans les deux langues.
- [ ] Le contrôle de la passerelle Web RBL dans verify.sh réussit, sans mutation.
- [ ] Un utilisateur de consultation ne peut pas modifier la configuration ; appels non authentifiés et requêtes de modification sans jeton CSRF valide refusés.
- [ ] Avec un administrateur, ajouter, modifier puis supprimer un fournisseur de test depuis le Web ; contrôler le JSON, la conformité Postfix, les journaux et la publication de l'état.
- [ ] Tester deux formulaires ouverts en parallèle : une requête devenue obsolète doit être refusée sans écraser la configuration courante.
- [ ] Tester une saisie invalide et vérifier le maintien de la configuration appliquée.

### Essais avec un fournisseur de laboratoire

Configurer un fournisseur dont les conditions et le résolveur sont compatibles, ou une zone DNS de test reproduisant les réponses attendues. Respecter les adresses de test loopback et les codes documentés par ce fournisseur. Ne pas supposer que les listes publiques sont gratuites ou utilisables depuis n'importe quel résolveur.

```bash
sudo /usr/local/sbin/frontmail-gestion-rbl tester
sudo /usr/local/sbin/frontmail-gestion-rbl simuler
sudo /usr/local/sbin/frontmail-gestion-rbl verifier
```

Les commandes tester et simuler avec fournisseur ne s'exécutent utilement qu'après configuration d'un fournisseur actif. Une simulation peut signaler une différence avant application ; ce n'est pas une preuve d'échec du moteur.

- [ ] Test DNS positif attendu et test négatif NXDOMAIN ; erreurs DNS et codes fournisseur inattendus distingués d'une inscription.
- [ ] Mode observation : présence de warn_if_reject pour la règle ; journalisation de la décision sans rejet au seul titre de la RBL.
- [ ] Mode protection : rejet contrôlé d'un client de test répertorié dont l'IP n'est pas dans mynetworks ; livraison d'un client légitime.
- [ ] Les règles concernent uniquement smtp/inet ; RecupMail sur 2525 reste indépendant.
- [ ] Configuration invalide ou test fournisseur non conforme : application refusée, configuration opérationnelle conservée.
- [ ] Sauvegarde/restauration, désactivation globale et récupération d'une transaction interrompue sur une copie isolée.
- [ ] Publication cohérente après modification et après redémarrage.
- [ ] Fin des essais : désactivation ou restauration du réglage initial, suppression des secrets éventuels de test.

Ne pas tester le blocage en falsifiant l'adresse d'une machine tierce ; utiliser un client contrôlé sur le réseau de laboratoire et une zone DNS de test. L'interrogation DNS seule ne démontre pas qu'un message SMTP sera effectivement rejeté.

## 8. RecupMail, SMTP sortant et supervision

- [ ] Compte POP3 ou IMAP externe de test : relève, analyse et transmission au serveur aval.
- [ ] Milter RecupMail et watchdog : contrôle de l'état et reprise après défaillance simulée du service.
- [ ] SMTP sortant authentifié de test : TLS, envoi légitime, diagnostic et gestion des identifiants.
- [ ] Supprimer les comptes et secrets de laboratoire après validation.
- [ ] Collecteurs SQL, supervision des ressources, historique, file d'attente et événements antivirus/antispam.
- [ ] Temporisations, rétention des journaux et sauvegardes ; vérification des événements après rotation.
- [ ] Superviseur autonome par courriel : configuration volontaire et test séparé ; il n'est pas activé par l'installateur.
- [ ] Sur AMD64, absence de capteur de température correctement traitée ; sur Pi 5, mesure cohérente si le capteur est accessible.

## 9. Redémarrage, reprise et portabilité

- [ ] Redémarrage complet, puis verify.sh et état des services/timers.
- [ ] FreshClam permanent actif et enabled ; service ponctuel et timer absents ou désactivés (ou masqués), et inactifs.
- [ ] Journal FreshClam depuis le boot : aucune erreur de verrouillage ; signatures disponibles et à jour.
- [ ] Sur une copie de laboratoire distincte, vérifier que le diagnostic refuse un service FreshClam ponctuel activé au démarrage même si le timer est désactivé.
- [ ] Routage, configuration RBL et états conservés ; publication de l'état RBL réactualisée.
- [ ] Accès Web, collecte SQL et nouvel échange SMTP de test après redémarrage.
- [ ] Sur une copie sacrifiable, interrompre de manière contrôlée une installation incomplète (par exemple pendant la disponibilité des signatures), diagnostiquer et utiliser install.sh --resume.
- [ ] Contrôler que la reprise ne réécrit pas les données d'une installation terminée et qu'elle refuse cette dernière.
- [ ] Rejouer la recette sur AMD64 Debian et Ubuntu ; sur Ubuntu vérifier particulièrement les écritures HTTP réelles et le cloisonnement Apache.

```bash
sudo bash verify.sh
sudo systemctl --failed --no-pager
sudo systemctl list-timers --all
```

## 10. Fiche de résultat

À compléter pour chaque plateforme (ne jamais inclure les secrets).

| Champ | Valeur |
| --- | --- |
| Date / opérateur | |
| Plateforme, distribution, noyau, architecture | |
| Commit et VERSION | |
| Précontrôle | |
| Installation complète sans intervention | |
| Diagnostic initial et après reboot | |
| Administration Web et langues | |
| SMTP, filtrage, routage et quarantaine | |
| RBL observation/protection/restauration | |
| RecupMail, SMTP sortant, supervision | |
| Reprise / anomalies | |
| Décision : accepté, refusé, à retester | |

Une case non testée n'est pas un succès. Toute anomalie bloquante donne lieu à une correction, un nouveau candidat si nécessaire et un nouvel essai. La décision de publier la 1.0.0 repose sur la réussite du socle d’installation ARM64 ; elle ne dispense pas de terminer la recette fonctionnelle ni de valider chaque plateforme pour l'usage prévu.

