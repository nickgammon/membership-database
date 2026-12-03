-- ---------------------------------------------------------------------------
-- What a group lets its members do, beyond letting them in at all.
--
-- Grants_Login already decided who may use the system; until now everybody who
-- could log in could do everything.  These three split that up:
--
--   Grants_Viewing         search and list members, print labels, build email
--                          lists, read the summary — look at everything
--   Grants_Editing         change member records, contacts and payments, and
--                          correct the label stationery measurements
--   Grants_Administration  the Setup pages, and handing out access: setting
--                          anybody's password, and putting members into the
--                          groups that grant these very flags
--
-- They are OR'd across the groups a member belongs to, exactly as Grants_Login
-- is, and the higher ones imply the lower ones when the question is asked —
-- see Auth::can().  So a group ticked for editing and nothing else is a
-- working editor rather than a broken account, and nobody has to remember to
-- tick three boxes to mean one thing.
--
-- MIGRATION, and why the columns arrive defaulting to 1.
--
-- Everybody who can log in today can do everything, so that is what they must
-- still be able to do tomorrow: the flags have to arrive already set on the
-- groups that grant access.  Adding them with DEFAULT 1 sets them on every
-- existing row, the UPDATE then clears them on the groups that do not grant
-- login (where they would mean nothing anyway), and the third statement drops
-- the default so a newly added group starts with no powers.
--
-- Done that way round it survives install_schema.php being re-run, which is
-- how later schema files get applied.  The obvious alternative — add with
-- DEFAULT 0 and UPDATE ... WHERE Grants_Login = 1 — does not: re-running it
-- would silently promote a deliberately created login-only group, such as the
-- one member self-service would need, to full administration.
-- ---------------------------------------------------------------------------
ALTER TABLE `{PREFIX}group`
    ADD COLUMN `Grants_Viewing` tinyint(1) NOT NULL DEFAULT 1 AFTER `Grants_Login`;

ALTER TABLE `{PREFIX}group`
    ADD COLUMN `Grants_Editing` tinyint(1) NOT NULL DEFAULT 1 AFTER `Grants_Viewing`;

ALTER TABLE `{PREFIX}group`
    ADD COLUMN `Grants_Administration` tinyint(1) NOT NULL DEFAULT 1 AFTER `Grants_Editing`;

-- A group that does not grant login cannot grant anything else either: its
-- members have no way in to use the power.  Clearing these keeps the mailing
-- groups plainly inert, and keeps the badges off them on the groups page.
UPDATE `{PREFIX}group`
   SET `Grants_Viewing` = 0, `Grants_Editing` = 0, `Grants_Administration` = 0
 WHERE `Grants_Login` = 0;

-- From here on a new group grants nothing until somebody says otherwise.
ALTER TABLE `{PREFIX}group` ALTER COLUMN `Grants_Viewing` SET DEFAULT 0;
ALTER TABLE `{PREFIX}group` ALTER COLUMN `Grants_Editing` SET DEFAULT 0;
ALTER TABLE `{PREFIX}group` ALTER COLUMN `Grants_Administration` SET DEFAULT 0;
