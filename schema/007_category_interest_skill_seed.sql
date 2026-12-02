-- ---------------------------------------------------------------------------
-- Starting data for the new reference tables.
--
-- The five member categories are the society's own, as given: three that pay
-- and two complimentary.  Fees are today's amounts from their public joining
-- page; they are recorded for reference, not used in any calculation.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `{PREFIX}member_category`
    (`Name`, `Description`, `Fee`, `Complimentary`, `Sort_Order`) VALUES
    ('Individual (full)',        'Ordinary individual membership',        50.00, 0, 10),
    ('Individual (concession)',  'Concession rate individual membership', 30.00, 0, 20),
    ('Corporate',                'Institution or corporate membership',   80.00, 0, 30),
    ('Individual (life)',        'Life member — pays nothing',             0.00, 1, 40),
    ('Corporate (free of charge)', 'Corporate member admitted free',       0.00, 1, 50);


-- ---------------------------------------------------------------------------
-- A business phone, which their Access form has and this did not — the import
-- needs somewhere to put it.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `{PREFIX}contact_type`
    (`Description`, `Kind`, `Multiline`, `Sort_Order`) VALUES
    ('Business phone', 'phone', 0, 25);


-- ---------------------------------------------------------------------------
-- "Subscribed to website" is a tick box on their form.  It is a group here,
-- as it behaves like one: a set of members to be picked out for a mailing.
-- Their real groups, from the same form, are seeded alongside it.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `{PREFIX}group`
    (`Name`, `Description`, `Grants_Login`, `Sort_Order`) VALUES
    ('Subscribed to website', 'Receives website updates',        0, 60),
    ('Christmas Dinner',      'Attends the Christmas dinner',    0, 70),
    ('Ephemera Fair',         'Involved in the Ephemera Fair',   0, 80),
    ('Show and Tell',         'Attends Show and Tell meetings',  0, 90);


-- ---------------------------------------------------------------------------
-- Interests and skills start empty on purpose: these are the society's own
-- vocabulary and nobody here knows it.  A few plausible collecting interests
-- are seeded only so the pages have something to show, and are the first
-- thing to delete or rename once the real list arrives.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `{PREFIX}interest` (`Name`, `Sort_Order`) VALUES
    ('Postcards', 10), ('Stamps', 20), ('Trade cards', 30), ('Posters', 40),
    ('Tickets and transport', 50), ('Advertising', 60), ('Menus', 70),
    ('Greeting cards', 80), ('Maps', 90), ('Photographs', 100);

INSERT IGNORE INTO `{PREFIX}skill` (`Name`, `Sort_Order`) VALUES
    ('Cataloguing', 10), ('Conservation', 20), ('Photography', 30),
    ('Research', 40), ('Writing', 50), ('Website', 60),
    ('Bookkeeping', 70), ('Event organising', 80);
