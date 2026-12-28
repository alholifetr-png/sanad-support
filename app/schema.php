<?php
/*
 *  ====================================================================
 *  Sanad | سَنَد — Enterprise AI Support & Helpdesk Platform
 *  --------------------------------------------------------------------
 *  File        : schema.php
 *  Description : قاعدة البيانات
 *  Version     : 3.0.4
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
        "users (id $pk, name VARCHAR(100) NOT NULL, email VARCHAR(190) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, role VARCHAR(10) NOT NULL, active INT NOT NULL DEFAULT 1, totp_enc VARCHAR(255), totp_last INT NOT NULL DEFAULT 0, verified INT NOT NULL DEFAULT 0, is_guest INT NOT NULL DEFAULT 0, ai_model VARCHAR(150), created_at VARCHAR(19) NOT NULL)",
        "tickets (id $pk, user_id INT NOT NULL, assigned_to INT, subject VARCHAR(190) NOT NULL, status VARCHAR(12) NOT NULL, priority VARCHAR(8) NOT NULL, ai_lock INT NOT NULL DEFAULT 0, created_at VARCHAR(19) NOT NULL, updated_at VARCHAR(19) NOT NULL)",
        "messages (id $pk, ticket_id INT NOT NULL, user_id INT, kind VARCHAR(10) NOT NULL, body TEXT NOT NULL, created_at VARCHAR(19) NOT NULL)",
        "articles (id $pk, title VARCHAR(190) NOT NULL, body TEXT NOT NULL, published INT NOT NULL DEFAULT 1)",
        "actions (id $pk, name VARCHAR(40) NOT NULL UNIQUE, description VARCHAR(500) NOT NULL, url VARCHAR(500) NOT NULL, params VARCHAR(200) NOT NULL, secret_enc VARCHAR(500) NOT NULL, needs_confirm INT NOT NULL, enabled INT NOT NULL)",
        "confirmations (id $pk, ticket_id INT NOT NULL, action_id INT NOT NULL, args TEXT NOT NULL, status VARCHAR(10) NOT NULL, created_at VARCHAR(19) NOT NULL)",
        "audit_log (id $pk, user_id INT, action VARCHAR(40) NOT NULL, detail TEXT NOT NULL, ip VARCHAR(45) NOT NULL, created_at VARCHAR(19) NOT NULL)",
        "rate_hits (bucket CHAR(64) NOT NULL, expires_at INT NOT NULL)",
        "tokens (id $pk, user_id INT NOT NULL, purpose VARCHAR(8) NOT NULL, hash CHAR(64) NOT NULL UNIQUE, expires_at INT NOT NULL)",
        "jobs (id $pk, type VARCHAR(8) NOT NULL, payload TEXT NOT NULL, status VARCHAR(8) NOT NULL, attempts INT NOT NULL DEFAULT 0, available_at INT NOT NULL, locked_until INT NOT NULL DEFAULT 0, error VARCHAR(500))",
        "attachments (id $pk, ticket_id INT NOT NULL, message_id INT NOT NULL, stored CHAR(32) NOT NULL, name VARCHAR(190) NOT NULL, mime VARCHAR(60) NOT NULL, size INT NOT NULL, created_at VARCHAR(19) NOT NULL)",
        "api_keys (id $pk, name VARCHAR(100) NOT NULL, hash CHAR(64) NOT NULL UNIQUE, active INT NOT NULL DEFAULT 1, created_at VARCHAR(19) NOT NULL)",
        "settings (name VARCHAR(40) NOT NULL PRIMARY KEY, value TEXT NOT NULL)",
    ];
    foreach ($schema as $s) db()->exec("CREATE TABLE IF NOT EXISTS $s$tail");

    $has = function (string $table, string $col): bool {
        try { db()->query("SELECT $col FROM $table LIMIT 1"); return true; } catch (PDOException) { return false; }
    };
    if (!$has('users', 'verified')) {
        db()->exec('ALTER TABLE users ADD COLUMN verified INT NOT NULL DEFAULT 0');
        db()->exec("UPDATE users SET verified = 1 WHERE role <> 'customer'");
    }
    if (!$has('users', 'is_guest')) db()->exec('ALTER TABLE users ADD COLUMN is_guest INT NOT NULL DEFAULT 0');
    if (!$has('users', 'ai_model')) db()->exec('ALTER TABLE users ADD COLUMN ai_model VARCHAR(150)');
    if (!$has('tickets', 'assigned_to')) db()->exec('ALTER TABLE tickets ADD COLUMN assigned_to INT');

    if (!$has('articles', 'staff_only')) db()->exec('ALTER TABLE articles ADD COLUMN staff_only INT NOT NULL DEFAULT 0');

    db()->exec("CREATE TABLE IF NOT EXISTS categories (id $pk, name VARCHAR(60) NOT NULL)$tail");
    db()->exec("CREATE TABLE IF NOT EXISTS canned (id $pk, title VARCHAR(100) NOT NULL, body TEXT NOT NULL)$tail");
    foreach (['category_id', 'rating'] as $c) {
        if (!$has('tickets', $c)) db()->exec("ALTER TABLE tickets ADD COLUMN $c INT NOT NULL DEFAULT 0");
    }

    if (!$has('tickets', 'product')) db()->exec("ALTER TABLE tickets ADD COLUMN product VARCHAR(100) NOT NULL DEFAULT ''");

    $indexes = [
        'tickets_user'   => 'tickets (user_id)',
        'tickets_status' => 'tickets (status, updated_at)',
        'tickets_assign' => 'tickets (assigned_to)',
        'msg_ticket'     => 'messages (ticket_id)',
        'rate_bucket'    => 'rate_hits (bucket)',
        'rate_exp'       => 'rate_hits (expires_at)',
        'jobs_due'       => 'jobs (status, available_at)',
        'att_ticket'     => 'attachments (ticket_id)',
        'audit_created'  => 'audit_log (id)',
    ];
    foreach ($indexes as $n => $on) {
        try { db()->exec("CREATE INDEX $n ON $on"); } catch (PDOException) { /* موجود */ }
    }
}