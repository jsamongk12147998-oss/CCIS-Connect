-- CCIS Connect migration 001: security hardening + notification links.
-- Safe to re-run (idempotent). Works on MySQL 5.7+/8 and MariaDB.
USE ccis_connect;

DROP PROCEDURE IF EXISTS ccis_add_col;
DROP PROCEDURE IF EXISTS ccis_add_idx;
DELIMITER //
CREATE PROCEDURE ccis_add_col(t VARCHAR(64), c VARCHAR(64), def VARCHAR(255))
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=t AND COLUMN_NAME=c) THEN
    SET @s = CONCAT('ALTER TABLE `',t,'` ADD COLUMN `',c,'` ',def); PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END//
CREATE PROCEDURE ccis_add_idx(t VARCHAR(64), i VARCHAR(64), cols VARCHAR(255), uniq TINYINT)
BEGIN
  IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=t AND INDEX_NAME=i) THEN
    SET @s = CONCAT('ALTER TABLE `',t,'` ADD ',IF(uniq,'UNIQUE ',''),'INDEX `',i,'` (',cols,')'); PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;
  END IF;
END//
DELIMITER ;

-- Notifications: deep links + fast "recent for user" lookups
CALL ccis_add_col('notifications','link','VARCHAR(255) NULL');
CALL ccis_add_idx('notifications','idx_user_created','user_id, created_at',0);

-- Payments: refund tracking, one PayMongo payment can only be applied once
CALL ccis_add_col('payments','refunded_at','DATETIME NULL');
CALL ccis_add_idx('payments','uq_paymongo_payment','paymongo_payment_id',1);
CALL ccis_add_idx('payments','idx_bill_status','faculty_bill_id, status',0);

-- Activity log: filterable/pageable
CALL ccis_add_idx('activity_logs','idx_created','created_at',0);
CALL ccis_add_idx('activity_logs','idx_action','action',0);
CALL ccis_add_idx('activity_logs','idx_user','user_id',0);

-- Feed / search
CALL ccis_add_idx('posts','idx_user','user_id',0);
CALL ccis_add_idx('posts','idx_type_id','post_type, id',0);
CALL ccis_add_idx('users','idx_role_status','role, status',0);

-- DB-backed login throttling (cannot be bypassed by dropping the session cookie)
CREATE TABLE IF NOT EXISTS login_attempts(
  id INT AUTO_INCREMENT PRIMARY KEY,
  ident_hash CHAR(64) NOT NULL,
  ip_address VARCHAR(45) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX(ident_hash, created_at), INDEX(ip_address, created_at)
);

-- One-time password reset tokens (only the SHA-256 hash is stored)
CREATE TABLE IF NOT EXISTS password_resets(
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  token_hash CHAR(64) NOT NULL UNIQUE,
  expires_at DATETIME NOT NULL,
  used_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX(user_id), FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);

DROP PROCEDURE ccis_add_col;
DROP PROCEDURE ccis_add_idx;
