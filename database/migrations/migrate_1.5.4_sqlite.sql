-- Existing installations keep their presentation until explicitly changed.
INSERT OR IGNORE INTO settings (`key`, `value`, `type`) VALUES ('appearance.profile', '"legacy"', 'string');
