-- ---------------------------------------------------------------------------
-- Membership database — initial schema.
--
-- {PREFIX} is substituted with the configured table_prefix by
-- bin/install_schema.php.  Do not run this file directly through the mysql
-- client; the placeholders would be taken literally.
--
-- Portability: the target host's MySQL flavour is not known in advance
-- (development here is MariaDB 10.11, the live host may be either), so this
-- file sticks to constructs both accept.  In particular TEXT columns carry no
-- DEFAULT clause, because MySQL rejects defaults on TEXT.
-- ---------------------------------------------------------------------------


-- ---------------------------------------------------------------------------
-- member — one row per person or institution.
--
-- Contact details are deliberately NOT here; see the contact table.  The login
-- columns are here because a login belongs to a person, and are all nullable:
-- most members never have one.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}member` (
  `Member_ID`              int unsigned NOT NULL AUTO_INCREMENT,

  `Given_Name`             varchar(100) NOT NULL DEFAULT '',
  `Family_Name`            varchar(100) NOT NULL DEFAULT '',
  `Organisation`           varchar(200) DEFAULT NULL,   -- institutional members
  `Date_Joined`            date DEFAULT NULL,
  `Date_Left`              date DEFAULT NULL,           -- NULL = current member
  `Notes`                  text,

  -- Login credentials.  Both NULL for an ordinary member.  A login only works
  -- if the member also belongs to a group with Grants_Login set.
  `Username`               varchar(60) DEFAULT NULL,
  `Password_Hash`          varchar(255) DEFAULT NULL,
  `Blocked`                tinyint(1) NOT NULL DEFAULT 0,
  `Failed_Logins`          int unsigned NOT NULL DEFAULT 0,
  `Date_Last_Failed_Login` datetime DEFAULT NULL,
  `Date_Last_Login`        datetime DEFAULT NULL,

  `Creation_Date`          datetime DEFAULT NULL,
  `Modification_Date`      datetime DEFAULT NULL,
  `Created_By`             int unsigned DEFAULT NULL,
  `Modified_By`            int unsigned DEFAULT NULL,
  `Created_IP`             varchar(45) DEFAULT NULL,
  `Modified_IP`            varchar(45) DEFAULT NULL,

  PRIMARY KEY (`Member_ID`),
  UNIQUE KEY `Username` (`Username`),
  KEY `Name` (`Family_Name`, `Given_Name`),
  KEY `Date_Left` (`Date_Left`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- contact_type — the kinds of contact detail a member can have.
--
-- Kind groups the types for bulk work: every type with Kind='email' feeds a
-- mailing list, every type with Kind='address' feeds mailing labels.  New
-- types can therefore be added without touching code.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}contact_type` (
  `Contact_Type_ID` int unsigned NOT NULL AUTO_INCREMENT,
  `Description`     varchar(100) NOT NULL,
  `Kind`            varchar(20) NOT NULL DEFAULT 'other',  -- email|phone|address|url|handle|other
  `Multiline`       tinyint(1) NOT NULL DEFAULT 0,          -- show a textarea, not an input
  `Sort_Order`      int NOT NULL DEFAULT 0,
  PRIMARY KEY (`Contact_Type_ID`),
  UNIQUE KEY `Description` (`Description`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- contact — one row per contact detail, following the person_contact pattern
-- in the home management system.  A member may have any number of any type:
-- two mobile numbers and three email addresses are all representable.
--
-- Contact is varchar rather than TEXT so it can be indexed for searching;
-- 500 characters is ample for a multi-line postal address.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}contact` (
  `Contact_ID`      int unsigned NOT NULL AUTO_INCREMENT,
  `Member_ID`       int unsigned NOT NULL,
  `Contact_Type_ID` int unsigned NOT NULL,
  `Contact`         varchar(500) NOT NULL DEFAULT '',
  `Preferred`       tinyint(1) NOT NULL DEFAULT 0,   -- use this one for mailings
  `Sort_Order`      int NOT NULL DEFAULT 0,

  `Creation_Date`     datetime DEFAULT NULL,
  `Modification_Date` datetime DEFAULT NULL,
  `Created_By`        int unsigned DEFAULT NULL,
  `Modified_By`       int unsigned DEFAULT NULL,
  `Created_IP`        varchar(45) DEFAULT NULL,
  `Modified_IP`       varchar(45) DEFAULT NULL,

  PRIMARY KEY (`Contact_ID`),
  KEY `Member_ID` (`Member_ID`),
  KEY `Contact_Type_ID` (`Contact_Type_ID`),
  KEY `Contact` (`Contact`(100)),
  CONSTRAINT `{PREFIX}contact_member` FOREIGN KEY (`Member_ID`)
      REFERENCES `{PREFIX}member` (`Member_ID`) ON DELETE CASCADE,
  CONSTRAINT `{PREFIX}contact_type` FOREIGN KEY (`Contact_Type_ID`)
      REFERENCES `{PREFIX}contact_type` (`Contact_Type_ID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- group — the groups a member can belong to, used for mailing lists and for
-- deciding who may log in.
--
-- Grants_Login is a column rather than a hard-coded check for the name
-- 'Administrator', so that giving the Secretary a login later is a data change
-- and not a code change.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}group` (
  `Group_ID`     int unsigned NOT NULL AUTO_INCREMENT,
  `Name`         varchar(60) NOT NULL,
  `Description`  varchar(255) DEFAULT NULL,
  `Grants_Login` tinyint(1) NOT NULL DEFAULT 0,
  `Sort_Order`   int NOT NULL DEFAULT 0,
  PRIMARY KEY (`Group_ID`),
  UNIQUE KEY `Name` (`Name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- member_group — which members are in which groups.  Many-to-many.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}member_group` (
  `Member_ID`     int unsigned NOT NULL,
  `Group_ID`      int unsigned NOT NULL,
  `Creation_Date` datetime DEFAULT NULL,
  `Created_By`    int unsigned DEFAULT NULL,
  `Created_IP`    varchar(45) DEFAULT NULL,
  PRIMARY KEY (`Member_ID`, `Group_ID`),
  KEY `Group_ID` (`Group_ID`),
  CONSTRAINT `{PREFIX}mg_member` FOREIGN KEY (`Member_ID`)
      REFERENCES `{PREFIX}member` (`Member_ID`) ON DELETE CASCADE,
  CONSTRAINT `{PREFIX}mg_group` FOREIGN KEY (`Group_ID`)
      REFERENCES `{PREFIX}group` (`Group_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- session — one row per browser that has logged in, so an administrator can
