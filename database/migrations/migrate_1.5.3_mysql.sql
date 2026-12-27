-- SettingsService stores strings as JSON. Keep an existing encrypted token intact.
INSERT IGNORE INTO settings (`key`, `value`, `type`) VALUES ('updater.github_token', '""', 'string');
