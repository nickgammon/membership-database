-- ---------------------------------------------------------------------------
-- Label stationery.
--
-- The idea is borrowed from the Heidelberg Historical Society's hhs_label
-- table: one row per kind of label sheet, holding the exact geometry in
-- millimetres, so that printing onto a new brand of stationery is a data entry
-- job and not a code change.  Nothing is shared with that system — no files,
-- no tables, no database.  This is a clean table in this database with only
-- the columns address labels need; HHS keeps barcode columns here too, which
-- belong to its accessioning work and have no use for a membership register.
--
-- All measurements are millimetres.  Font sizes are points.
-- ---------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `{PREFIX}label` (
  `Label_ID`            int unsigned NOT NULL AUTO_INCREMENT,
  `Description`         varchar(100) NOT NULL,

  -- The sheet
  `Page_Width`          decimal(7,2) NOT NULL DEFAULT 210.00,
  `Page_Height`         decimal(7,2) NOT NULL DEFAULT 297.00,

  -- How many labels and how big
  `Label_Count_Across`  int unsigned NOT NULL DEFAULT 3,
  `Label_Count_Down`    int unsigned NOT NULL DEFAULT 7,
  `Label_Width`         decimal(7,2) NOT NULL,
  `Label_Height`        decimal(7,2) NOT NULL,

  -- Gaps between labels, and the margin before the first one
  `Horizontal_Gap`      decimal(7,2) NOT NULL DEFAULT 0.00,
  `Vertical_Gap`        decimal(7,2) NOT NULL DEFAULT 0.00,
  `X_Offset`            decimal(7,2) NOT NULL DEFAULT 0.00,
  `Y_Offset`            decimal(7,2) NOT NULL DEFAULT 0.00,

  -- Where the text sits inside one label
  `Text_Inset_X`        decimal(7,2) NOT NULL DEFAULT 2.00,
  `Text_Inset_Y`        decimal(7,2) NOT NULL DEFAULT 2.00,

  -- How it is set
  `Font_Family`         varchar(60) NOT NULL DEFAULT 'Arial, Helvetica, sans-serif',
  `Font_Size`           decimal(5,2) NOT NULL DEFAULT 11.00,
  `Line_Height`         decimal(4,2) NOT NULL DEFAULT 1.20,

  `Is_Default`          tinyint(1) NOT NULL DEFAULT 0,
  `Notes`               varchar(255) DEFAULT NULL,

  `Creation_Date`       datetime DEFAULT NULL,
  `Modification_Date`   datetime DEFAULT NULL,
  `Created_By`          int unsigned DEFAULT NULL,
  `Modified_By`         int unsigned DEFAULT NULL,
  `Created_IP`          varchar(45) DEFAULT NULL,
  `Modified_IP`         varchar(45) DEFAULT NULL,

  PRIMARY KEY (`Label_ID`),
  UNIQUE KEY `Description` (`Description`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- Common A4 stationery, by Avery code.  These are the manufacturers' published
-- dimensions, so they are a sensible starting point for any society; the
-- offsets are the ones that have been found to print true in practice and are
-- the numbers most likely to need a millimetre of adjustment for a particular
-- printer.  Edit them on the Label stationery page, not here.
-- ---------------------------------------------------------------------------
INSERT IGNORE INTO `{PREFIX}label`
    (`Description`, `Label_Count_Across`, `Label_Count_Down`,
     `Label_Width`, `Label_Height`, `Horizontal_Gap`, `Vertical_Gap`,
     `X_Offset`, `Y_Offset`, `Text_Inset_X`, `Text_Inset_Y`,
     `Font_Size`, `Is_Default`, `Notes`) VALUES

    ('Avery L7160 / J8160 — 21 per sheet', 3,  7, 63.50, 38.10, 2.50, 0.00, 7.30, 15.20, 3.00, 4.00, 11.5, 1,
     'The usual address label. Also sold as PPS78160.'),

    ('Avery L7159 / J8159 — 24 per sheet', 3,  8, 64.00, 33.80, 2.50, 0.00, 6.50, 13.10, 3.00, 3.50, 11.0, 0,
     'Also sold as PPS78159.'),

    ('Avery L7158 / J8158 — 30 per sheet', 3, 10, 64.00, 26.70, 2.50, 0.00, 6.50, 15.00, 3.00, 2.50, 10.0, 0,
     'Also sold as PPS78158.'),

    ('Avery L7157 / J8157 — 33 per sheet', 3, 11, 64.00, 24.30, 2.50, 0.00, 6.50, 14.00, 3.00, 2.00,  9.5, 0,
     'Also sold as PPS78157.'),

    ('Avery L7651 / J8651 — 65 per sheet', 5, 13, 38.10, 21.20, 2.50, 0.00, 4.70, 11.20, 2.00, 2.00,  8.0, 0,
     'Small. Fits a name and two short address lines at most. Also PPS78651.'),

    ('Avery L7162 / J8162 — 16 per sheet', 2,  8, 99.10, 34.00, 2.50, 0.00, 4.70, 13.00, 4.00, 4.00, 12.0, 0,
     'Wide. Also sold as PPS78162.'),

    ('Avery L7163 / J8163 — 14 per sheet', 2,  7, 99.10, 38.10, 2.50, 0.00, 4.70, 15.20, 4.00, 4.50, 12.0, 0,
     'Wide and tall, the most forgiving for long addresses. Also PPS78163.');