-- stay logged in on several machines and revoke any one of them.
--
-- The cookie holds "Selector:verifier".  Selector is the indexed lookup key;
-- only the SHA-256 of the verifier is stored, so a copy of this table cannot
-- be replayed as a login.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}session` (
  `Session_ID`    int unsigned NOT NULL AUTO_INCREMENT,
  `Member_ID`     int unsigned NOT NULL,
  `Selector`      char(32) NOT NULL,
  `Token_Hash`    char(64) NOT NULL,
  `Creation_Date` datetime NOT NULL,
  `Expires`       datetime NOT NULL,
  `Last_Seen`     datetime DEFAULT NULL,
  `Remote_IP`     varchar(45) DEFAULT NULL,
  `User_Agent`    varchar(255) DEFAULT NULL,
  PRIMARY KEY (`Session_ID`),
  UNIQUE KEY `Selector` (`Selector`),
  KEY `Member_ID` (`Member_ID`),
  KEY `Expires` (`Expires`),
  CONSTRAINT `{PREFIX}session_member` FOREIGN KEY (`Member_ID`)
      REFERENCES `{PREFIX}member` (`Member_ID`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- audit — append-only record of logins and changes.
--
-- Deliberately has no foreign key on Member_ID: the log must outlive the row
-- it refers to, so that deleting a member does not erase the evidence.
-- Username records what was actually typed, which for a failed login may not
-- correspond to any member at all.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}audit` (
  `Audit_ID`   int unsigned NOT NULL AUTO_INCREMENT,
  `Audit_Date` datetime NOT NULL,
  `Member_ID`  int unsigned DEFAULT NULL,
  `Username`   varchar(60) DEFAULT NULL,
  `Event`      varchar(40) NOT NULL,
  `Detail`     text,
  `Remote_IP`  varchar(45) DEFAULT NULL,
  PRIMARY KEY (`Audit_ID`),
  KEY `Audit_Date` (`Audit_Date`),
  KEY `Member_ID` (`Member_ID`),
  KEY `Event` (`Event`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
