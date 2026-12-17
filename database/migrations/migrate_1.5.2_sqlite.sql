-- Capture dates were stored as Unix timestamps (UTC) instead of EXIF dates.
UPDATE images
SET date_original = strftime('%Y:%m:%d %H:%M:%S', CAST(date_original AS INTEGER), 'unixepoch')
WHERE date_original GLOB '[-0-9]*'
  AND substr(date_original, 2) NOT GLOB '*[^0-9]*'
  AND length(date_original) BETWEEN 5 AND 12;
