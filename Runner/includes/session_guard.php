<?php
/**
 * Database-reset guard, shared by the Runner, Organizer and Admin portals.
 *
 * Problem it solves: when solrunnerdb is dropped and re-imported, browsers still hold sessions, half-finished
 * Google sign-ups and "check your email" states from the OLD database. Those point at users that no longer
 * exist (or, worse, at a different person who now has the same user_id), and the person re-registering with the
 * same Gmail ends up stuck on a stale page instead of getting a fresh Google sign-in / confirmation email.
 *
 * Every fresh import of solrunnerdb.sql stores a new random `db_epoch` in site_setting. Each request compares the
 * epoch remembered in the session with the database's. When they differ, the whole session is cleared, so the
 * visitor is a clean guest again and the normal flow (Continue with Google, sign up -> new confirmation email)
 * starts over. If the epoch row is missing (database not re-imported with the new script) the creation time of the
 * `user` table is used instead.
 */
function runya_db_epoch(PDO $pdo): string
{
    try {
        $v = $pdo->query("SELECT setting_value FROM site_setting WHERE setting_key = 'db_epoch' LIMIT 1")->fetchColumn();
        if ($v !== false && $v !== null && $v !== '') return 'k' . $v;
    } catch (Throwable $e) {
        // site_setting not there: fall through
    }
    try {
        $v = $pdo->query("SELECT UNIX_TIMESTAMP(CREATE_TIME) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'user'")->fetchColumn();
        if ($v) return 't' . $v;
    } catch (Throwable $e) {
        // cannot tell
    }
    return '';
}

/** Clears a session that belongs to a previous copy of the database. Call right after the session has started. */
function runya_session_guard(PDO $pdo): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) return;
    $cur = runya_db_epoch($pdo);
    if ($cur === '') return;                                   // database unreachable / unknown: leave the session alone
    $seen = $_SESSION['db_epoch'] ?? null;
    if ($seen === $cur) return;

    $_SESSION = [];                                            // sign-in, pending Google profile, pending email confirmation, CSRF ... all gone
    $_SESSION['db_epoch'] = $cur;
    if ($seen !== null) $_SESSION['db_reset'] = 1;             // the login page explains what happened (once)
    if (!headers_sent()) @session_regenerate_id(true);
}