-- ---------------------------------------------------------------------------
-- Starting data: the contact types and groups the society asked for.
--
-- Both tables are reference data an administrator may later add to, so these
-- inserts are written to be re-runnable: INSERT IGNORE skips a row whose
-- Description or Name already exists rather than failing.
-- ---------------------------------------------------------------------------

INSERT IGNORE INTO `{PREFIX}contact_type`
    (`Description`, `Kind`, `Multiline`, `Sort_Order`) VALUES
    ('Email address',   'email',   0, 10),
    ('Mobile phone',    'phone',   0, 20),
    ('Home phone',      'phone',   0, 30),
    ('Postal address',  'address', 1, 40),
    ('Street address',  'address', 1, 50),
    ('Web URL',         'url',     0, 60),
    ('Facebook handle', 'handle',  0, 70);

INSERT IGNORE INTO `{PREFIX}group`
    (`Name`, `Description`, `Grants_Login`, `Sort_Order`) VALUES
    ('Administrator',          'May log in and maintain the membership database', 1, 10),
    ('Secretary',              'Society secretary',                                0, 20),
    ('Treasurer',              'Society treasurer',                                0, 30),
    ('Newsletter contributor', 'Writes for the newsletter',                        0, 40),
    ('Volunteer',              'Available to help at events',                      0, 50);
