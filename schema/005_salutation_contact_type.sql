-- ---------------------------------------------------------------------------
-- A salutation contact type.
--
-- Kind 'salutation' makes MemberQuery::labelBlock() put the value in front of
-- the member's name on a mailing label — "Dr John Smith".  It is deliberately
-- a contact type rather than a column on the member row, for the same reason
-- the addresses are: most members have none, a few societies will want two
-- (a salutation and a post-nominal, say), and adding one must not mean a
-- schema change.
--
-- Sort_Order 5 puts it at the top of a member's details, in front of the email
-- address, which is where a title reads naturally.
--
-- No validation: "Dr", "Professor", "The Hon", "Rev Dr" and "Sister" are all
-- legitimate and there is no useful rule to impose.  Kind 'salutation' falls
-- through to the default in Contacts::clean(), which trims and stores as typed.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `{PREFIX}contact_type`
    (`Description`, `Kind`, `Multiline`, `Sort_Order`) VALUES
    ('Salutation', 'salutation', 0, 5);
