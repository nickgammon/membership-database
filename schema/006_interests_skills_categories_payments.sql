-- ---------------------------------------------------------------------------
-- Interests, skills, member categories and payments.
--
-- Modelled on the society's existing Access form (frmMembers), which carries a
-- Member Category dropdown, a Welcome Pack Sent Date, a PAID date, and three
-- sub-lists for Interests, Skills and Groups.
--
-- Interests and skills are many-to-many: a member has zero or more of each,
-- and the society wants to search on them ("everyone interested in stamps").
-- They are two reference tables of the same shape rather than one table with a
-- type column, because they are maintained separately and a skill is not an
-- interest that happens to be flagged.
-- ---------------------------------------------------------------------------


-- ---------------------------------------------------------------------------
-- Member categories.  Single-select: a member is in exactly one, or none.
--
-- Fee is what the category costs now, recorded so the treasurer's screens have
-- something to show; it is not used to calculate anything yet, because how
-- renewals work has not been settled.  Complimentary marks the categories that
-- pay nothing, which is a different thing from a fee that happens to be zero.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}member_category` (
  `Category_ID`     int unsigned NOT NULL AUTO_INCREMENT,
  `Name`            varchar(60) NOT NULL,
  `Description`     varchar(255) DEFAULT NULL,
  `Fee`             decimal(8,2) NOT NULL DEFAULT 0.00,
  `Complimentary`   tinyint(1) NOT NULL DEFAULT 0,
  `Sort_Order`      int NOT NULL DEFAULT 0,
  PRIMARY KEY (`Category_ID`),
  UNIQUE KEY `Name` (`Name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- Interests, and who has them.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}interest` (
  `Interest_ID`  int unsigned NOT NULL AUTO_INCREMENT,
  `Name`         varchar(80) NOT NULL,
  `Description`  varchar(255) DEFAULT NULL,
  `Sort_Order`   int NOT NULL DEFAULT 0,
  PRIMARY KEY (`Interest_ID`),
  UNIQUE KEY `Name` (`Name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{PREFIX}member_interest` (
  `Member_ID`     int unsigned NOT NULL,
  `Interest_ID`   int unsigned NOT NULL,
  `Creation_Date` datetime DEFAULT NULL,
  `Created_By`    int unsigned DEFAULT NULL,
  `Created_IP`    varchar(45) DEFAULT NULL,
  PRIMARY KEY (`Member_ID`, `Interest_ID`),
  KEY `Interest_ID` (`Interest_ID`),
  CONSTRAINT `{PREFIX}mi_member` FOREIGN KEY (`Member_ID`)
      REFERENCES `{PREFIX}member` (`Member_ID`) ON DELETE CASCADE,
  CONSTRAINT `{PREFIX}mi_interest` FOREIGN KEY (`Interest_ID`)
      REFERENCES `{PREFIX}interest` (`Interest_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- Skills, and who has them.  Same shape as interests.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}skill` (
  `Skill_ID`     int unsigned NOT NULL AUTO_INCREMENT,
  `Name`         varchar(80) NOT NULL,
  `Description`  varchar(255) DEFAULT NULL,
  `Sort_Order`   int NOT NULL DEFAULT 0,
  PRIMARY KEY (`Skill_ID`),
  UNIQUE KEY `Name` (`Name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `{PREFIX}member_skill` (
  `Member_ID`     int unsigned NOT NULL,
  `Skill_ID`      int unsigned NOT NULL,
  `Creation_Date` datetime DEFAULT NULL,
  `Created_By`    int unsigned DEFAULT NULL,
  `Created_IP`    varchar(45) DEFAULT NULL,
  PRIMARY KEY (`Member_ID`, `Skill_ID`),
  KEY `Skill_ID` (`Skill_ID`),
  CONSTRAINT `{PREFIX}ms_member` FOREIGN KEY (`Member_ID`)
      REFERENCES `{PREFIX}member` (`Member_ID`) ON DELETE CASCADE,
  CONSTRAINT `{PREFIX}ms_skill` FOREIGN KEY (`Skill_ID`)
      REFERENCES `{PREFIX}skill` (`Skill_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- Payments.  One row per payment received, so the history is kept — the Access
-- system holds only a single PAID date, which loses everything before the last
-- renewal.
--
-- Amount is signed so that a refund or a correction can be recorded as a
-- negative rather than by deleting history.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}payment` (
  `Payment_ID`        int unsigned NOT NULL AUTO_INCREMENT,
  `Member_ID`         int unsigned NOT NULL,
  `Payment_Date`      date NOT NULL,
  `Amount`            decimal(10,2) NOT NULL DEFAULT 0.00,
  `Method`            varchar(40) DEFAULT NULL,
  `Reference`         varchar(100) DEFAULT NULL,
  `Period_To`         date DEFAULT NULL,
  `Notes`             varchar(255) DEFAULT NULL,
  `Creation_Date`     datetime DEFAULT NULL,
  `Modification_Date` datetime DEFAULT NULL,
  `Created_By`        int unsigned DEFAULT NULL,
  `Modified_By`       int unsigned DEFAULT NULL,
  `Created_IP`        varchar(45) DEFAULT NULL,
  `Modified_IP`       varchar(45) DEFAULT NULL,
  PRIMARY KEY (`Payment_ID`),
  KEY `Member_ID` (`Member_ID`),
  KEY `Payment_Date` (`Payment_Date`),
  CONSTRAINT `{PREFIX}payment_member` FOREIGN KEY (`Member_ID`)
      REFERENCES `{PREFIX}member` (`Member_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- New columns on the member row, all from the Access form.
--
-- Paid_Until is their PAID field: the date membership runs to.  It is kept as
-- a plain column rather than derived from the payments, because the society
-- has not said how a payment maps to a period, and a register must be able to
-- answer "is this member financial" from imported data that has no payment
-- history at all.
-- ---------------------------------------------------------------------------
ALTER TABLE `{PREFIX}member`
    ADD COLUMN `Category_ID` int unsigned DEFAULT NULL AFTER `Organisation`;

ALTER TABLE `{PREFIX}member`
    ADD COLUMN `Paid_Until` date DEFAULT NULL AFTER `Date_Joined`;

ALTER TABLE `{PREFIX}member`
    ADD COLUMN `Welcome_Pack_Sent` date DEFAULT NULL AFTER `Paid_Until`;

ALTER TABLE `{PREFIX}member`
    ADD KEY `Category_ID` (`Category_ID`);

ALTER TABLE `{PREFIX}member`
    ADD CONSTRAINT `{PREFIX}member_category_fk` FOREIGN KEY (`Category_ID`)
        REFERENCES `{PREFIX}member_category` (`Category_ID`) ON DELETE SET NULL;
