-- CitiSense (copy) — December 2026 update: new report categories and
-- community points. Run ONLY on the copied database.
--
-- You normally do NOT need to run this: the admin site adds the same rows
-- and tables by itself the first time an administrator logs in, and the
-- mobile API does it when the app loads categories or the leaderboard
-- (partial/rewards_core.php). It is here for anyone who prefers phpMyAdmin.
--
-- Nothing existing is changed or removed. Categories are only added when no
-- category with that name exists yet. If one of these IDs is already used by
-- another category, skip that line and use the next free CATE### ID instead
-- (the automatic update does this for you).

INSERT INTO categories (categoryID, categoryName)
SELECT 'CATE002', 'Blocked Drainage' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE LOWER(TRIM(categoryName)) = 'blocked drainage')
  AND NOT EXISTS (SELECT 1 FROM categories WHERE categoryID = 'CATE002');

INSERT INTO categories (categoryID, categoryName)
SELECT 'CATE005', 'Flooding' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE LOWER(TRIM(categoryName)) = 'flooding')
  AND NOT EXISTS (SELECT 1 FROM categories WHERE categoryID = 'CATE005');

INSERT INTO categories (categoryID, categoryName)
SELECT 'CATE006', 'Blocked Pathways' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE LOWER(TRIM(categoryName)) = 'blocked pathways')
  AND NOT EXISTS (SELECT 1 FROM categories WHERE categoryID = 'CATE006');

INSERT INTO categories (categoryID, categoryName)
SELECT 'CATE007', 'Damaged Electrical Posts' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE LOWER(TRIM(categoryName)) = 'damaged electrical posts')
  AND NOT EXISTS (SELECT 1 FROM categories WHERE categoryID = 'CATE007');

INSERT INTO categories (categoryID, categoryName)
SELECT 'CATE008', 'Noise Disturbance' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM categories WHERE LOWER(TRIM(categoryName)) = 'noise disturbance')
  AND NOT EXISTS (SELECT 1 FROM categories WHERE categoryID = 'CATE008');

-- Current points of each report (one row per report: never counted twice).
CREATE TABLE IF NOT EXISTS `report_points` (
  `reportID` varchar(50) NOT NULL,
  `userID` varchar(50) NOT NULL,
  `barangayID` varchar(50) NOT NULL,
  `classification` varchar(20) NOT NULL,
  `mainReportID` varchar(50) DEFAULT NULL,
  `points` int(11) NOT NULL DEFAULT 0,
  `updatedAt` datetime NOT NULL,
  PRIMARY KEY (`reportID`),
  KEY `idx_report_points_user` (`userID`),
  KEY `idx_report_points_barangay` (`barangayID`, `userID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- History of every points change (+10, -7, ...), with the reason.
CREATE TABLE IF NOT EXISTS `points_log` (
  `logID` int(11) NOT NULL AUTO_INCREMENT,
  `reportID` varchar(50) NOT NULL,
  `userID` varchar(50) NOT NULL,
  `barangayID` varchar(50) NOT NULL,
  `pointsChange` int(11) NOT NULL,
  `pointsAfter` int(11) NOT NULL,
  `classification` varchar(20) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `changedBy` varchar(50) NOT NULL,
  `createdAt` datetime NOT NULL,
  PRIMARY KEY (`logID`),
  KEY `idx_points_log_user` (`userID`, `createdAt`),
  KEY `idx_points_log_report` (`reportID`),
  KEY `idx_points_log_barangay` (`barangayID`, `createdAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
