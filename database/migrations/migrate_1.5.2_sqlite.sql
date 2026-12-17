-- Capture dates were stored as Unix timestamps (UTC) instead of EXIF dates. A
-- camera with a reset clock gives a few digits only (3600 = 1970:01:01 01:00:00).
-- Four digits from 1800 to 2099 are left alone: a year typed in the editor, which
-- took any text, is likelier than a photo of 1970 between 00:30 and 00:35.
UPDATE images
SET date_original = strftime('%Y:%m:%d %H:%M:%S', CAST(date_original AS INTEGER), 'unixepoch')
WHERE (date_original GLOB '[0-9]*'
    AND date_original NOT GLOB '*[^0-9]*'
    AND length(date_original) <= 11
    AND NOT (length(date_original) = 4 AND date_original BETWEEN '1800' AND '2099'))
  OR (date_original GLOB '-[0-9]*'
    AND substr(date_original, 2) NOT GLOB '*[^0-9]*'
    AND length(date_original) BETWEEN 6 AND 12);

-- Made up by the tracker for each page view, so that the time spent on a page is
-- never saved on a reload of the same page.
ALTER TABLE analytics_pageviews ADD COLUMN view_id TEXT;
