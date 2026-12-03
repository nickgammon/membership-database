-- ---------------------------------------------------------------------------
-- Row-level change history: who changed what, when, and what it was before.
--
-- This is the second of two logs and they answer different questions.
-- `{PREFIX}audit` records things people DID — logged in, failed to log in,
-- exported an email list, deleted a member.  This one records what the DATA
-- WAS: one row per inserted, amended or deleted row, with a JSON snapshot
-- either side.  Keep them apart; merging them would mean a table that is
-- half events and half diffs and good for neither.
--
-- Written from PHP, by Database::insert()/update()/delete() through
-- include/ChangeLog.php, rather than by MySQL triggers.  Triggers were the
-- obvious alternative and are what the Heidelberg system uses, but three
-- things ruled them out here:
--
--   - MariaDB does not fire triggers on cascaded foreign keys, and every
--     child table of member is ON DELETE CASCADE.  Deleting a member would
--     have logged the member row and silently lost the address history,
--     which is the case this log is most wanted for.
--   - A trigger cannot see who is logged in.  It would need a session
--     variable set on every connection, and the usual fallback of blaming
--     a default user puts a name against a change that person never made.
--   - They cannot travel in this file.  install_schema.php splits on `;`,
--     which a BEGIN ... END body breaks, and they would need regenerating
--     after every schema change or new columns would quietly stop being
--     recorded.
--
-- The columns are the `db_audit` table from the Heidelberg database, with one
-- addition: `member_id`.  The question being asked is nearly always "what
-- happened to this person" — their address, their phone number, their
-- groups — and that spans six tables whose own ids are no help.  Carrying
-- the member alongside the entity makes that one indexed lookup rather than
-- a scan of the JSON.
--
-- `when` is a reserved word in MySQL: it is always back-quoted.
--
-- There is deliberately NO foreign key on `user_id` or `member_id`.  A
-- cascade would delete the history of exactly the member whose deletion the
-- history is there to explain, and audit rows must outlive their subjects.
-- The page resolves the names with a LEFT JOIN and copes with nulls.
--
-- No DEFAULT on the longtext columns: MySQL rejects defaults on TEXT.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}db_audit` (
  `id`           bigint unsigned NOT NULL AUTO_INCREMENT,
  `when`         timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `user_id`      int unsigned DEFAULT NULL,
  `entity_table` varchar(64) NOT NULL,
  `entity_id`    int unsigned DEFAULT NULL,
  `member_id`    int unsigned DEFAULT NULL,
  `op`           enum('insert','update','delete') NOT NULL,
  `before_json`  longtext,
  `after_json`   longtext,
  PRIMARY KEY (`id`),
  KEY `ix_audit_when`        (`when`),
  KEY `ix_audit_user_when`   (`user_id`, `when`),
  KEY `ix_audit_entity_when` (`entity_table`, `entity_id`, `when`),
  KEY `ix_audit_member_when` (`member_id`, `when`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
