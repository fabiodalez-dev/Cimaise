-- SettingsService stores strings as JSON. Keep an existing encrypted token intact.
INSERT OR IGNORE INTO settings (`key`, `value`, `type`) VALUES ('updater.github_token', '""', 'string');
