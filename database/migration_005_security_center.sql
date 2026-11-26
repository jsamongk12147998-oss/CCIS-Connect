-- Migration 005: Security Center (session registry + audit columns). Idempotent; drops no data.
CREATE TABLE IF NOT EXISTS user_sessions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id INT(11) NOT NULL,
  key_hash CHAR(64) NOT NULL,              -- sha256 of a random per-login key kept in the PHP session (never the session id or a cookie)
  ip_address VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  revoked_at TIMESTAMP NULL DEFAULT NULL,
  revoked_by INT(11) NULL,
  revoke_reason VARCHAR(40) NULL,
  UNIQUE KEY uq_key (key_hash),
  KEY by_user (user_id, revoked_at, last_seen),
  CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

DROP PROCEDURE IF EXISTS ccis_add_col;
DELIMITER //
CREATE PROCEDURE ccis_add_col(IN t VARCHAR(64), IN c VARCHAR(64), IN def VARCHAR(255))
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=t AND column_name=c) THEN
    SET @s = CONCAT('ALTER TABLE `', t, '` ADD COLUMN `', c, '` ', def);
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END//
DELIMITER ;
CALL ccis_add_col('activity_logs','target_user_id','INT(11) NULL');
CALL ccis_add_col('activity_logs','result','VARCHAR(10) NULL');
DROP PROCEDURE IF EXISTS ccis_add_col;

DROP PROCEDURE IF EXISTS ccis_add_index;
DELIMITER //
CREATE PROCEDURE ccis_add_index(IN t VARCHAR(64), IN i VARCHAR(64), IN cols VARCHAR(255))
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=t AND index_name=i) THEN
    SET @s = CONCAT('ALTER TABLE `', t, '` ADD INDEX `', i, '` (', cols, ')');
    PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END//
DELIMITER ;
CALL ccis_add_index('activity_logs','idx_al_user_action','user_id, action, created_at');
CALL ccis_add_index('activity_logs','idx_al_action_time','action, created_at');
CALL ccis_add_index('activity_logs','idx_al_target','target_user_id, created_at');
DROP PROCEDURE IF EXISTS ccis_add_index;
