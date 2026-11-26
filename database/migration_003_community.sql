-- CCIS Connect migration 003: community features (events, research, discussions),
-- moderation (soft delete + reports), mentions, link previews, unified announcements.
-- Idempotent: safe to run more than once. Drops no data.
-- Run: mysql -u root -p ccis_connect < database/migration_003_community.sql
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

-- ---- Posts: soft delete / hide (moderation), optional link, announcement link ----
CALL ccis_add_col('posts','status',"ENUM('visible','hidden','deleted') NOT NULL DEFAULT 'visible'");
CALL ccis_add_col('posts','link_url','VARCHAR(500) NULL');
CALL ccis_add_col('posts','announcement_id','INT NULL');
CALL ccis_add_col('posts','moderated_by','INT NULL');
CALL ccis_add_col('posts','moderated_at','DATETIME NULL');
CALL ccis_add_idx('posts','idx_posts_status','status, id',0);
CALL ccis_add_idx('posts','idx_posts_user','user_id, id',0);
CALL ccis_add_idx('posts','idx_posts_announcement','announcement_id',0);

CALL ccis_add_col('comments','status',"ENUM('visible','hidden','deleted') NOT NULL DEFAULT 'visible'");
CALL ccis_add_col('comments','moderated_by','INT NULL');
CALL ccis_add_col('comments','moderated_at','DATETIME NULL');

-- Every announcement row also has a feed post, so announcements appear in the feed, dashboard and archive.
INSERT INTO posts (user_id, content, post_type, announcement_id, created_at)
SELECT a.created_by, CONCAT(a.title, '\n\n', a.content), 'announcement', a.id, a.created_at
FROM announcements a
WHERE a.created_by IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM posts p WHERE p.announcement_id = a.id);

-- ---- Events ----
CREATE TABLE IF NOT EXISTS events (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(150) NOT NULL,
    description TEXT,
    event_type ENUM('meeting','seminar','webinar','workshop','presentation','training','university','other') NOT NULL DEFAULT 'other',
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NULL,
    location VARCHAR(160),
    organizer VARCHAR(120),
    status ENUM('published','cancelled') NOT NULL DEFAULT 'published',
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_events_start (status, starts_at),
    FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS event_attendees (
    id INT AUTO_INCREMENT PRIMARY KEY,
    event_id INT NOT NULL,
    user_id INT NOT NULL,
    status ENUM('interested','going') NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_event_user (event_id, user_id),
    INDEX idx_attendee_user (user_id),
    FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Remembers which "starting soon" reminders were already delivered (no duplicates).
CREATE TABLE IF NOT EXISTS event_reminders_sent (
    event_id INT NOT NULL,
    user_id INT NOT NULL,
    sent_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (event_id, user_id),
    FOREIGN KEY (event_id) REFERENCES events (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---- Research hub ----
CREATE TABLE IF NOT EXISTS research_projects (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(180) NOT NULL,
    summary TEXT,
    area VARCHAR(100),
    kind ENUM('project','publication','opportunity') NOT NULL DEFAULT 'project',
    status ENUM('planning','ongoing','completed') NOT NULL DEFAULT 'ongoing',
    seeking_collaborators TINYINT(1) NOT NULL DEFAULT 0,
    link_url VARCHAR(500) NULL,
    visibility ENUM('visible','hidden') NOT NULL DEFAULT 'visible',
    created_by INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_research_list (visibility, id),
    INDEX idx_research_collab (seeking_collaborators),
    FOREIGN KEY (created_by) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS research_members (
    id INT AUTO_INCREMENT PRIMARY KEY,
    project_id INT NOT NULL,
    user_id INT NOT NULL,
    role ENUM('lead','member') NOT NULL DEFAULT 'member',
    status ENUM('member','requested','declined') NOT NULL DEFAULT 'member',
    message VARCHAR(500) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_project_user (project_id, user_id),
    INDEX idx_member_user (user_id),
    FOREIGN KEY (project_id) REFERENCES research_projects (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---- Discussions ----
CREATE TABLE IF NOT EXISTS discussion_threads (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    category VARCHAR(40) NOT NULL DEFAULT 'General CCIS',
    title VARCHAR(180) NOT NULL,
    body TEXT NOT NULL,
    status ENUM('visible','hidden','deleted') NOT NULL DEFAULT 'visible',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    last_reply_at DATETIME NULL,
    INDEX idx_thread_list (status, last_reply_at),
    INDEX idx_thread_cat (category),
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS discussion_replies (
    id INT AUTO_INCREMENT PRIMARY KEY,
    thread_id INT NOT NULL,
    user_id INT NOT NULL,
    body TEXT NOT NULL,
    status ENUM('visible','hidden','deleted') NOT NULL DEFAULT 'visible',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_reply_thread (thread_id, id),
    FOREIGN KEY (thread_id) REFERENCES discussion_threads (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS discussion_follows (
    thread_id INT NOT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (thread_id, user_id),
    FOREIGN KEY (thread_id) REFERENCES discussion_threads (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- "Helpful" votes on a thread or a reply.
CREATE TABLE IF NOT EXISTS discussion_votes (
    id INT AUTO_INCREMENT PRIMARY KEY,
    target_type ENUM('thread','reply') NOT NULL,
    target_id INT NOT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_vote (user_id, target_type, target_id),
    INDEX idx_vote_target (target_type, target_id),
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---- Moderation reports ----
CREATE TABLE IF NOT EXISTS reports (
    id INT AUTO_INCREMENT PRIMARY KEY,
    reporter_id INT NOT NULL,
    target_type ENUM('post','comment') NOT NULL,
    target_id INT NOT NULL,
    reason VARCHAR(255) NOT NULL,
    status ENUM('open','resolved','dismissed') NOT NULL DEFAULT 'open',
    handled_by INT NULL,
    handled_at DATETIME NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_report (reporter_id, target_type, target_id),
    INDEX idx_report_status (status, id),
    FOREIGN KEY (reporter_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- ---- Mentions / tags in posts ----
CREATE TABLE IF NOT EXISTS mentions (
    id INT AUTO_INCREMENT PRIMARY KEY,
    post_id INT NOT NULL,
    user_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_mention (post_id, user_id),
    INDEX idx_mention_user (user_id),
    FOREIGN KEY (post_id) REFERENCES posts (id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Helpful indexes for directory filters and analytics
CALL ccis_add_idx('users','idx_users_dept','role, status, department',0);
CALL ccis_add_idx('comments','idx_comments_created','created_at',0);
CALL ccis_add_idx('post_reactions','idx_react_created','created_at',0);
CALL ccis_add_idx('activity_logs','idx_logs_user_created','user_id, created_at',0);
CALL ccis_add_idx('activity_logs','idx_logs_action_created','action, created_at',0);

DROP PROCEDURE IF EXISTS ccis_add_col;
DROP PROCEDURE IF EXISTS ccis_add_idx;
