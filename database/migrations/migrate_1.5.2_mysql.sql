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

-- Capture dates were stored as Unix timestamps (UTC) instead of EXIF dates.
UPDATE `images`
SET `date_original` = DATE_FORMAT(DATE_ADD('1970-01-01 00:00:00', INTERVAL CAST(`date_original` AS SIGNED) SECOND), '%Y:%m:%d %H:%i:%s')
WHERE `date_original` REGEXP '^-?[0-9]{5,11}$';
