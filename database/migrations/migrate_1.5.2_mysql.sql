-- EXIF SHORT tags are unsigned 16-bit: ColorSpace 65535 ("uncalibrated") does
-- not fit a signed SMALLINT and made the whole upload fail.
ALTER TABLE `images`
  MODIFY `flash` INT DEFAULT NULL,
  MODIFY `white_balance` INT DEFAULT NULL,
  MODIFY `exposure_program` INT DEFAULT NULL,
  MODIFY `metering_mode` INT DEFAULT NULL,
  MODIFY `exposure_mode` INT DEFAULT NULL,
  MODIFY `color_space` INT DEFAULT NULL,
  MODIFY `contrast` INT DEFAULT NULL,
  MODIFY `saturation` INT DEFAULT NULL,
  MODIFY `sharpness` INT DEFAULT NULL,
  MODIFY `scene_capture_type` INT DEFAULT NULL,
  MODIFY `light_source` INT DEFAULT NULL;

-- Capture dates were stored as Unix timestamps (UTC) instead of EXIF dates. A
-- camera with a reset clock gives a few digits only (3600 = 1970:01:01 01:00:00).
-- Four digits from 1800 to 2099 are left alone: a year typed in the editor, which
-- took any text, is likelier than a photo of 1970 between 00:30 and 00:35.
UPDATE `images`
SET `date_original` = DATE_FORMAT(DATE_ADD('1970-01-01 00:00:00', INTERVAL CAST(`date_original` AS SIGNED) SECOND), '%Y:%m:%d %H:%i:%s')
WHERE `date_original` REGEXP '^([0-9]{1,11}|-[0-9]{5,11})$'
  AND `date_original` NOT REGEXP '^(1[89]|20)[0-9]{2}$';

-- Made up by the tracker for each page view, so that the time spent on a page is
-- never saved on a reload of the same page.
ALTER TABLE `analytics_pageviews` ADD COLUMN `view_id` VARCHAR(64) NULL;
