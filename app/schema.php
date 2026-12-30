<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : schema.php
 *  Description : قاعدة البيانات والترقيات وتعدد الشركات والفحص والخصوصية
 *  Version     : 3.0.8
 *  Author      : خضر الحليفي (Khidr Al-Hulaifi) — https://alrase.site
 *  Copyright   : © 2026 alrase.site — جميع الحقوق الفكرية والبرمجية محفوظة.
 *  License     : رخصة تجارية خاصة (Proprietary Commercial License).
 *  ====================================================================
 */
declare(strict_types=1);

/** ينشئ الجداول أو يرقّي تثبيتاً سابقاً. آمن للتشغيل أكثر من مرة. */
function migrate(): void
{
    $mysql = str_starts_with((string)config('db_dsn'), 'mysql:');
    $pk    = $mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
    $tail  = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '';
    $schema = [
        "tenants (id $pk, slug VARCHAR(40) NOT NULL UNIQUE, name VARCHAR(100) NOT NULL, domain VARCHAR(190) NOT NULL DEFAULT '', active INT NOT NULL DEFAULT 1, created_at VARCHAR(19) NOT NULL)",
        "tenant_settings (tenant_id INT NOT NULL, name VARCHAR(60) NOT NULL, value TEXT NOT NULL, PRIMARY KEY (tenant_id, name))",
        "users (id $pk, tenant_id INT NOT NULL DEFAULT 1, name VARCHAR(100) NOT NULL, email VARCHAR(190) NOT NULL, password_hash VARCHAR(255) NOT NULL, role VARCHAR(10) NOT NULL, active INT NOT NULL DEFAULT 1, totp_enc VARCHAR(255), totp_last INT NOT NULL DEFAULT 0, verified INT NOT NULL DEFAULT 0, is_guest INT NOT NULL DEFAULT 0, is_super INT NOT NULL DEFAULT 0, ai_opt_out INT NOT NULL DEFAULT 0, privacy_accepted_at VARCHAR(19), ai_model VARCHAR(150), created_at VARCHAR(19) NOT NULL, UNIQUE (tenant_id, email))",
        "tickets (id $pk, tenant_id INT NOT NULL DEFAULT 1, user_id INT NOT NULL, assigned_to INT, subject VARCHAR(190) NOT NULL, product VARCHAR(100) NOT NULL DEFAULT '', status VARCHAR(12) NOT NULL, priority VARCHAR(8) NOT NULL, category_id INT NOT NULL DEFAULT 0, rating INT NOT NULL DEFAULT 0, ai_opt_out INT NOT NULL DEFAULT 0, ai_lock INT NOT NULL DEFAULT 0, created_at VARCHAR(19) NOT NULL, updated_at VARCHAR(19) NOT NULL)",
        "messages (id $pk, ticket_id INT NOT NULL, user_id INT, kind VARCHAR(10) NOT NULL, body TEXT NOT NULL, created_at VARCHAR(19) NOT NULL)",
        "articles (id $pk, tenant_id INT NOT NULL DEFAULT 1, title VARCHAR(190) NOT NULL, body TEXT NOT NULL, published INT NOT NULL DEFAULT 1, staff_only INT NOT NULL DEFAULT 0, embedding TEXT, embed_model VARCHAR(100))",
        "actions (id $pk, tenant_id INT NOT NULL DEFAULT 1, name VARCHAR(40) NOT NULL, description VARCHAR(500) NOT NULL, url VARCHAR(500) NOT NULL, params VARCHAR(200) NOT NULL, secret_enc VARCHAR(500) NOT NULL, needs_confirm INT NOT NULL, enabled INT NOT NULL, UNIQUE (tenant_id, name))",
        "confirmations (id $pk, ticket_id INT NOT NULL, action_id INT NOT NULL, args TEXT NOT NULL, status VARCHAR(10) NOT NULL, created_at VARCHAR(19) NOT NULL)",
        "audit_log (id $pk, tenant_id INT NOT NULL DEFAULT 1, user_id INT, action VARCHAR(40) NOT NULL, detail TEXT NOT NULL, ip VARCHAR(45) NOT NULL, created_at VARCHAR(19) NOT NULL)",
        "rate_hits (bucket CHAR(64) NOT NULL, expires_at INT NOT NULL)",
        "tokens (id $pk, user_id INT NOT NULL, purpose VARCHAR(8) NOT NULL, hash CHAR(64) NOT NULL UNIQUE, expires_at INT NOT NULL)",
        "jobs (id $pk, tenant_id INT NOT NULL DEFAULT 1, type VARCHAR(8) NOT NULL, payload TEXT NOT NULL, status VARCHAR(8) NOT NULL, attempts INT NOT NULL DEFAULT 0, available_at INT NOT NULL, locked_until INT NOT NULL DEFAULT 0, error VARCHAR(500))",
        "attachments (id $pk, tenant_id INT NOT NULL DEFAULT 1, ticket_id INT NOT NULL, message_id INT NOT NULL, stored CHAR(32) NOT NULL, name VARCHAR(190) NOT NULL, mime VARCHAR(60) NOT NULL, size INT NOT NULL, scan_status VARCHAR(20) NOT NULL DEFAULT 'clean', scan_detail VARCHAR(255) NOT NULL DEFAULT '', extracted_text TEXT, created_at VARCHAR(19) NOT NULL)",
        "api_keys (id $pk, tenant_id INT NOT NULL DEFAULT 1, name VARCHAR(100) NOT NULL, hash CHAR(64) NOT NULL UNIQUE, active INT NOT NULL DEFAULT 1, created_at VARCHAR(19) NOT NULL)",
        "devices (id $pk, tenant_id INT NOT NULL, user_id INT NOT NULL, token_hash CHAR(64) NOT NULL UNIQUE, name VARCHAR(100) NOT NULL, platform VARCHAR(10) NOT NULL, pw_fp CHAR(32) NOT NULL, push_token VARCHAR(500) NOT NULL DEFAULT '', created_at VARCHAR(19) NOT NULL, last_seen VARCHAR(19) NOT NULL)",
        "settings (name VARCHAR(60) NOT NULL PRIMARY KEY, value TEXT NOT NULL)",
        "categories (id $pk, tenant_id INT NOT NULL DEFAULT 1, name VARCHAR(60) NOT NULL)",
        "canned (id $pk, tenant_id INT NOT NULL DEFAULT 1, title VARCHAR(100) NOT NULL, body TEXT NOT NULL)",
    ];
    foreach ($schema as $s) {
        db()->exec("CREATE TABLE IF NOT EXISTS $s$tail");
    }

    $has = function (string $table, string $col): bool {
        try {
            db()->query("SELECT $col FROM $table LIMIT 1");
            return true;
        } catch (PDOException) {
            return false;
        }
    };

    if (!$has('users', 'verified')) {
        db()->exec('ALTER TABLE users ADD COLUMN verified INT NOT NULL DEFAULT 0');
        db()->exec("UPDATE users SET verified = 1 WHERE role <> 'customer'");
    }
    if (!$has('users', 'is_guest')) db()->exec('ALTER TABLE users ADD COLUMN is_guest INT NOT NULL DEFAULT 0');
    if (!$has('users', 'ai_model')) db()->exec('ALTER TABLE users ADD COLUMN ai_model VARCHAR(150)');
    if (!$has('users', 'tenant_id')) db()->exec('ALTER TABLE users ADD COLUMN tenant_id INT NOT NULL DEFAULT 1');
    if (!$has('users', 'is_super')) db()->exec('ALTER TABLE users ADD COLUMN is_super INT NOT NULL DEFAULT 0');
    if (!$has('users', 'ai_opt_out')) db()->exec('ALTER TABLE users ADD COLUMN ai_opt_out INT NOT NULL DEFAULT 0');
    if (!$has('users', 'privacy_accepted_at')) db()->exec('ALTER TABLE users ADD COLUMN privacy_accepted_at VARCHAR(19)');

    if (!$has('tickets', 'assigned_to')) db()->exec('ALTER TABLE tickets ADD COLUMN assigned_to INT');
    if (!$has('tickets', 'category_id')) db()->exec('ALTER TABLE tickets ADD COLUMN category_id INT NOT NULL DEFAULT 0');
    if (!$has('tickets', 'rating')) db()->exec('ALTER TABLE tickets ADD COLUMN rating INT NOT NULL DEFAULT 0');
    if (!$has('tickets', 'product')) db()->exec("ALTER TABLE tickets ADD COLUMN product VARCHAR(100) NOT NULL DEFAULT ''");
    if (!$has('tickets', 'tenant_id')) db()->exec('ALTER TABLE tickets ADD COLUMN tenant_id INT NOT NULL DEFAULT 1');
    if (!$has('tickets', 'ai_opt_out')) db()->exec('ALTER TABLE tickets ADD COLUMN ai_opt_out INT NOT NULL DEFAULT 0');

    if (!$has('articles', 'staff_only')) db()->exec('ALTER TABLE articles ADD COLUMN staff_only INT NOT NULL DEFAULT 0');
    if (!$has('articles', 'tenant_id')) db()->exec('ALTER TABLE articles ADD COLUMN tenant_id INT NOT NULL DEFAULT 1');
    if (!$has('articles', 'embedding')) db()->exec('ALTER TABLE articles ADD COLUMN embedding TEXT');
    if (!$has('articles', 'embed_model')) db()->exec('ALTER TABLE articles ADD COLUMN embed_model VARCHAR(100)');

    foreach (['categories', 'canned', 'actions', 'api_keys', 'audit_log', 'jobs'] as $tbl) {
        if (!$has($tbl, 'tenant_id')) {
            db()->exec("ALTER TABLE $tbl ADD COLUMN tenant_id INT NOT NULL DEFAULT 1");
        }
    }

    if (!$has('attachments', 'tenant_id')) db()->exec('ALTER TABLE attachments ADD COLUMN tenant_id INT NOT NULL DEFAULT 1');
    if (!$has('attachments', 'scan_status')) db()->exec("ALTER TABLE attachments ADD COLUMN scan_status VARCHAR(20) NOT NULL DEFAULT 'clean'");
    if (!$has('attachments', 'scan_detail')) db()->exec("ALTER TABLE attachments ADD COLUMN scan_detail VARCHAR(255) NOT NULL DEFAULT ''");
    if (!$has('attachments', 'extracted_text')) db()->exec('ALTER TABLE attachments ADD COLUMN extracted_text TEXT');

    if (!row('SELECT id FROM tenants WHERE id = 1')) {
        $defName = (string)(config('app_name') ?: 'مركز الدعم | سَنَد');
        q("INSERT INTO tenants (id, slug, name, domain, active, created_at) VALUES (1,'default',?,'',1,?)", [$defName, now()]);
    }

    if (!row('SELECT id FROM users WHERE is_super = 1')) {
        $firstAdmin = row("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1");
        if ($firstAdmin) {
            q('UPDATE users SET is_super = 1 WHERE id = ?', [(int)$firstAdmin['id']]);
        }
    }

    $indexes = [
        'devices_user'    => 'devices (tenant_id, user_id)',
        'users_tenant'    => 'users (tenant_id, email)',
        'tickets_tenant'  => 'tickets (tenant_id, status, updated_at)',
        'tickets_user'    => 'tickets (user_id)',
        'tickets_status'  => 'tickets (status, updated_at)',
        'tickets_assign'  => 'tickets (assigned_to)',
        'msg_ticket'      => 'messages (ticket_id)',
        'art_tenant'      => 'articles (tenant_id, published)',
        'rate_bucket'     => 'rate_hits (bucket)',
        'rate_exp'        => 'rate_hits (expires_at)',
        'jobs_due'        => 'jobs (status, available_at)',
        'att_ticket'      => 'attachments (ticket_id)',
        'audit_tenant'    => 'audit_log (tenant_id, id)',
    ];
    foreach ($indexes as $n => $on) {
        try {
            db()->exec("CREATE INDEX $n ON $on");
        } catch (PDOException) {
            /* موجود */
        }
    }
    set_setting('db_schema_ver', APP_VERSION);
}