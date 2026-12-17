/*M!999999\- enable the sandbox mode */ 

/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `collecte_etat` (
  `fichier` varchar(255) NOT NULL,
  `device_id` bigint(20) unsigned DEFAULT NULL,
  `inode` bigint(20) unsigned DEFAULT NULL,
  `position_lecture` bigint(20) unsigned DEFAULT 0,
  `taille_fichier` bigint(20) unsigned DEFAULT 0,
  `derniere_collecte` datetime(6) DEFAULT NULL,
  `lignes_traitees` bigint(20) unsigned DEFAULT 0,
  `derniere_erreur` text DEFAULT NULL,
  PRIMARY KEY (`fichier`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `etat_antivirus` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_releve` datetime(6) NOT NULL,
  `version_installee` varchar(30) DEFAULT NULL,
  `version_recommandee` varchar(30) DEFAULT NULL,
  `nombre_signatures` bigint(20) unsigned DEFAULT NULL,
  `version_daily` int(10) unsigned DEFAULT NULL,
  `version_main` int(10) unsigned DEFAULT NULL,
  `version_bytecode` int(10) unsigned DEFAULT NULL,
  `derniere_verification` datetime DEFAULT NULL,
  `dernier_rechargement` datetime DEFAULT NULL,
  `dernier_autocontrole` datetime DEFAULT NULL,
  `signatures_a_jour` tinyint(1) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_date` (`date_releve`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `etat_bayes` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_releve` datetime(6) NOT NULL,
  `version_bayes` int(10) unsigned DEFAULT NULL,
  `nb_spams` int(10) unsigned DEFAULT NULL,
  `nb_hams` int(10) unsigned DEFAULT NULL,
  `nb_tokens` bigint(20) unsigned DEFAULT NULL,
  `minimum_spams` int(10) unsigned DEFAULT NULL,
  `minimum_hams` int(10) unsigned DEFAULT NULL,
  `collecte_ok` tinyint(1) NOT NULL DEFAULT 0,
  `erreur` text DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_bayes_date` (`date_releve`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `etat_services` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_releve` datetime(6) NOT NULL,
  `service` varchar(100) NOT NULL,
  `etat` varchar(30) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_service_date` (`service`,`date_releve`),
  KEY `idx_date` (`date_releve`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `etat_systeme` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_releve` datetime(6) NOT NULL,
  `uptime_secondes` bigint(20) unsigned DEFAULT NULL,
  `temperature_cpu` decimal(5,2) DEFAULT NULL,
  `cpu_utilisation` decimal(5,2) DEFAULT NULL,
  `load_1` decimal(10,3) DEFAULT NULL,
  `load_5` decimal(10,3) DEFAULT NULL,
  `load_15` decimal(10,3) DEFAULT NULL,
  `ram_totale` bigint(20) unsigned DEFAULT NULL,
  `ram_disponible` bigint(20) unsigned DEFAULT NULL,
  `swap_total` bigint(20) unsigned DEFAULT NULL,
  `swap_utilise` bigint(20) unsigned DEFAULT NULL,
  `disque_total` bigint(20) unsigned DEFAULT NULL,
  `disque_utilise` bigint(20) unsigned DEFAULT NULL,
  `disque_disponible` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_date` (`date_releve`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `evenements_smtp` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_evenement` datetime(6) NOT NULL,
  `type_evenement` varchar(50) NOT NULL,
  `processus` varchar(50) DEFAULT NULL,
  `pid` int(10) unsigned DEFAULT NULL,
  `adresse_ip` varchar(45) DEFAULT NULL,
  `nom_hote` varchar(255) DEFAULT NULL,
  `queue_id` varchar(40) DEFAULT NULL,
  `expediteur` varchar(320) DEFAULT NULL,
  `destinataire` varchar(320) DEFAULT NULL,
  `domaine_destinataire` varchar(255) DEFAULT NULL,
  `serveur_relais` varchar(255) DEFAULT NULL,
  `code_smtp` smallint(5) unsigned DEFAULT NULL,
  `code_dsn` varchar(20) DEFAULT NULL,
  `delai` decimal(12,3) DEFAULT NULL,
  `version_tls` varchar(20) DEFAULT NULL,
  `message_log` text DEFAULT NULL,
  `empreinte` binary(32) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_empreinte` (`empreinte`),
  KEY `idx_date` (`date_evenement`),
  KEY `idx_type_date` (`type_evenement`,`date_evenement`),
  KEY `idx_ip` (`adresse_ip`),
  KEY `idx_queue` (`queue_id`),
  KEY `idx_domaine` (`domaine_destinataire`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `evenements_spam` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_evenement` datetime(6) NOT NULL,
  `pid` int(10) unsigned DEFAULT NULL,
  `est_spam` tinyint(1) NOT NULL,
  `est_test` tinyint(1) DEFAULT NULL,
  `score` decimal(10,3) DEFAULT NULL,
  `seuil` decimal(10,3) DEFAULT NULL,
  `temps_analyse` decimal(10,3) DEFAULT NULL,
  `taille_message` bigint(20) unsigned DEFAULT NULL,
  `utilisateur` varchar(255) DEFAULT NULL,
  `message_id` varchar(998) DEFAULT NULL,
  `regles` text DEFAULT NULL,
  `message_log` text DEFAULT NULL,
  `empreinte` binary(32) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_empreinte` (`empreinte`),
  KEY `idx_date` (`date_evenement`),
  KEY `idx_spam_date` (`est_spam`,`date_evenement`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `evenements_virus` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_evenement` datetime(6) NOT NULL,
  `source` varchar(50) NOT NULL,
  `type_evenement` varchar(50) NOT NULL,
  `nom_virus` varchar(255) DEFAULT NULL,
  `est_test` tinyint(1) DEFAULT NULL,
  `expediteur` varchar(320) DEFAULT NULL,
  `destinataire` varchar(320) DEFAULT NULL,
  `message_log` text DEFAULT NULL,
  `empreinte` binary(32) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_empreinte` (`empreinte`),
  KEY `idx_date` (`date_evenement`),
  KEY `idx_type_date` (`type_evenement`,`date_evenement`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `file_attente` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `date_releve` datetime(6) NOT NULL,
  `messages_total` int(10) unsigned DEFAULT NULL,
  `messages_actifs` int(10) unsigned DEFAULT NULL,
  `messages_differes` int(10) unsigned DEFAULT NULL,
  `messages_hold` int(10) unsigned DEFAULT NULL,
  `messages_incoming` int(10) unsigned DEFAULT NULL,
  `taille_totale` bigint(20) unsigned DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_date` (`date_releve`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `journal_connexions` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int(10) unsigned DEFAULT NULL,
  `email` varchar(255) NOT NULL,
  `adresse_ip` varchar(45) NOT NULL,
  `navigateur` varchar(512) DEFAULT NULL,
  `evenement` enum('connexion','echec','blocage','deconnexion','expiration','demande_reset','blocage_reset','echec_reset','reinitialisation') NOT NULL,
  `date_evenement` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_date` (`date_evenement`),
  KEY `idx_utilisateur` (`utilisateur_id`),
  KEY `idx_ip` (`adresse_ip`),
  KEY `idx_reset_ip` (`evenement`,`adresse_ip`,`date_evenement`),
  KEY `idx_reset_email` (`evenement`,`email`,`date_evenement`),
  CONSTRAINT `fk_journal_utilisateur` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateurs` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `reinitialisation_mdp` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `utilisateur_id` int(10) unsigned NOT NULL,
  `token_hash` char(64) NOT NULL,
  `adresse_ip` varchar(45) NOT NULL,
  `date_creation` datetime NOT NULL,
  `date_expiration` datetime NOT NULL,
  `date_utilisation` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `token_hash` (`token_hash`),
  KEY `idx_utilisateur` (`utilisateur_id`),
  KEY `idx_expiration` (`date_expiration`),
  CONSTRAINT `fk_reset_utilisateur` FOREIGN KEY (`utilisateur_id`) REFERENCES `utilisateurs` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tentatives_connexion` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `adresse_ip` varchar(45) NOT NULL,
  `date_tentative` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_ip_date` (`adresse_ip`,`date_tentative`),
  KEY `idx_email_date` (`email`,`date_tentative`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `utilisateurs` (
  `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(255) NOT NULL,
  `mot_de_passe` varchar(255) NOT NULL,
  `nom` varchar(100) NOT NULL,
  `role` enum('administrateur','consultation') NOT NULL DEFAULT 'consultation',
  `langue` varchar(10) DEFAULT NULL,
  `actif` tinyint(1) NOT NULL DEFAULT 1,
  `version_session` int(10) unsigned NOT NULL DEFAULT 1,
  `date_creation` datetime NOT NULL DEFAULT current_timestamp(),
  `derniere_connexion` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

