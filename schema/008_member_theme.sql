-- ---------------------------------------------------------------------------
-- Each member's chosen appearance.
--
-- NULL means follow whatever the device prefers, which is what everybody gets
-- until they choose otherwise.  'light' and 'dark' force it.
--
-- Kept on the member row rather than in the browser so the choice follows
-- somebody from the museum computer to their own, and so the page can be
-- rendered already in the right colours — a preference read by JavaScript
-- after the page has painted shows a flash of the wrong one.
-- ---------------------------------------------------------------------------
ALTER TABLE `{PREFIX}member`
    ADD COLUMN `Theme` varchar(10) DEFAULT NULL AFTER `Password_Hash`;
