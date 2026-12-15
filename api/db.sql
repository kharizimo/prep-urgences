-- ===============================================================
-- PREP-URGENCES — SCHÉMA COMPLET DE LA BASE DE DONNÉES (db.sql)
-- ===============================================================
-- Description :
--   Définition complète des 17 tables nécessaires au fonctionnement
--   de l'API et à la synchronisation avec le front-end (IndexedDB).
--   Encodage : utf8mb4 / utf8mb4_unicode_ci (InnoDB).
--   Horodatages : UTC (+00:00).
-- ===============================================================

SET NAMES utf8mb4;
SET TIME_ZONE = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------------------------------------------
-- 1. AUTHENTIFICATION, SESSIONS ET MOTS DE PASSE
-- ---------------------------------------------------------------

DROP TABLE IF EXISTS `auth_users`;
CREATE TABLE `auth_users` (
  `id` varchar(64) NOT NULL,
  `nom` varchar(150) NOT NULL,
  `email` varchar(190) NOT NULL,
  `pwd` varchar(255) NOT NULL,
  `province` varchar(150) DEFAULT NULL,
  `role` varchar(24) NOT NULL DEFAULT 'Observateur',
  `etat` varchar(16) NOT NULL DEFAULT 'Actif',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `create_at` varchar(32) NOT NULL,
  `update_at` varchar(32) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_auth_users_email` (`email`),
  KEY `idx_auth_users_role` (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `auth_session`;
CREATE TABLE `auth_session` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `user_id` varchar(64) NOT NULL,
  `token_hash` char(64) NOT NULL,
  `expire_at` datetime NOT NULL,
  `revoked` tinyint(1) NOT NULL DEFAULT 0,
  `ip` varchar(45) DEFAULT NULL,
  `user_agent` varchar(255) DEFAULT NULL,
  `create_at` datetime NOT NULL DEFAULT current_timestamp(),
  `update_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_auth_session_token` (`token_hash`),
  KEY `idx_auth_session_user` (`user_id`),
  KEY `idx_auth_session_expire` (`expire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `auth_attempt`;
CREATE TABLE `auth_attempt` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `ip` varchar(45) DEFAULT NULL,
  `success` tinyint(1) NOT NULL DEFAULT 0,
  `create_at` datetime NOT NULL DEFAULT current_timestamp(),
  `update_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_auth_attempt_email` (`email`),
  KEY `idx_auth_attempt_ip` (`ip`),
  KEY `idx_auth_attempt_create` (`create_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `password_otp`;
CREATE TABLE `password_otp` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `code_hash` varchar(64) NOT NULL,
  `expire_at` datetime NOT NULL,
  `attempts` int(11) NOT NULL DEFAULT 0,
  `consumed` tinyint(1) NOT NULL DEFAULT 0,
  `ip` varchar(45) DEFAULT NULL,
  `create_at` datetime NOT NULL DEFAULT current_timestamp(),
  `update_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_otp_email` (`email`),
  KEY `idx_otp_expire` (`expire_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `password_reset`;
CREATE TABLE `password_reset` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `email` varchar(190) NOT NULL,
  `token_hash` varchar(64) NOT NULL,
  `expire_at` datetime NOT NULL,
  `consumed` tinyint(1) NOT NULL DEFAULT 0,
  `create_at` datetime NOT NULL DEFAULT current_timestamp(),
  `update_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_reset_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- 2. HIÉRARCHIE SANITAIRE (provinces, zones, aires, ESS)
-- ---------------------------------------------------------------

DROP TABLE IF EXISTS `provinces`;
CREATE TABLE `provinces` (
  `id` varchar(64) NOT NULL,
  `lib` text DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `zones_sante`;
CREATE TABLE `zones_sante` (
  `id` varchar(64) NOT NULL,
  `lib` text DEFAULT NULL,
  `province_id` varchar(64) DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_zs_province` (`province_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `aires_sante`;
CREATE TABLE `aires_sante` (
  `id` varchar(64) NOT NULL,
  `lib` text DEFAULT NULL,
  `province_id` varchar(64) DEFAULT NULL,
  `zone_sante_id` varchar(64) DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_as_province` (`province_id`),
  KEY `idx_as_zone` (`zone_sante_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `ess`;
CREATE TABLE `ess` (
  `id` varchar(64) NOT NULL,
  `lib` text DEFAULT NULL,
  `nature` varchar(100) DEFAULT NULL,
  `province_id` varchar(64) DEFAULT NULL,
  `zone_sante_id` varchar(64) DEFAULT NULL,
  `aire_sante_id` varchar(64) DEFAULT NULL,
  `province` varchar(100) DEFAULT NULL,
  `zone_sante` varchar(150) DEFAULT NULL,
  `aire_sante` varchar(150) DEFAULT NULL,
  `ess` text DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_ess_province` (`province_id`),
  KEY `idx_ess_zone` (`zone_sante_id`),
  KEY `idx_ess_aire` (`aire_sante_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- 3. RÉFÉRENTIEL D'ÉVALUATION (menaces, piliers, exigences, questions)
-- ---------------------------------------------------------------

DROP TABLE IF EXISTS `menaces`;
CREATE TABLE `menaces` (
  `id` varchar(64) NOT NULL,
  `lib` text DEFAULT NULL,
  `groupe` varchar(100) DEFAULT NULL,
  `axe` varchar(32) DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_menaces_axe` (`axe`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `piliers`;
CREATE TABLE `piliers` (
  `id` varchar(64) NOT NULL,
  `menace_id` varchar(64) DEFAULT NULL,
  `code` varchar(16) DEFAULT NULL,
  `lib` text DEFAULT NULL,
  `niveau` varchar(100) NOT NULL DEFAULT '',
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_piliers_menace` (`menace_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `exigences`;
CREATE TABLE `exigences` (
  `id` varchar(64) NOT NULL,
  `pilier_id` varchar(64) DEFAULT NULL,
  `code` varchar(16) DEFAULT NULL,
  `lib` text DEFAULT NULL,
  `description` text DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_exigences_pilier` (`pilier_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `questions`;
CREATE TABLE `questions` (
  `id` varchar(64) NOT NULL,
  `lib` text DEFAULT NULL,
  `exigence_id` varchar(64) DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_questions_exigence` (`exigence_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------
-- 4. ÉVALUATIONS ET RÉSULTATS
-- ---------------------------------------------------------------

DROP TABLE IF EXISTS `evaluations`;
CREATE TABLE `evaluations` (
  `id` varchar(64) NOT NULL,
  `axe` varchar(32) DEFAULT NULL,
  `menace_id` varchar(64) DEFAULT NULL,
  `menace_lib` text DEFAULT NULL,
  `niveau` varchar(32) DEFAULT NULL,
  `province` varchar(100) DEFAULT NULL,
  `entite` varchar(150) DEFAULT NULL,
  `periode` varchar(16) DEFAULT NULL,
  `participants` text DEFAULT NULL,
  `commentaires` text DEFAULT NULL,
  `score` double NOT NULL DEFAULT 0,
  `etat` varchar(16) DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_eval_etat` (`etat`, `deleted`),
  KEY `idx_eval_province` (`province`),
  KEY `idx_eval_menace` (`menace_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `evaluation_piliers`;
CREATE TABLE `evaluation_piliers` (
  `id` varchar(64) NOT NULL,
  `evaluation_id` varchar(64) DEFAULT NULL,
  `pilier_id` varchar(64) DEFAULT NULL,
  `code` varchar(16) DEFAULT NULL,
  `lib` text DEFAULT NULL,
  `niveau` varchar(100) NOT NULL DEFAULT '',
  `score` double NOT NULL DEFAULT 0,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_ep_evaluation` (`evaluation_id`),
  KEY `idx_ep_pilier` (`pilier_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `evaluation_exigences`;
CREATE TABLE `evaluation_exigences` (
  `id` varchar(64) NOT NULL,
  `evaluation_pilier_id` varchar(64) DEFAULT NULL,
  `exigence_id` varchar(64) DEFAULT NULL,
  `code` varchar(16) DEFAULT NULL,
  `lib` text DEFAULT NULL,
  `statut` varchar(8) DEFAULT NULL,
  `cote` int(11) DEFAULT NULL,
  `argument` text DEFAULT NULL,
  `preuve` text DEFAULT NULL,
  `commentaires` text DEFAULT NULL,
  `lacunes` text DEFAULT NULL,
  `actions` text DEFAULT NULL,
  `responsables` text DEFAULT NULL,
  `delai` varchar(16) DEFAULT NULL,
  `ressources` text DEFAULT NULL,
  `partenaires` text DEFAULT NULL,
  `observation` text DEFAULT NULL,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_ee_pilier` (`evaluation_pilier_id`),
  KEY `idx_ee_exigence` (`exigence_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

DROP TABLE IF EXISTS `evaluation_questions`;
CREATE TABLE `evaluation_questions` (
  `id` varchar(64) NOT NULL,
  `lib` text DEFAULT NULL,
  `exigence_id` varchar(64) DEFAULT NULL,
  `statut` tinyint(1) NOT NULL DEFAULT 0,
  `create_at` varchar(32) DEFAULT NULL,
  `update_at` varchar(32) DEFAULT NULL,
  `sync_status` varchar(24) NOT NULL DEFAULT 'synced',
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_eq_exigence` (`exigence_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
