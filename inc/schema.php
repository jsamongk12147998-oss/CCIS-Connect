<?php
/**
 * Self-healing schema check for objects added after the original install (migrations 004 and 005).
 *
 * WHY: pages such as Saved Items and Settings read tables created by those migrations. On a database where the
 * migration files were never imported, every query threw "Base table or view not found" and visitors saw HTTP 500.
 * schema_ensure() creates whatever is missing, using the same idempotent definitions as database/migration_00*.sql
 * (CREATE TABLE IF NOT EXISTS; columns and indexes only when absent). It never drops or rewrites data.
 *
 * It runs at most once per login session (and at most once every 5 minutes after a failure, e.g. when the database
 * user has no CREATE/ALTER privilege - in that case the details are written to the PHP error log and the SQL files
 * in database/ must be imported by hand).
 */
const SCHEMA_VERSION = 5;

function schema_definitions(): array
{
    return [
        'tables' => [
            'rate_limits' => "CREATE TABLE IF NOT EXISTS rate_limits (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, k CHAR(64) NOT NULL, hit_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, KEY k_time (k, hit_at), KEY hit_at (hit_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'bookmarks' => "CREATE TABLE IF NOT EXISTS bookmarks (user_id INT(11) NOT NULL, item_type ENUM('post','research','discussion','event') NOT NULL, item_id INT(11) NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY (user_id, item_type, item_id), KEY by_item (item_type, item_id), CONSTRAINT fk_bm_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'notification_preferences' => "CREATE TABLE IF NOT EXISTS notification_preferences (user_id INT(11) NOT NULL, ntype VARCHAR(30) NOT NULL, enabled TINYINT(1) NOT NULL DEFAULT 1, PRIMARY KEY (user_id, ntype), CONSTRAINT fk_np_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
            'user_sessions' => "CREATE TABLE IF NOT EXISTS user_sessions (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, user_id INT(11) NOT NULL, key_hash CHAR(64) NOT NULL, ip_address VARCHAR(45) NULL, user_agent VARCHAR(255) NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, last_seen TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, revoked_at TIMESTAMP NULL DEFAULT NULL, revoked_by INT(11) NULL, revoke_reason VARCHAR(40) NULL, UNIQUE KEY uq_key (key_hash), KEY by_user (user_id, revoked_at, last_seen), CONSTRAINT fk_us_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        ],
        'columns' => [
            ['activity_logs', 'target_user_id', 'INT(11) NULL'],
            ['activity_logs', 'result', 'VARCHAR(10) NULL'],
        ],
        'indexes' => [
            ['users', 'idx_users_status_name', 'status, first_name, last_name'],
            ['posts', 'idx_posts_status_type', 'status, post_type, id'],
            ['events', 'idx_events_status_start', 'status, starts_at'],
            ['research_projects', 'idx_rp_vis', 'visibility, id'],
            ['discussion_threads', 'idx_dt_status', 'status, id'],
            ['notifications', 'idx_notif_user_read', 'user_id, is_read, id'],
            ['activity_logs', 'idx_al_user_action', 'user_id, action, created_at'],
            ['activity_logs', 'idx_al_action_time', 'action, created_at'],
            ['activity_logs', 'idx_al_target', 'target_user_id, created_at'],
        ],
    ];
}
function schema_missing(): array
{
    $d = schema_definitions();
    $miss = [];
    $have = q('SELECT table_name FROM information_schema.tables WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
    $have = array_map('strtolower', $have);
    foreach (array_keys($d['tables']) as $t) {
        if (!in_array($t, $have, true)) {
            $miss[] = "table $t";
        }
    }
    foreach ($d['columns'] as [$t, $c]) {
        if (in_array($t, $have, true) && !q('SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$t, $c])->fetchColumn()) {
            $miss[] = "column $t.$c";
        }
    }
    foreach ($d['indexes'] as [$t, $i]) {
        if (in_array($t, $have, true) && !q('SELECT 1 FROM information_schema.statistics WHERE table_schema=DATABASE() AND table_name=? AND index_name=? LIMIT 1', [$t, $i])->fetchColumn()) {
            $miss[] = "index $t.$i";
        }
    }
    return $miss;
}
/** Create what is missing. Returns the list of things that were created (empty when the schema was already complete). */
function schema_upgrade(): array
{
    $d = schema_definitions();
    $made = [];
    foreach (schema_missing() as $m) {
        [$kind, $name] = explode(' ', $m, 2);
        if ($kind === 'table') {
            q($d['tables'][$name]);
        } elseif ($kind === 'column') {
            foreach ($d['columns'] as [$t, $c, $def]) {
                if ("$t.$c" === $name) {
                    q("ALTER TABLE `$t` ADD COLUMN `$c` $def");
                }
            }
        } else {
            foreach ($d['indexes'] as [$t, $i, $cols]) {
                if ("$t.$i" === $name) {
                    q("ALTER TABLE `$t` ADD INDEX `$i` ($cols)");
                }
            }
        }
        $made[] = $m;
    }
    try {
        require_once __DIR__ . '/social.php';
        $fixed = conn_repair_duplicates();
        if ($fixed) {
            $made[] = "repaired $fixed duplicate connection row(s)";
        }
    } catch (Throwable $t) {
        error_log('[ccis] connection repair skipped: ' . $t->getMessage());
    }
    return $made;
}
/** Once per session. Never throws: a failure is logged and retried later. */
function schema_ensure(): void
{
    if (($_SESSION['schema_v'] ?? 0) === SCHEMA_VERSION || time() - ($_SESSION['schema_try'] ?? 0) < 300) {
        return;
    }
    try {
        $made = schema_upgrade();
        if ($made) {
            error_log('[ccis] schema upgraded: ' . implode('; ', $made));
        }
        $_SESSION['schema_v'] = SCHEMA_VERSION;
    } catch (Throwable $t) {
        $_SESSION['schema_try'] = time();
        error_log('[ccis] schema upgrade FAILED (import database/migration_004 and 005 by hand, or grant CREATE/ALTER): ' . $t->getMessage());
    }
}
