-- expires_at had ON UPDATE CURRENT_TIMESTAMP, which pushed the expiry forward
-- every time a row was updated. Make it a plain datetime and track wrong guesses.
ALTER TABLE `password_resets`
  MODIFY `expires_at` DATETIME NOT NULL,
  ADD COLUMN IF NOT EXISTS `attempts` TINYINT NOT NULL DEFAULT 0 AFTER `is_used`;
