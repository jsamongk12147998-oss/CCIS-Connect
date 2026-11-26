-- Migration 004: rate limiting, bookmarks, notification preferences, search/perf indexes.
-- Idempotent (safe to run more than once). Drops no data.

CREATE TABLE IF NOT EXISTS rate_limits (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
  k CHAR(64) NOT NULL,
  hit_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY k_time (k, hit_at),
  KEY hit_at (hit_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bookmarks (
  user_id INT(11) NOT NULL,
  item_type ENUM('post','research','discussion','event') NOT NULL,
  item_id INT(11) NOT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (user_id, item_type, item_id),
  KEY by_item (item_type, item_id),
  CONSTRAINT fk_bm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notification_preferences (
  user_id INT(11) NOT NULL,
  ntype VARCHAR(30) NOT NULL,
  enabled TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (user_id, ntype),
  CONSTRAINT fk_np_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Indexes for the new search + feed queries. Created only when missing.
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
CALL ccis_add_index('users','idx_users_status_name','status, first_name, last_name');
CALL ccis_add_index('posts','idx_posts_status_type','status, post_type, id');
CALL ccis_add_index('events','idx_events_status_start','status, starts_at');
CALL ccis_add_index('research_projects','idx_rp_vis','visibility, id');
CALL ccis_add_index('discussion_threads','idx_dt_status','status, id');
CALL ccis_add_index('notifications','idx_notif_user_read','user_id, is_read, id');
DROP PROCEDURE IF EXISTS ccis_add_index;
