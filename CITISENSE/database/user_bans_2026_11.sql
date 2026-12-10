-- ---------------------------------------------------------------------------
-- CitiSense — banned residents (Nov 2026)
--
-- The admin site creates all of this by itself the first time an administrator
-- opens a page after logging in. Run this file yourself only if Database Check
-- (admin/db_check.php) says the table or the triggers could not be created
-- (e.g. the website's database user has no CREATE / TRIGGER permission).
-- phpMyAdmin: SQL tab. MySQL Workbench: run the whole script. Safe to run again.
--
-- user_bans: one row per ban, active while liftedAt IS NULL. Nothing else is
-- changed: residents, reports, messages and comments are kept as they are.
-- The triggers refuse new reports, messages, comments and feedback from a
-- banned resident, with the message below (SQLSTATE 45000).
-- ---------------------------------------------------------------------------

CREATE TABLE IF NOT EXISTS `user_bans` (
  `banID` int(11) NOT NULL AUTO_INCREMENT,
  `userID` varchar(50) NOT NULL,
  `barangayID` varchar(50) NOT NULL,
  `reason` text DEFAULT NULL,
  `bannedBy` varchar(50) NOT NULL,
  `bannedAt` datetime NOT NULL,
  `liftedBy` varchar(50) DEFAULT NULL,
  `liftedAt` datetime DEFAULT NULL,
  PRIMARY KEY (`banID`),
  KEY `idx_user_bans_user` (`userID`, `liftedAt`),
  KEY `idx_user_bans_barangay` (`barangayID`, `liftedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Triggers (a table that does not exist in your database can be skipped).
DELIMITER $$

DROP TRIGGER IF EXISTS `cs_ban_guard_reports`$$
CREATE TRIGGER `cs_ban_guard_reports` BEFORE INSERT ON `reports` FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM `user_bans` b WHERE b.`userID` = CONVERT(NEW.`userID` USING utf8mb4) COLLATE utf8mb4_unicode_ci AND b.`liftedAt` IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Your CitiSense account has been banned by the barangay. Please contact your barangay office.'; END IF; END$$

DROP TRIGGER IF EXISTS `cs_ban_guard_report_messages`$$
CREATE TRIGGER `cs_ban_guard_report_messages` BEFORE INSERT ON `report_messages` FOR EACH ROW BEGIN IF NEW.`senderType` = 'resident' AND EXISTS (SELECT 1 FROM `user_bans` b WHERE b.`userID` = CONVERT(NEW.`senderID` USING utf8mb4) COLLATE utf8mb4_unicode_ci AND b.`liftedAt` IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Your CitiSense account has been banned by the barangay. Please contact your barangay office.'; END IF; END$$

DROP TRIGGER IF EXISTS `cs_ban_guard_resident_messages`$$
CREATE TRIGGER `cs_ban_guard_resident_messages` BEFORE INSERT ON `resident_messages` FOR EACH ROW BEGIN IF NEW.`senderType` = 'resident' AND EXISTS (SELECT 1 FROM `user_bans` b WHERE b.`userID` = CONVERT(NEW.`senderID` USING utf8mb4) COLLATE utf8mb4_unicode_ci AND b.`liftedAt` IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Your CitiSense account has been banned by the barangay. Please contact your barangay office.'; END IF; END$$

DROP TRIGGER IF EXISTS `cs_ban_guard_announcement_comments`$$
CREATE TRIGGER `cs_ban_guard_announcement_comments` BEFORE INSERT ON `announcement_comments` FOR EACH ROW BEGIN IF NEW.`senderType` = 'resident' AND EXISTS (SELECT 1 FROM `user_bans` b WHERE b.`userID` = CONVERT(NEW.`senderID` USING utf8mb4) COLLATE utf8mb4_unicode_ci AND b.`liftedAt` IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Your CitiSense account has been banned by the barangay. Please contact your barangay office.'; END IF; END$$

DROP TRIGGER IF EXISTS `cs_ban_guard_report_feedback`$$
CREATE TRIGGER `cs_ban_guard_report_feedback` BEFORE INSERT ON `report_feedback` FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM `user_bans` b WHERE b.`userID` = CONVERT(NEW.`userID` USING utf8mb4) COLLATE utf8mb4_unicode_ci AND b.`liftedAt` IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Your CitiSense account has been banned by the barangay. Please contact your barangay office.'; END IF; END$$

DROP TRIGGER IF EXISTS `cs_ban_guard_report_feedback_update`$$
CREATE TRIGGER `cs_ban_guard_report_feedback_update` BEFORE UPDATE ON `report_feedback` FOR EACH ROW BEGIN IF EXISTS (SELECT 1 FROM `user_bans` b WHERE b.`userID` = CONVERT(NEW.`userID` USING utf8mb4) COLLATE utf8mb4_unicode_ci AND b.`liftedAt` IS NULL) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Your CitiSense account has been banned by the barangay. Please contact your barangay office.'; END IF; END$$

DELIMITER ;
