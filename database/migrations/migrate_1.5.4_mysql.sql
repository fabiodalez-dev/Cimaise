-- Existing installations keep their presentation until explicitly changed.
INSERT IGNORE INTO settings (`key`, `value`, `type`) VALUES ('appearance.profile', '"legacy"', 'string');
