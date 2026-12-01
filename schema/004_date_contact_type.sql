-- ---------------------------------------------------------------------------
-- A date contact type.
--
-- Kind 'date' makes include/Contacts.php check the value and store it as
-- YYYY-MM-DD whatever form it was typed in, and makes the edit form offer a
-- date picker.  Any further date fields the society wants — "joined the
-- committee", "life membership awarded" — are new rows here with the same
-- Kind, needing no code change.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `{PREFIX}contact_type`
    (`Description`, `Kind`, `Multiline`, `Sort_Order`) VALUES
    ('Date of birth', 'date', 0, 80);
