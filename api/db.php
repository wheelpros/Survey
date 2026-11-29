<?php

header("Content-Type: application/json");
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type, Authorization");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    exit;
}

/*
| Connection settings come from the environment - set them in Coolify's
| Environment Variables panel for this application (runtime only, not
| build time). Nothing here may hardcode them: this file is in git, and a
| password in git is a password anyone with the repo, or its history, has.
|
|   DB_HOST  DB_PORT (default 3306)  DB_NAME  DB_USER  DB_PASS
|
| getenv() first; $_SERVER as well, for hosts that hand env to PHP that way.
*/
function dbSetting($name, $default = null)
{
    $value = getenv($name);
    if ($value === false || $value === "") {
        $value = $_SERVER[$name] ?? $default;
    }
    return $value;
}

$DB_HOST = dbSetting("DB_HOST");
$DB_PORT = dbSetting("DB_PORT", "3306");
$DB_NAME = dbSetting("DB_NAME");
$DB_USER = dbSetting("DB_USER");
$DB_PASS = dbSetting("DB_PASS");

if (!$DB_HOST || !$DB_NAME || !$DB_USER || $DB_PASS === null) {
    // Names only, never values - this goes to the server log, not the page.
    error_log("db.php: missing database settings - set DB_HOST, DB_NAME, DB_USER and DB_PASS");
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

try {
    $pdo = new PDO(
        "mysql:host=$DB_HOST;port=$DB_PORT;dbname=$DB_NAME;charset=utf8mb4",
        $DB_USER,
        $DB_PASS,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
        ]
    );
} catch (PDOException $e) {
    echo json_encode([
        "success" => false,
        "message" => "Database connection failed"
    ]);
    exit;
}

/**
 * Columns backing the profile page. Added lazily so a deploy does not need a
 * manual migration step; sql/user_profile_fields.sql is the same change to run
 * by hand if the DB user is not allowed to ALTER.
 */
const USER_PROFILE_COLUMNS = [
    "company_name" => "VARCHAR(150) NULL",
    "website"      => "VARCHAR(255) NULL",
    "description"  => "TEXT NULL",
    "phone"        => "VARCHAR(50) NULL",
    "whatsapp"     => "VARCHAR(30) NULL",
];

/*
| The column in each table that says which client a row belongs to, holding
| that client's users.id. The names differ, so nothing can find them by
| looking for `user_id`: delete-client.php erases through this list.
*/
const CLIENT_TENANT_COLUMNS = [
    "surveys"                => "assigned_user_id",
    "survey_responses"       => "user_id",
    "survey_uploaded_files"  => "user_id",
    "appointments"           => "user_id",
    "projects"               => "client_id",
    "user_source_files"      => "user_id",
    "admin_user_assignments" => "user_id",
    "client_admin_notes"     => "user_id",
    "client_messages"        => "user_id",
    "client_message_reads"   => "user_id",
];

/*
| What an admin is called in the sidebar and the account popup: their job
| ("SEO Specialist"), set when the owner adds them and editable on Settings.
| An admin without one - everybody added before this - shows their name.
| sql/admin_position.sql is the manual version.
*/
const ADMIN_EXTRA_COLUMNS = [
    "position" => "VARCHAR(100) NULL",

    /* The admin's photo (uploads/avatars/), set by the Director when adding
       or editing them; shown in the admin list and the sidebar. */
    "avatar_path" => "VARCHAR(255) NULL",

    /* The department they work in (departments.id), set on the Add / Edit
       admin popup. Activity reports are planned by department, and Tracking
       filters by it. NULL: no department yet. */
    "department_id" => "INT NULL",
];

function ensureAdminColumns(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admins'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (ADMIN_EXTRA_COLUMNS as $column => $type) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec("ALTER TABLE admins ADD COLUMN `$column` $type");
            }
        }
    } catch (PDOException $e) {
        // Read-only DB user: run sql/admin_position.sql by hand.
    }
}

function ensureUserProfileColumns(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (USER_PROFILE_COLUMNS as $column => $type) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN `$column` $type");
            }
        }
    } catch (PDOException $e) {
        // Read-only DB user: the callers below fall back to empty values.
    }
}

/*
|------------------------------------------------------------------------------
| WhatsApp numbers
|------------------------------------------------------------------------------
|
| Stored in one shape and one shape only: a plus, then the country code, then
| the rest, with nothing in between - "+447911123456". That is what wa.me
| needs, and keeping the stored value canonical means no reader has to guess
| whether the number it was handed is dialable.
|
| The country code is the whole point of asking. A number saved as "07911
| 123456" tells you which country it is in only if you already know, and
| wa.me/07911123456 reaches nobody - so a value without a leading + is refused
| rather than guessed at.
|
*/

/**
 * A typed number reduced to storage form, or "" when it is not one.
 *
 * Spaces, dashes, brackets and dots are thrown away - people type them and
 * they carry no information. "00" in place of the plus is the other common way
 * to write an international number, so it is accepted and converted. What is
 * left has to be 8 to 15 digits: 15 is the most E.164 allows, and 8 is below
 * the shortest real country-code-plus-number while still refusing a local
 * number somebody forgot to prefix.
 */
function normaliseWhatsApp($value)
{
    $raw = trim((string) $value);

    if ($raw === "") {
        return "";
    }

    $cleaned = preg_replace('/[\s\-().]/', "", $raw);

    // "0044..." is "+44..." written the other way round.
    if (strpos($cleaned, "00") === 0) {
        $cleaned = "+" . substr($cleaned, 2);
    }

    if (!preg_match('/^\+([1-9][0-9]{7,14})$/', $cleaned, $m)) {
        return "";
    }

    return "+" . $m[1];
}

/**
 * The wa.me address for a stored number, or "" when there is nothing to link
 * to. wa.me wants the digits alone - no plus, no spaces.
 */
function whatsAppLink($value)
{
    $number = normaliseWhatsApp($value);

    return $number === "" ? "" : "https://wa.me/" . ltrim($number, "+");
}

/**
 * The internal note an admin keeps against a client, shown on the Details panel
 * of user-details.html and nowhere else.
 *
 * A note belongs to the admin who wrote it, and to nobody else: whoever added
 * it is the only person who reads it back. That is why it is a row per
 * (client, admin) rather than one column on `users` - two managers dealing with
 * the same client each keep their own, and neither can see or overwrite the
 * other's.
 *
 * Deliberately nowhere a client can reach: no endpoint a client logs into
 * selects this table, and the profile endpoints list their columns explicitly.
 *
 * Created lazily like everything else here; sql/client_admin_notes.sql is the
 * same change to run by hand when the DB user may not CREATE.
 */
function ensureClientNotes(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS client_admin_notes (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              user_id    INT       NOT NULL,
              admin_id   INT       NOT NULL,
              note       TEXT          NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_client_admin (user_id, admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: the callers fall back to an empty note.
        return;
    }

    migrateLegacyClientNotes($pdo);
}

/**
 * Notes written before notes had an author.
 *
 * They lived in `users.admin_notes`, where every admin could read them. There
 * is no record of who wrote each one, and the new rule needs an owner for it,
 * so they go to the account's owner: the one admin who could certainly see all
 * of them before, which makes this the only move that shows a note to nobody it
 * was not already shown to.
 *
 * The old column is left exactly as it is - nothing reads it any more, and a
 * copy is cheaper to explain than a dropped column. INSERT IGNORE and the
 * unique key make this a no-op on every request after the first, and a note the
 * owner has since cleared stays cleared because clearing keeps the row.
 */
function migrateLegacyClientNotes(PDO $pdo)
{
    try {
        $columns = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'
        ")->fetchAll(PDO::FETCH_COLUMN);

        if (!in_array("admin_notes", $columns, true)) {
            return;
        }

        $owner = $pdo->query("
            SELECT id FROM admins WHERE role = 'owner' ORDER BY id ASC LIMIT 1
        ")->fetchColumn();

        if (!$owner) {
            return;
        }

        $stmt = $pdo->prepare("
            INSERT IGNORE INTO client_admin_notes (user_id, admin_id, note)
            SELECT u.id, ?, u.admin_notes
            FROM users u
            WHERE u.admin_notes IS NOT NULL AND u.admin_notes <> ''
        ");
        $stmt->execute([(int) $owner]);

    } catch (PDOException $e) {
        // No owner row, no rights, no legacy column: nothing to carry over.
    }
}

/**
 * This admin's own note about this client, or "" when they have not written
 * one. Never anybody else's - that is the whole point of the admin_id here.
 */
function getClientNote(PDO $pdo, $userId, $adminId)
{
    ensureClientNotes($pdo);

    try {
        $stmt = $pdo->prepare("
            SELECT note FROM client_admin_notes
            WHERE user_id = ? AND admin_id = ?
            LIMIT 1
        ");
        $stmt->execute([(int) $userId, (int) $adminId]);
        $note = $stmt->fetchColumn();
    } catch (PDOException $e) {
        return "";
    }

    return $note === false || $note === null ? "" : (string) $note;
}

/**
 * Writes this admin's note about this client. Returns false when the write did
 * not happen, so the page can say so rather than report a save that never
 * landed.
 *
 * Clearing a note empties the row instead of deleting it: the row is also the
 * record that this admin has dealt with this client, and keeping it is what
 * stops a legacy note the owner cleared from being carried over again.
 */
function setClientNote(PDO $pdo, $userId, $adminId, $note)
{
    ensureClientNotes($pdo);

    $userId = (int) $userId;
    $adminId = (int) $adminId;
    $note = $note === "" ? null : $note;

    try {
        $stmt = $pdo->prepare("
            SELECT id FROM client_admin_notes
            WHERE user_id = ? AND admin_id = ?
            LIMIT 1
        ");
        $stmt->execute([$userId, $adminId]);
        $existing = $stmt->fetchColumn();

        if ($existing) {
            $save = $pdo->prepare("UPDATE client_admin_notes SET note = ? WHERE id = ?");
            $save->execute([$note, (int) $existing]);
        } else {
            $save = $pdo->prepare("
                INSERT INTO client_admin_notes (user_id, admin_id, note)
                VALUES (?, ?, ?)
            ");
            $save->execute([$userId, $adminId, $note]);
        }

        return true;

    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Site-wide settings that are one value each rather than a column on anything:
 * a key/value table, created lazily like the columns above so a deploy needs no
 * migration step. sql/site_settings.sql is the same change to run by hand.
 *
 * Only a handful of keys live here (the public website address the logo links
 * to, so far), which is why this is a table of strings and not a schema.
 *
 * The name is not always ours, though. A database that already had a
 * `site_settings` - from something else sharing the database - keeps it exactly
 * as it is, because CREATE TABLE IF NOT EXISTS on an existing table does
 * nothing at all and reports no problem. The write then fails with "Unknown
 * column 'setting_key' in 'field list'", which is the whole of that bug: the
 * table is there, the columns are not.
 *
 * So the table is chosen rather than assumed, in this order:
 *
 *   1. `site_settings`, when it is ours or is a key/value table under other
 *      column names (`key`/`value`, `name`/`value`, `option_name`/
 *      `option_value`, and a few more) whose key column is uniquely indexed -
 *      that index is what makes it a settings table rather than a table that
 *      happens to have a column called `name`.
 *   2. `app_site_settings`, ours, beside whatever holds the first name.
 *
 * Someone else's table is never altered and never written into on a guess. A
 * one-row settings table from another app usually has NOT NULL columns of its
 * own with no defaults, so adding two columns to it would buy a working schema
 * and an INSERT that still fails - hence a table of our own instead.
 */
const SITE_SETTINGS_TABLE = "site_settings";
const SITE_SETTINGS_FALLBACK_TABLE = "app_site_settings";

/* Spellings seen in the wild for the two columns, best first. The pair is
   matched independently, so a table with `name`/`setting_value` works. */
const SITE_SETTINGS_KEY_COLUMNS = [
    "setting_key", "key", "name", "option_name", "setting_name", "config_key", "skey", "k"
];

const SITE_SETTINGS_VALUE_COLUMNS = [
    "setting_value", "value", "option_value", "config_value", "setting", "val", "v"
];

/**
 * Makes sure there is somewhere to keep a setting, and returns "" when there
 * is - or why there is not, which setSiteSetting() passes on to the page.
 */
function ensureSiteSettings(PDO $pdo, $force = false)
{
    static $done = false;

    // $force re-runs this after a write has failed, so the one request that
    // actually needs the table does not give up because an earlier read in the
    // same request already used up the single attempt.
    if ($done && !$force) {
        return siteSettingsDdlError();
    }
    $done = true;

    $first = siteSettingsCreate($pdo, SITE_SETTINGS_TABLE);

    if (siteSettingsTarget($pdo, true) !== null) {
        return siteSettingsDdlError("");
    }

    // The usual name is taken by a table that cannot hold a setting. Ours goes
    // beside it rather than into it.
    $second = siteSettingsCreate($pdo, SITE_SETTINGS_FALLBACK_TABLE);

    if (siteSettingsTarget($pdo, true) !== null) {
        return siteSettingsDdlError("");
    }

    /* Nowhere to write. The reason is worth spelling out: it is either a
       database user without CREATE rights, or a `site_settings` belonging to
       something else - and those are fixed in very different places. */
    if ($second !== "") {
        return siteSettingsDdlError(
            "could not create the " . SITE_SETTINGS_FALLBACK_TABLE . " table: " . $second
        );
    }

    if ($first !== "") {
        return siteSettingsDdlError("could not create the settings table: " . $first);
    }

    return siteSettingsDdlError(
        "the site_settings table belongs to something else and " . SITE_SETTINGS_FALLBACK_TABLE
        . " was not created either"
    );
}

/**
 * CREATE TABLE IF NOT EXISTS under one name. Returns "" when the statement ran
 * - which says nothing about the table being usable, only that nothing refused
 * us - or the database's own words when it did not.
 */
function siteSettingsCreate(PDO $pdo, $table)
{
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `$table` (
                setting_key   VARCHAR(64) NOT NULL PRIMARY KEY,
                setting_value TEXT NULL,
                updated_at    TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        return "";

    } catch (PDOException $e) {
        // Usually a DB user without CREATE rights. Not fatal on its own: the
        // table may already exist, which the lookup settles.
        return $e->getMessage();
    }
}

/**
 * Where a setting actually goes, as ["table" => ..., "key" => ..., "value" =>
 * ...] - or null when neither name holds anything that can keep one.
 *
 * Worked out once per request; $refresh re-reads it after a CREATE.
 */
function siteSettingsTarget(PDO $pdo, $refresh = false)
{
    static $resolved = false;
    static $target = null;

    if ($resolved && !$refresh) {
        return $target;
    }

    $resolved = true;
    $target = null;

    foreach ([SITE_SETTINGS_TABLE, SITE_SETTINGS_FALLBACK_TABLE] as $table) {
        $columns = siteSettingsTableColumns($pdo, $table);

        if ($columns === null) {
            continue;
        }

        $target = $columns;
        break;
    }

    return $target;
}

/**
 * The key and value columns on one table, or null when it has no pair we can
 * use - the table not existing included.
 */
function siteSettingsTableColumns(PDO $pdo, $table)
{
    try {
        $stmt = $pdo->prepare("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
        ");
        $stmt->execute([$table]);
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        return null;
    }

    if (!$existing) {
        return null;
    }

    // Matched case-insensitively, the way MySQL itself treats column names.
    $lower = [];

    foreach ($existing as $name) {
        $lower[strtolower($name)] = $name;
    }

    $key = null;
    $value = null;

    foreach (SITE_SETTINGS_KEY_COLUMNS as $candidate) {
        if (isset($lower[$candidate])) {
            $key = $lower[$candidate];
            break;
        }
    }

    foreach (SITE_SETTINGS_VALUE_COLUMNS as $candidate) {
        if (isset($lower[$candidate]) && $lower[$candidate] !== $key) {
            $value = $lower[$candidate];
            break;
        }
    }

    if ($key === null || $value === null) {
        return null;
    }

    $found = ["table" => $table, "key" => $key, "value" => $value];

    // Our own shape, whichever name it is under: nothing left to check.
    if (strtolower($key) === "setting_key" && strtolower($value) === "setting_value") {
        return $found;
    }

    /* Somebody else's table. One key, one value, one row per key - and the
       thing that says so is a unique index on the key column. Without it this
       is a table that merely has a column called `name`, and a settings row
       does not belong in it. */
    return siteSettingsKeyIsUnique($pdo, $table, $key) ? $found : null;
}

/**
 * Whether $column is a unique index of its own on $table - single-column, and
 * unique rather than just indexed.
 */
function siteSettingsKeyIsUnique(PDO $pdo, $table, $column)
{
    try {
        $stmt = $pdo->prepare("
            SELECT INDEX_NAME
            FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND NON_UNIQUE = 0
            GROUP BY INDEX_NAME
            HAVING COUNT(*) = 1 AND MAX(COLUMN_NAME) = ?
            LIMIT 1
        ");
        $stmt->execute([$table, $column]);

        return (bool) $stmt->fetchColumn();

    } catch (PDOException $e) {
        return false;
    }
}

/* Remembers why a setting cannot be kept, so setSiteSetting() can say so.
   Called with an argument to store, without one to read back. */
function siteSettingsDdlError($message = null)
{
    static $error = "";

    if ($message !== null) {
        $error = $message;
    }

    return $error;
}

/**
 * One setting, or $default when the key has never been saved - and also when
 * there is nowhere to keep one, so a read-only database degrades to "unset"
 * rather than to an error.
 */
function getSiteSetting(PDO $pdo, $key, $default = "")
{
    ensureSiteSettings($pdo);

    $target = siteSettingsTarget($pdo);

    if ($target === null) {
        return $default;
    }

    try {
        $stmt = $pdo->prepare("
            SELECT `{$target["value"]}` AS setting_value
            FROM `{$target["table"]}`
            WHERE `{$target["key"]}` = ?
            LIMIT 1
        ");
        $stmt->execute([$key]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
    } catch (PDOException $e) {
        return $default;
    }

    if (!$row || $row["setting_value"] === null || $row["setting_value"] === "") {
        return $default;
    }

    return $row["setting_value"];
}

/*
| Who this portal says it is. Each install belongs to one company, so nothing
| that company's clients see may name another one - emails and pages read these,
| and a new install reads as a plain "Client Portal" until the Director fills
| them in on Settings.
*/
const PORTAL_NAME_DEFAULT = "Client Portal";

/**
 * The name in emails and page titles. $pdo is optional because the mail helpers
 * are called from many places that have no connection in hand.
 */
function portalName(?PDO $pdo = null)
{
    $pdo = $pdo ?? ($GLOBALS["pdo"] ?? null);

    return $pdo ? getSiteSetting($pdo, "portal_name", PORTAL_NAME_DEFAULT) : PORTAL_NAME_DEFAULT;
}

/**
 * What api/brand.php hands to every page, signed in or not - so display values
 * only. legal_name is the footer's "(c) ..."; it falls back to the portal name.
 */
function brandSettings(PDO $pdo)
{
    return [
        "portal_name" => portalName($pdo),
        "legal_name" => getSiteSetting($pdo, "legal_name", ""),
        "support_email" => getSiteSetting($pdo, "support_email", ""),
        "support_whatsapp" => getSiteSetting($pdo, "support_whatsapp", ""),
    ];
}

/**
 * Writes one setting. Returns false when the write did not happen, so the
 * caller can say so instead of reporting a save that never landed, and fills
 * $error with the reason - it is worth saying out loud rather than leaving the
 * page to guess.
 *
 * SELECT then UPDATE or INSERT, rather than ON DUPLICATE KEY UPDATE: the row
 * may be in a table we did not create, and the upsert would depend on an index
 * that is ours only when the table is.
 */
function setSiteSetting(PDO $pdo, $key, $value, &$error = null)
{
    $error = "";
    ensureSiteSettings($pdo);

    // Two goes: the second follows a fresh CREATE, which covers the table
    // having been dropped or never created since the last look.
    for ($attempt = 0; $attempt < 2; $attempt++) {

        $target = siteSettingsTarget($pdo);

        if ($target !== null) {
            try {
                $exists = $pdo->prepare("
                    SELECT 1 FROM `{$target["table"]}` WHERE `{$target["key"]}` = ? LIMIT 1
                ");
                $exists->execute([$key]);

                if ($exists->fetchColumn()) {
                    $stmt = $pdo->prepare("
                        UPDATE `{$target["table"]}`
                        SET `{$target["value"]}` = ?
                        WHERE `{$target["key"]}` = ?
                    ");
                    $stmt->execute([$value, $key]);
                } else {
                    $stmt = $pdo->prepare("
                        INSERT INTO `{$target["table"]}` (`{$target["key"]}`, `{$target["value"]}`)
                        VALUES (?, ?)
                    ");
                    $stmt->execute([$key, $value]);
                }

                return true;

            } catch (PDOException $e) {
                $error = $e->getMessage();
            }
        }

        if ($attempt === 0) {
            $ddl = ensureSiteSettings($pdo, true);

            // Both messages: the write's own error says what failed, the DDL
            // one usually says why the table it needed is not there.
            if ($ddl !== "") {
                $error = $error === ""
                    ? $ddl
                    : $error . " (preparing the settings table also failed: " . $ddl . ")";
                return false;
            }
        }
    }

    return false;
}

/**
 * The public website address, normalised to something a browser can follow:
 * an address typed as "wzone.london" is stored as typed but handed out as
 * "https://wzone.london", and anything that is not http(s) is handed out as an
 * empty string rather than as a link that would run when clicked.
 */
function publicWebsiteUrl(PDO $pdo)
{
    return normaliseWebUrl(getSiteSetting($pdo, "website_url", ""));
}

function normaliseWebUrl($value)
{
    $url = trim((string) $value);

    if ($url === "") {
        return "";
    }

    // A bare domain is the common way to type one; assume https for it.
    if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) {
        $url = "https://" . $url;
    }

    return preg_match('~^https?://\S+$~i', $url) ? $url : "";
}

/**
 * Columns added to `content` after the table first shipped. Same lazy approach
 * as the profile columns above; sql/content_link.sql is the manual
 * version for a DB user without ALTER rights.
 *
 * The post body carries its own alignment in the caption HTML, so there is
 * no language column - the toolbar on admin-content-form.html sets it.
 */
const CONTENT_EXTRA_COLUMNS = [
    "link"        => "VARCHAR(500) NULL",

    /* Every image on the post, in order, as a JSON array of web paths. The
       first one is also kept in media_path, which is what the thumbnails, the
       v1 API and older code read - see contentImages(). */
    "media_paths" => "TEXT NULL",

    /* Low, medium or high, with free-text notes for the team - set on the
       content form and by api/v1's content drafts, shown by get_content but
       never to the client. sql/content_priority_notes.sql is the manual
       version. */
    "priority"    => "VARCHAR(10) NOT NULL DEFAULT 'medium'",
    "notes"       => "TEXT NULL",

    /* When the team should have it done - beside priority on the form, and
       the dashboard's Due column (post_date when empty). sql/due_dates.sql
       is the manual version. */
    "due_date"    => "DATE NULL",
];

/** Longest notes one post can carry. api/admin-content.php trims to it. */
const CONTENT_NOTES_MAX = 5000;

/** Most images one post can carry. api/admin-content.php enforces it. */
const CONTENT_MAX_IMAGES = 5;

/**
 * Columns added to `surveys` after the table first shipped. Same lazy approach
 * as the content columns below; sql/survey_description.sql is the manual
 * version for a DB user without ALTER rights.
 */
const SURVEY_EXTRA_COLUMNS = [
    "description" => "TEXT NULL",
];

function ensureSurveyColumns(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'surveys'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (SURVEY_EXTRA_COLUMNS as $column => $type) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec("ALTER TABLE surveys ADD COLUMN `$column` $type");
            }
        }
    } catch (PDOException $e) {
        // Read-only DB user: the callers fall back to an empty description.
    }
}

function ensureContentColumns(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (CONTENT_EXTRA_COLUMNS as $column => $type) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec("ALTER TABLE content ADD COLUMN `$column` $type");
            }
        }
    } catch (PDOException $e) {
        // Read-only DB user: the callers fall back to the defaults.
    }

    /* The teammates a post is assigned to - see contentVisibleSql() below.
       sql/content_assignees.sql is the same table to run by hand. */
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS content_assignees (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              content_id INT       NOT NULL,
              admin_id   INT       NOT NULL,
              is_done    TINYINT(1) NOT NULL DEFAULT 0,
              done_at    DATETIME  NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_assignee (content_id, admin_id),
              KEY idx_admin (admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: run sql/content_assignees.sql by hand.
    }

    /* Each teammate ticks their own part of the post done - added after the
       table first shipped. sql/content_assignees_done.sql is the manual version. */
    try {
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_assignees'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if ($existing && !in_array("is_done", $existing, true)) {
            $pdo->exec("ALTER TABLE content_assignees ADD COLUMN is_done TINYINT(1) NOT NULL DEFAULT 0 AFTER admin_id");
        }
        if ($existing && !in_array("done_at", $existing, true)) {
            $pdo->exec("ALTER TABLE content_assignees ADD COLUMN done_at DATETIME NULL AFTER is_done");
        }

        /* The Assigned table: what each teammate does on the post, and how far
           they got - the same three statuses as a phase. is_done stays in step
           with status = 'done' for the older set_done callers. */
        if ($existing && !in_array("work_note", $existing, true)) {
            $pdo->exec("ALTER TABLE content_assignees ADD COLUMN work_note TEXT NULL");
        }
        if ($existing && !in_array("status", $existing, true)) {
            $pdo->exec("ALTER TABLE content_assignees ADD COLUMN status VARCHAR(12) NOT NULL DEFAULT 'todo'");
            $pdo->exec("UPDATE content_assignees SET status = 'done' WHERE is_done = 1");
        }
    } catch (PDOException $e) {
        // Read-only DB user: contentAssignees() reads every box as not done.
    }
}

/*
|--------------------------------------------------------------------------
| When a post reaches clients
|--------------------------------------------------------------------------
|
| Nothing moves a post from `scheduled` to `published` - there is no cron.
| The reads ask instead, the way project tasks are filtered further down: a
| scheduled post is live once its own date and time have passed.
|
| "Now" comes in as a bound parameter from PHP (contentNow()) rather than
| MySQL's NOW(), so the save in api/admin-content.php - which compares with
| PHP's clock - and every read agree on the moment, whatever time zone the
| database server keeps.
|
*/

function contentNow(): string
{
    return date("Y-m-d H:i:s");
}

/** The post's scheduled moment as SQL. Midnight when no time was set. */
function contentScheduledAtSql(string $alias = "c"): string
{
    return "TIMESTAMP({$alias}.post_date, COALESCE({$alias}.post_time, '00:00:00'))";
}

/**
 * When the post went (or goes) live: its scheduled moment, or when it was
 * created for "Publish immediately" and for posts saved without a date.
 */
function contentLiveAtSql(string $alias = "c"): string
{
    return "CASE WHEN {$alias}.publish_now = 1 OR {$alias}.post_date IS NULL
                 THEN {$alias}.created_at
                 ELSE " . contentScheduledAtSql($alias) . "
            END";
}

/** Live to clients. Binds one ? - pass contentNow(). */
function contentIsLiveSql(string $alias = "c"): string
{
    return "({$alias}.status = 'published'
             OR ({$alias}.status = 'scheduled'
                 AND {$alias}.post_date IS NOT NULL
                 AND " . contentScheduledAtSql($alias) . " <= ?))";
}

/** The status to show: a scheduled post whose time has passed reads as published. Binds one ?. */
function contentStatusSql(string $alias = "c"): string
{
    return "CASE WHEN {$alias}.status = 'scheduled'
                  AND {$alias}.post_date IS NOT NULL
                  AND " . contentScheduledAtSql($alias) . " <= ?
                 THEN 'published'
                 ELSE {$alias}.status
            END";
}

/**
 * The post's images, first one first. Rows written before a post could carry
 * more than one have only media_path, so that is the fallback.
 */
function contentImages(array $row): array
{
    $list = json_decode((string) ($row["media_paths"] ?? ""), true);

    if (is_array($list)) {
        return array_values(array_filter($list, "is_string"));
    }

    return !empty($row["media_path"]) ? [(string) $row["media_path"]] : [];
}

/** Largest image a post may carry, uploaded or fetched by URL. */
const CONTENT_IMAGE_MAX_BYTES = 3 * 1024 * 1024;

/**
 * The extension to save an image file under, or null when it is not a JPG,
 * PNG, WEBP or GIF. The type is read from the bytes, never the name. Shared
 * by the page's upload (admin-content.php) and the v1 fetch by URL
 * (content-image-fetch.php), so both let in the same files.
 */
function contentImageExtension(string $path): ?string
{
    $allowed = [
        "image/jpeg" => "jpg",
        "image/png"  => "png",
        "image/webp" => "webp",
        "image/gif"  => "gif",
    ];

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path);

    return $allowed[$mime] ?? null;
}

/*
|--------------------------------------------------------------------------
| Who sees which post
|--------------------------------------------------------------------------
|
| A post is a task. Whoever holds content.view_all (the owner and the account
| managers, unless the Director changed it) sees every post; anyone else sees
| the posts they created and the ones they were assigned to
| (content_assignees). api/admin-content.php
| and the v1 content reads all ask these, so the rule lives in one place.
|
*/

/** Roles a post can be assigned to: account managers, Super Admins and Admins. */
const CONTENT_ASSIGNEE_ROLES = ["account_manager", "super_admin", "seo_admin"];

function contentSeesAll(array $admin): bool
{
    return can($admin, "content.view_all");
}

/**
 * [sql, params] limiting `$alias` to the posts $adminId created or is
 * assigned to. Assumes ensureContentColumns() has run.
 */
function contentVisibleSql(string $alias, int $adminId): array
{
    return [
        "($alias.created_by = ? OR EXISTS (
            SELECT 1 FROM content_assignees ca
            WHERE ca.content_id = $alias.id AND ca.admin_id = ?
        ))",
        [$adminId, $adminId],
    ];
}

/**
 * The teammates on each of $contentIds:
 * content_id => [{id, name, email, role, is_done, done_at, work_note, status, avatar_path}].
 * Posts with nobody assigned are absent.
 */
function contentAssignees(PDO $pdo, array $contentIds): array
{
    $contentIds = array_values(array_unique(array_filter(array_map("intval", $contentIds))));

    if (!$contentIds) {
        return [];
    }

    $placeholders = implode(",", array_fill(0, count($contentIds), "?"));

    $select = function (string $doneColumns) use ($pdo, $placeholders, $contentIds) {
        $stmt = $pdo->prepare("
            SELECT ca.content_id, a.id, a.name, a.email, a.role, $doneColumns
            FROM content_assignees ca
            JOIN admins a ON a.id = ca.admin_id
            WHERE ca.content_id IN ($placeholders)
            ORDER BY a.name ASC
        ");
        $stmt->execute($contentIds);
        return $stmt;
    };

    ensureAdminColumns($pdo);

    try {
        $stmt = $select("ca.is_done, ca.done_at, ca.work_note, ca.status, a.avatar_path");
    } catch (PDOException $e) {
        // A table from before is_done or status, which a read-only DB user can't add.
        try {
            $stmt = $select("0 AS is_done, NULL AS done_at, NULL AS work_note, 'todo' AS status, NULL AS avatar_path");
        } catch (PDOException $e) {
            return [];
        }
    }

    $byContent = [];

    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byContent[(int) $row["content_id"]][] = [
            "id"      => (int) $row["id"],
            "name"    => (string) $row["name"],
            "email"   => (string) $row["email"],
            "role"    => (string) $row["role"],
            "is_done" => (bool) $row["is_done"],
            "done_at" => $row["done_at"] !== null ? (string) $row["done_at"] : null,
            "work_note" => (string) ($row["work_note"] ?? ""),
            "status"  => array_key_exists((string) $row["status"], TASK_ASSIGNMENT_STATUSES) ? (string) $row["status"] : "todo",
            "avatar_path" => $row["avatar_path"] ?: null,
        ];
    }

    return $byContent;
}

/**
 * Custom content types the admins add on the creation form. Kept in their own
 * table so a type added once is offered again on every later post, for every
 * admin - the built-in types stay hard-coded in the form.
 */
function ensureContentTypesTable(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS content_types (
              id          INT AUTO_INCREMENT PRIMARY KEY,
              type_id     VARCHAR(60)  NOT NULL,
              label       VARCHAR(80)  NOT NULL,
              platform    VARCHAR(60)  NOT NULL,
              category    VARCHAR(60)  NOT NULL,
              icon        VARCHAR(20)  NOT NULL DEFAULT 'plus',
              created_by  INT              NULL,
              created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_type_id (type_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // `icon` arrived after the table did; types saved before it keep the
        // generic chip until they are re-created.
        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content_types'
        ");

        if (!in_array("icon", $stmt->fetchAll(PDO::FETCH_COLUMN), true)) {
            $pdo->exec("ALTER TABLE content_types ADD COLUMN icon VARCHAR(20) NOT NULL DEFAULT 'plus'");
        }

    } catch (PDOException $e) {
        // Read-only DB user: custom types simply will not persist.
    }
}

/**
 * Slides shown beside the sign-in form on login.html. Capped at five: the
 * panel is decoration, and a longer rotation just means visitors never see
 * the later ones. sql/login_slides.sql is the same table to run by hand.
 */
const LOGIN_SLIDES_MAX = 5;

/**
 * Floor for a slide image. The panel is a full-height, half-width column -
 * around 720 x 900 CSS px on a 1440 x 900 screen - so the floor is portrait
 * too. A landscape image under this is stretched to cover the height and
 * loses most of its width to the crop. settings.html mirrors these two
 * numbers so the admin hears about it before the upload, not after.
 */
const LOGIN_SLIDE_MIN_WIDTH = 600;
const LOGIN_SLIDE_MIN_HEIGHT = 800;

function ensureLoginSlidesTable(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS login_slides (
              id          INT AUTO_INCREMENT PRIMARY KEY,
              image_path  VARCHAR(255) NOT NULL,
              title       VARCHAR(120)     NULL,
              subtitle    VARCHAR(255)     NULL,
              position    INT          NOT NULL DEFAULT 0,
              created_by  INT              NULL,
              created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY idx_position (position, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: login.html keeps the centred form.
    }
}

/**
 * Columns the calendar pages added to `appointments` after the table first
 * shipped. Same lazy approach as the profile columns above, so a deploy needs
 * no manual migration; sql/appointment_requests.sql is the version to run by
 * hand if the DB user is not allowed to ALTER.
 *
 * A row is a meeting request in one of two directions, which is what
 * `requested_by` records:
 *
 *   'admin' - an admin asked a client for time. Waits on the user.
 *   'user'  - a client asked the admin for time. Waits on an admin.
 *
 * `client` is the company_name the admin addressed, kept on the row so the
 * admin's own list still reads correctly after a user changes companies.
 */
const APPOINTMENT_EXTRA_COLUMNS = [
    "topic"        => "VARCHAR(200) NULL",
    "notes"        => "TEXT NULL",
    "requested_by" => "VARCHAR(10) NOT NULL DEFAULT 'admin'",
    "admin_id"     => "INT NULL",
    "client"       => "VARCHAR(150) NULL",
    // Appointments (sql/booking.sql): how long, in whose time zone, who a
    // guest is (no users row), how the meeting was made, and the booking
    // request it came from. Old rows leave them NULL: 30 minutes, portal zone.
    "duration_min"       => "INT NULL",
    "timezone"           => "VARCHAR(64) NULL",
    "guest_name"         => "VARCHAR(150) NULL",
    "guest_email"        => "VARCHAR(190) NULL",
    "source"             => "VARCHAR(12) NULL",
    "booking_request_id" => "INT NULL",
    "attendee_message"   => "TEXT NULL",
];

function ensureAppointmentTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        // The table predates this file on the deployed database. Creating it
        // here only matters for a fresh install.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS appointments (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              user_id    INT          NOT NULL,
              title      VARCHAR(200)     NULL,
              date       DATE         NOT NULL,
              time       TIME         NOT NULL,
              status     VARCHAR(20)  NOT NULL DEFAULT 'pending',
              created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY idx_user_date (user_id, date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        foreach (APPOINTMENT_EXTRA_COLUMNS as $column => $type) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec("ALTER TABLE appointments ADD COLUMN `$column` $type");
            }
        }

        // A guest has no users row, so user_id may be empty.
        $nullable = $pdo->query("
            SELECT IS_NULLABLE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'appointments' AND COLUMN_NAME = 'user_id'
        ")->fetchColumn();
        if ($nullable === "NO") {
            $pdo->exec("ALTER TABLE appointments MODIFY user_id INT NULL");
        }
    } catch (PDOException $e) {
        // Read-only DB user: calendar.php falls back to the base columns.
    }

    ensureBookingTables($pdo);
}

/**
 * Each staff member's bookable hours, their days off, and the booking
 * requests they send - one per client company or guest, with one link per
 * person it went to. sql/booking.sql is the same schema to run by hand.
 *
 * Times are wall-clock times in the staff member's own time zone (the
 * `timezone` column); weekly_json is {"mon":[["09:00","17:00"]], ...}.
 */
function ensureBookingTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS staff_availability (
              admin_id       INT          NOT NULL PRIMARY KEY,
              timezone       VARCHAR(64)  NOT NULL DEFAULT 'UTC',
              slot_minutes   INT          NOT NULL DEFAULT 30,
              buffer_minutes INT          NOT NULL DEFAULT 0,
              notice_hours   INT          NOT NULL DEFAULT 24,
              horizon_days   INT          NOT NULL DEFAULT 30,
              weekly_json    TEXT         NOT NULL,
              updated_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS staff_time_off (
              id        INT AUTO_INCREMENT PRIMARY KEY,
              admin_id  INT          NOT NULL,
              date_from DATE         NOT NULL,
              date_to   DATE         NOT NULL,
              label     VARCHAR(120)     NULL,
              KEY idx_admin_dates (admin_id, date_from)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS booking_requests (
              id             INT AUTO_INCREMENT PRIMARY KEY,
              admin_id       INT          NOT NULL,
              client         VARCHAR(150)     NULL,
              guest_name     VARCHAR(150)     NULL,
              guest_email    VARCHAR(190)     NULL,
              topic          VARCHAR(200) NOT NULL,
              notes          TEXT             NULL,
              duration_min   INT          NOT NULL,
              timezone       VARCHAR(64)  NOT NULL,
              window_from    DATE         NOT NULL,
              window_to      DATE         NOT NULL,
              status         VARCHAR(12)  NOT NULL DEFAULT 'open',
              appointment_id INT              NULL,
              created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY idx_admin_status (admin_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS booking_request_links (
              id                 INT AUTO_INCREMENT PRIMARY KEY,
              booking_request_id INT          NOT NULL,
              user_id            INT              NULL,
              name               VARCHAR(150)     NULL,
              email              VARCHAR(190) NOT NULL,
              token_hash         CHAR(64)     NOT NULL,
              opened_at          DATETIME         NULL,
              used_at            DATETIME         NULL,
              UNIQUE KEY uniq_token (token_hash),
              KEY idx_request (booking_request_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: booking is unavailable, meetings still load.
    }
}

/**
 * The inbox behind notifications.html and admin-notifications.html. One row
 * is one message for one recipient, and `recipient_kind` says which table
 * `recipient_id` points at - the same two-audience split calendar.php already
 * resolves tokens against.
 *
 * Fan-out happens when the event fires, not when the page is read: something
 * aimed at "every admin responsible for this client" becomes one row per
 * admin, so reading is a single indexed lookup and marking one read touches
 * nobody else. api/notify.php does the writing.
 *
 * sql/notifications.sql is the same table to run by hand.
 */
function ensureNotificationsTable(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS notifications (
              id             INT AUTO_INCREMENT PRIMARY KEY,
              recipient_kind VARCHAR(10)  NOT NULL,
              recipient_id   INT          NOT NULL,
              event_type     VARCHAR(40)  NOT NULL,
              title          VARCHAR(200) NOT NULL,
              body           VARCHAR(500)     NULL,
              link           VARCHAR(255)     NULL,
              actor_kind     VARCHAR(10)      NULL,
              actor_id       INT              NULL,
              read_at        DATETIME         NULL,
              announcement_id INT             NULL,
              created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY idx_inbox (recipient_kind, recipient_id, id),
              KEY idx_unread (recipient_kind, recipient_id, read_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: notify() stays silent and the sidebar badge never
        // appears. Nothing else on any page depends on it.
    }
}

/**
 * The Director's event log: one row per change an admin made, in the
 * browser or through the MCP. api/events.php writes it, api/admin-events.php
 * and api/v1/events.php read it.
 *
 * Who did it and what it was done to are copied in when the row is written
 * (actor_name, target_label), so a row still reads right after the admin is
 * removed or the project renamed - no foreign keys on purpose.
 *
 * sql/admin_events.sql is the same table to run by hand.
 */
function ensureAdminEventsTable(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS admin_events (
              id             BIGINT AUTO_INCREMENT PRIMARY KEY,
              actor_admin_id INT          NOT NULL,
              actor_name     VARCHAR(150) NOT NULL,
              actor_role     VARCHAR(30)  NOT NULL,
              via            VARCHAR(10)  NOT NULL DEFAULT 'web',
              action         VARCHAR(64)  NOT NULL,
              target_type    VARCHAR(30)  NOT NULL,
              target_id      INT              NULL,
              target_label   VARCHAR(200)     NULL,
              client_id      INT              NULL,
              summary        VARCHAR(500) NOT NULL,
              ip             VARCHAR(45)      NULL,
              request_id     VARCHAR(64)      NULL,
              created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              KEY idx_created (created_at),
              KEY idx_actor (actor_admin_id, id),
              KEY idx_client (client_id, id),
              KEY idx_target (target_type, target_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: logEvent() stays silent and the Event log page
        // is empty until sql/admin_events.sql is run by hand.
    }
}

/**
 * The Director's permission changes (api/permissions.php): one row per role
 * or per admin where a default was changed, nothing otherwise.
 *
 * An account manager's old inquiries_access flag becomes an inquiries.read
 * override the first time this runs. INSERT IGNORE keeps any override the
 * Director set since, and the flag is kept in step by the writes, so going
 * back to an older build still reads it right.
 *
 * sql/permissions.sql is the same to run by hand.
 */
function ensurePermissionTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS role_permissions (
              role       VARCHAR(30) NOT NULL,
              permission VARCHAR(64) NOT NULL,
              allowed    TINYINT(1)  NOT NULL,
              updated_by INT             NULL,
              updated_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (role, permission)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS admin_permission_overrides (
              admin_id   INT         NOT NULL,
              permission VARCHAR(64) NOT NULL,
              allowed    TINYINT(1)  NOT NULL,
              updated_by INT             NULL,
              updated_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
              PRIMARY KEY (admin_id, permission)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            INSERT IGNORE INTO admin_permission_overrides (admin_id, permission, allowed)
            SELECT id, 'inquiries.read', 1 FROM admins
            WHERE role = 'account_manager' AND inquiries_access = 1
        ");
    } catch (PDOException $e) {
        // Read-only DB user: every role keeps its defaults until
        // sql/permissions.sql is run by hand.
    }
}

/**
 * The announcements the owner writes by hand, plus the notifications column
 * that points back at them.
 *
 * The CREATE above only fires on a fresh install, so an existing database
 * needs the column added separately - same information_schema check
 * ensureContentColumns() uses. Callers get both from this one function.
 *
 * sql/announcements.sql is the same table to run by hand.
 */
function ensureAnnouncementsTable(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    ensureNotificationsTable($pdo);

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS announcements (
              id                  INT AUTO_INCREMENT PRIMARY KEY,
              audience            VARCHAR(10)  NOT NULL,
              title               VARCHAR(200) NOT NULL,
              body                TEXT             NULL,
              event_date          DATE             NULL,
              image_path          VARCHAR(255)     NULL,
              created_by_admin_id INT              NULL,
              created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

        if (!in_array("announcement_id", $existing, true)) {
            $pdo->exec("ALTER TABLE notifications ADD COLUMN announcement_id INT NULL");
        }
    } catch (PDOException $e) {
        // Read-only DB user: announcements cannot be written and the reader
        // below treats every row as an ordinary notification.
    }
}

/**
 * Team forms: forms the Director (or anyone holding team_forms.send) sends
 * to other admins, who each fill one in and send it back. Kept apart from
 * surveys on purpose - a survey always belongs to one client.
 *
 *   team_forms            the form itself
 *   team_form_questions   same shape as survey_questions
 *   team_form_recipients  who got it, and whether they have answered
 *   team_form_answers     one row per question per person
 *
 * Plus notifications.team_form_id, pointing back at the form.
 * sql/team_forms.sql is the same to run by hand.
 */
function ensureTeamFormTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    ensureNotificationsTable($pdo);

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS team_forms (
              id                  INT AUTO_INCREMENT PRIMARY KEY,
              title               VARCHAR(200) NOT NULL,
              description         TEXT             NULL,
              due_date            DATE             NULL,
              status              VARCHAR(10)  NOT NULL DEFAULT 'open',
              target_roles        VARCHAR(100)     NULL,
              created_by_admin_id INT          NOT NULL,
              created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              closed_at           DATETIME         NULL,
              KEY idx_sender (created_by_admin_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS team_form_questions (
              id               INT AUTO_INCREMENT PRIMARY KEY,
              form_id          INT          NOT NULL,
              question_text    TEXT         NOT NULL,
              question_type    VARCHAR(20)  NOT NULL DEFAULT 'input',
              required         TINYINT(1)   NOT NULL DEFAULT 1,
              sort_order       INT          NOT NULL DEFAULT 0,
              chips            TEXT             NULL,
              max_file_size_mb INT              NULL,
              KEY idx_form (form_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS team_form_recipients (
              form_id      INT         NOT NULL,
              admin_id     INT         NOT NULL,
              status       VARCHAR(10) NOT NULL DEFAULT 'pending',
              submitted_at DATETIME        NULL,
              PRIMARY KEY (form_id, admin_id),
              KEY idx_admin (admin_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS team_form_answers (
              id             INT AUTO_INCREMENT PRIMARY KEY,
              form_id        INT  NOT NULL,
              admin_id       INT  NOT NULL,
              question_id    INT  NOT NULL,
              question_label TEXT NOT NULL,
              answer         TEXT     NULL,
              file_path      VARCHAR(255) NULL,
              file_type      VARCHAR(100) NULL,
              KEY idx_person (form_id, admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $stmt = $pdo->query("
            SELECT COLUMN_NAME
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'notifications'
        ");
        if (!in_array("team_form_id", $stmt->fetchAll(PDO::FETCH_COLUMN), true)) {
            $pdo->exec("ALTER TABLE notifications ADD COLUMN team_form_id INT NULL");
        }
    } catch (PDOException $e) {
        // Read-only DB user: team forms cannot be sent; the endpoint says so.
    }
}

/**
 * The departments admins are grouped by (Settings > Departments). Archiving
 * one hides it from new choices; admins and reports already in it keep it.
 * sql/departments.sql is the same to run by hand.
 */
function ensureDepartmentsTable(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    ensureAdminColumns($pdo);

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS departments (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              name       VARCHAR(80) NOT NULL,
              active     TINYINT(1)  NOT NULL DEFAULT 1,
              created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uq_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: run sql/departments.sql by hand.
    }
}

/**
 * Activity reports (api/activity-report-lib.php has the rules):
 *
 *   daily_reports                    a person's activities, planned by
 *                                    someone (or themselves), sent by them
 *                                    with an end-of-day note; any number a day
 *   daily_report_reviewers           who reviews each one: the planner, or the
 *                                    people picked for your own report
 *   daily_report_activities          the day's activities; the latest review
 *                                    of each sits on its row
 *   daily_report_activity_reviews    earlier reviews of an activity (history)
 *   daily_report_templates           reusable activity lists (JSON)
 *
 * Files are attachments with owner_type 'daily_report'. sql/activity_reports.sql
 * is the same to run by hand.
 */
function ensureDailyReportTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    ensureDepartmentsTable($pdo);
    ensureNotificationsTable($pdo);

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS daily_reports (
              id                INT AUTO_INCREMENT PRIMARY KEY,
              admin_id          INT          NOT NULL,
              created_by        INT          NOT NULL,
              reviewer_admin_id INT              NULL,
              department_id     INT              NULL,
              template_id       INT              NULL,
              report_date       DATE         NOT NULL,
              status            VARCHAR(10)  NOT NULL DEFAULT 'planned',
              started           TINYINT(1)   NOT NULL DEFAULT 0,
              reviewer_note     TEXT             NULL,
              reviewed_by       INT              NULL,
              reviewed_at       DATETIME         NULL,
              submitted_at      DATETIME         NULL,
              created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at        DATETIME         NULL,
              KEY idx_person_day (admin_id, report_date),
              KEY idx_date (report_date),
              KEY idx_reviewer (reviewer_admin_id, status),
              KEY idx_created_by (created_by)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS daily_report_activities (
              id              INT AUTO_INCREMENT PRIMARY KEY,
              report_id       INT          NOT NULL,
              sort_order      INT          NOT NULL DEFAULT 0,
              title           VARCHAR(200) NOT NULL,
              description     TEXT             NULL,
              origin          VARCHAR(10)  NOT NULL DEFAULT 'planned',
              count_unit      VARCHAR(30)      NULL,
              count_value     INT              NULL,
              status          VARCHAR(12)  NOT NULL DEFAULT 'todo',
              outcome         TEXT             NULL,
              done_at         DATETIME         NULL,
              review_state    VARCHAR(10)      NULL,
              review_feedback TEXT             NULL,
              reviewed_by     INT              NULL,
              reviewed_at     DATETIME         NULL,
              KEY idx_report (report_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS daily_report_activity_reviews (
              id          INT AUTO_INCREMENT PRIMARY KEY,
              activity_id INT         NOT NULL,
              state       VARCHAR(10) NOT NULL,
              feedback    TEXT            NULL,
              reviewed_by INT         NOT NULL,
              reviewed_at DATETIME    NOT NULL,
              KEY idx_activity (activity_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS daily_report_templates (
              id                INT AUTO_INCREMENT PRIMARY KEY,
              name              VARCHAR(80)  NOT NULL,
              created_by        INT          NOT NULL,
              department_id     INT              NULL,
              reviewer_admin_id INT              NULL,
              activities        TEXT         NOT NULL,
              active            TINYINT(1)   NOT NULL DEFAULT 1,
              created_at        TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at        DATETIME         NULL,
              KEY idx_active (active, name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Who sees and reviews a report: the planner, or - for your own -
        // the people you picked. Any one of them completes the review.
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS daily_report_reviewers (
              report_id INT NOT NULL,
              admin_id  INT NOT NULL,
              PRIMARY KEY (report_id, admin_id),
              KEY idx_admin (admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $stmt = $pdo->query("
            SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_reports'
        ");
        $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);
        foreach (DAILY_REPORT_EXTRA_COLUMNS as $column => $type) {
            if (!in_array($column, $existing, true)) {
                $pdo->exec("ALTER TABLE daily_reports ADD COLUMN `$column` $type");
            }
        }

        // One report a day used to be a unique key; any number is allowed now.
        // Swapped in one ALTER so (admin_id, report_date) stays indexed throughout.
        $stmt = $pdo->query("
            SELECT INDEX_NAME FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'daily_reports'
              AND INDEX_NAME IN ('uq_person_day', 'idx_person_day')
        ");
        $indexes = array_unique($stmt->fetchAll(PDO::FETCH_COLUMN));
        $changes = [];
        if (in_array("uq_person_day", $indexes, true)) {
            $changes[] = "DROP INDEX uq_person_day";
        }
        if (!in_array("idx_person_day", $indexes, true)) {
            $changes[] = "ADD KEY idx_person_day (admin_id, report_date)";
        }
        if ($changes) {
            $pdo->exec("ALTER TABLE daily_reports " . implode(", ", $changes));
        }

        // Reports from before the reviewers table: their one reviewer. Runs
        // until every report has a row, then finds nothing to copy.
        $pdo->exec("
            INSERT IGNORE INTO daily_report_reviewers (report_id, admin_id)
            SELECT r.id, r.reviewer_admin_id FROM daily_reports r
            WHERE r.reviewer_admin_id IS NOT NULL
              AND NOT EXISTS (SELECT 1 FROM daily_report_reviewers x WHERE x.report_id = r.id)
        ");
    } catch (PDOException $e) {
        // Read-only DB user: run sql/activity_reports.sql by hand. The endpoints
        // answer "Activity reports aren't set up yet" until then.
    }
}

/* Added after the first release: the report's title, given when it's planned,
   then the end of the day, filled in by the author: what's left, what's next,
   and anything they need help with (with how urgent it is). */
const DAILY_REPORT_EXTRA_COLUMNS = [
    "title"              => "VARCHAR(150) NULL",
    "outstanding"        => "TEXT NULL",
    "priorities"         => "TEXT NULL",
    "challenges"         => "TEXT NULL",
    "challenge_priority" => "VARCHAR(6) NULL",
];

/**
 * Project Management: projects, the task updates published against them, and
 * the admins working on them. sql/projects.sql is the same three tables to run
 * by hand, and carries the long explanation of why `status` and the stat-card
 * buckets are separate things.
 *
 * All three ship together because none is useful alone, so one ensure covers
 * the lot - unlike the appointment/notification pair, which arrived separately.
 */

const PROJECT_EXTRA_COLUMNS = [
    "image_path" => "VARCHAR(255) NULL",
];

const PROJECT_TASK_EXTRA_COLUMNS = [
    "scheduled_time"     => "TIME NULL",

    /* Stamped the first time a task is announced to the client, by the hook at
       the end of api/project-tasks.php's POST branch. It is what makes that
       notification fire exactly once - comparing the old status with the new
       one would re-announce the task on every later edit. */
    "client_notified_at" => "DATETIME NULL",

    /* The Phase and Edit Phase pages: a free-text stage ("Planning"), the role
       the phase calls for, and the priority and notes the team works from -
       the same pair content carries. None of it is shown to the client.
       sql/project_task_phases.sql is the manual version. */
    "phase_label"        => "VARCHAR(80) NULL",
    "role"               => "VARCHAR(80) NULL",
    "priority"           => "VARCHAR(10) NOT NULL DEFAULT 'medium'",
    "notes"              => "TEXT NULL",

    /* Up to five images beside the cover, shown on the phase page only -
       a JSON list, the same shape as content.media_paths. */
    "gallery_paths"      => "TEXT NULL",

    /* When the team should have it done - beside priority on the form, and
       the dashboard's Due column (scheduled_date when empty).
       sql/due_dates.sql is the manual version. */
    "due_date"           => "DATE NULL",
];

/* A phase's priority, the same three content uses. */
const TASK_PRIORITIES = ["low", "medium", "high"];

/* Where one person's assignment on a phase stands. The admin dashboard's
   "My status" select and the Assigned table both read these. */
const TASK_ASSIGNMENT_STATUSES = [
    "todo"        => "To do",
    "in_progress" => "In progress",
    "done"        => "Done",
];

/*
|--------------------------------------------------------------------------
| The vocabularies, and when a task is live
|--------------------------------------------------------------------------
|
| These three live beside ensureProjectTables() rather than in the endpoint
| that first needed them, because api/projects.php, api/project-tasks.php and
| api/user-projects.php all read them and none can require_once another -
| each runs its own auth block at top level and exits.
|
| A drifted copy of PROJECT_TYPES would be a cosmetic bug. A drifted copy of
| TASK_IS_LIVE_SQL would be a silent disclosure: the client page would start
| showing drafts, with nothing failing.
|
| Both vocabularies are stored as VARCHAR and validated in PHP rather than as
| an ENUM, so adding a type or a phase never needs an ALTER the database user
| may not have. The same precedent as content.content_type. The pages render
| their selects from what the endpoints return, so a new entry here appears
| everywhere at once.
|
*/

const PROJECT_TYPES = [
    "survey"     => "Survey",
    "research"   => "Research",
    "campaign"   => "Campaign",
    "audit"      => "Audit",
    "consulting" => "Consulting",
    "other"      => "Other",
];

/* Only 'completed' changes any arithmetic - the rest are labels. There is
   deliberately no 'on_hold' or 'cancelled': every project must land in exactly
   one of the three stat-card buckets or the four numbers stop adding up. */
const PROJECT_STATUSES = [
    "planning"  => "Planning Phase",
    "active"    => "In Progress",
    "review"    => "In Review",
    "completed" => "Completed",
];

/*
| The bucket every stat card counts, computed once in SQL so no page re-derives
| the rule in JS and drifts from the cards. Shared by the admin's projects.php
| and the client's user-projects.php, whose lists label each row with it.
| Assumes the projects table is aliased `p`.
*/
const PROJECT_BUCKET_SQL = "
    CASE
        WHEN p.status = 'completed'    THEN 'completed'
        WHEN p.start_date > CURDATE()  THEN 'upcoming'
        ELSE 'active'
    END
";

/*
| Nothing runs on a schedule in this codebase, so a future-dated task is not
| moved from scheduled to live by a cron - the read is filtered instead, and
| this is the one predicate that does it.
|
| The admin grid shows every task and needs the answer as a column, so
| api/projects.php and api/project-tasks.php select it AS is_live. The client
| endpoint puts the same expression in its WHERE and never returns it: there,
| a task that is not live simply does not exist.
|
| Assumes the project_tasks table is aliased `t`.
*/

const TASK_IS_LIVE_SQL = "
    (
        t.status = 'published'
        AND (t.scheduled_date IS NULL OR t.scheduled_date <= CURDATE())
    )
";

function ensureProjectTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS projects (
              id                       INT AUTO_INCREMENT PRIMARY KEY,
              client_id                INT              NOT NULL,
              title                    VARCHAR(200)     NOT NULL,
              description              TEXT                 NULL,
              project_type             VARCHAR(60)      NOT NULL DEFAULT 'survey',
              start_date               DATE             NOT NULL,
              end_date                 DATE             NOT NULL,
              progress                 TINYINT UNSIGNED NOT NULL DEFAULT 0,
              status                   VARCHAR(20)      NOT NULL DEFAULT 'planning',
              image_path               VARCHAR(255)         NULL,
              account_manager_admin_id INT                  NULL,
              created_by_admin_id      INT                  NULL,
              created_at               TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at               TIMESTAMP        NOT NULL DEFAULT CURRENT_TIMESTAMP
                                                             ON UPDATE CURRENT_TIMESTAMP,
              KEY idx_client       (client_id),
              KEY idx_manager      (account_manager_admin_id),
              KEY idx_status_dates (status, start_date),
              KEY idx_type         (project_type)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS project_tasks (
              id                  INT AUTO_INCREMENT PRIMARY KEY,
              project_id          INT          NOT NULL,
              title               VARCHAR(200) NOT NULL,
              link                VARCHAR(500)     NULL,
              description         TEXT             NULL,
              orientation         ENUM('horizontal','vertical') NOT NULL DEFAULT 'horizontal',
              image_path          VARCHAR(255)     NULL,
              scheduled_date      DATE             NULL,
              scheduled_time      TIME             NULL,
              is_complete         TINYINT(1)   NOT NULL DEFAULT 0,
              status              VARCHAR(20)  NOT NULL DEFAULT 'draft',
              created_by_admin_id INT              NULL,
              created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
                                                    ON UPDATE CURRENT_TIMESTAMP,
              KEY idx_project          (project_id, id),
              KEY idx_project_schedule (project_id, scheduled_date),
              KEY idx_author           (created_by_admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS project_members (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              project_id INT       NOT NULL,
              admin_id   INT       NOT NULL,
              created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_member (project_id, admin_id),
              KEY idx_admin (admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        /* The teammates on a phase, each ticking their own box done - the
           project-task twin of content_assignees. */
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS project_task_teammates (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              task_id    INT        NOT NULL,
              admin_id   INT        NOT NULL,
              is_done    TINYINT(1) NOT NULL DEFAULT 0,
              done_at    DATETIME       NULL,
              created_at TIMESTAMP  NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_teammate (task_id, admin_id),
              KEY idx_admin (admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        /* Who worked on a phase, what they did and how far they got: the
           Assigned table, and the rows of the admin dashboard's My tasks. */
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS project_task_assignments (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              task_id    INT         NOT NULL,
              admin_id   INT         NOT NULL,
              work_note  TEXT            NULL,
              status     VARCHAR(12) NOT NULL DEFAULT 'todo',
              created_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP
                                              ON UPDATE CURRENT_TIMESTAMP,
              KEY idx_task  (task_id),
              KEY idx_admin (admin_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Columns added after a database was first built from an early draft.
        $tables = [
            "projects"      => PROJECT_EXTRA_COLUMNS,
            "project_tasks" => PROJECT_TASK_EXTRA_COLUMNS,
        ];

        foreach ($tables as $table => $columns) {

            $stmt = $pdo->prepare("
                SELECT COLUMN_NAME
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            ");
            $stmt->execute([$table]);
            $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($columns as $column => $type) {
                if (!in_array($column, $existing, true)) {
                    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $type");
                }
            }
        }

        /* One assignment per person per phase: the Assigned table only offers
           the phase's teammates, each once. A table from before keeps each
           person's latest row. */
        $stmt = $pdo->query("
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'project_task_assignments'
              AND INDEX_NAME = 'uniq_assignment'
            LIMIT 1
        ");
        if (!$stmt->fetchColumn()) {
            $pdo->exec("
                DELETE s FROM project_task_assignments s
                JOIN project_task_assignments newer
                  ON newer.task_id = s.task_id AND newer.admin_id = s.admin_id AND newer.id > s.id
            ");
            $pdo->exec("ALTER TABLE project_task_assignments ADD UNIQUE KEY uniq_assignment (task_id, admin_id)");
        }
    } catch (PDOException $e) {
        // Read-only DB user: the endpoints below fail on the first query with
        // their own message rather than dying here.
    }
}

/**
 * Inquiries: the consultation forms handed out as one-off links, the answers
 * that come back, and the fields that shape both.
 *
 *   inquiries               one consultation template
 *   inquiry_fields          the questions on it
 *   inquiry_invites         one row per submission, kept for the audit trail
 *   inquiry_responses       one submission against one invite
 *   inquiry_response_answers  the answer to one field of one submission
 *
 * The five tables predate this function - they were created by hand - so the
 * CREATEs below only matter for a fresh install. What does run against the
 * deployed database is the column check underneath: `slug`, `status` and
 * `account_manager_admin_id` all arrived with the redesign.
 *
 * sql/inquiries.sql is the same thing to run by hand, and carries the note
 * about links that expired on the old 24-hour timer.
 */

const INQUIRY_FIELD_EXTRA_COLUMNS = [
    /* The options offered by a 'choice' or 'select' question, one per line.
       Newline-separated rather than JSON because that is exactly how they are
       typed on the form, and nothing else ever reads them apart.

       Neither type can be created any more - the form builder offers short
       answer and paragraph only - but the column stays for the questions
       written before that, which still render on the public page. */
    "options" => "TEXT NULL",
];

const INQUIRY_EXTRA_COLUMNS = [
    /* The readable half of a public link: inquiry.html?name=<slug>&token=<invite>.
       Derived from the title in PHP (slugifyInquiryTitle in
       api/admin-inquiries.php), unique, and re-derived whenever the title
       changes - so a link copied under an old title stops resolving. */
    "slug"                     => "VARCHAR(200) NULL",

    /* 'active' | 'inactive'. The only switch that closes a link now that
       nothing expires on a clock. */
    "status"                   => "VARCHAR(20) NOT NULL DEFAULT 'active'",

    /* Whose consultation this is. Points at admins.id, role account_manager. */
    "account_manager_admin_id" => "INT NULL",

    /* The admin's own handle for this inquiry - a job number, a client code,
       whatever they file it under. It is shown on the list and on the details
       page and deliberately never reaches the public form: it is how the
       office refers to the inquiry, not how the person answering it does. */
    "reference"                => "VARCHAR(100) NULL",
];

const INQUIRY_RESPONSE_EXTRA_COLUMNS = [
    /* Where a submission came from: 'web' for inquiry.html, 'mcp' for an AI
       assistant going through the MCP server (api/inquiry-submit.php). NULL
       on rows written before anyone recorded it - all of those were 'web'. */
    "source"         => "VARCHAR(20) NULL",

    /* The MCP server's idempotency key, sha256 of the confirmation token the
       person approved. Unique, so sending the same confirmed submission twice
       - a retry after a timeout, say - stores it once. Always NULL for 'web'. */
    "submission_key" => "CHAR(64) NULL",
];

function ensureInquiryTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inquiries (
              id                       INT AUTO_INCREMENT PRIMARY KEY,
              title                    VARCHAR(200) NOT NULL,
              intro_text               TEXT             NULL,
              slug                     VARCHAR(200)     NULL,
              status                   VARCHAR(20)  NOT NULL DEFAULT 'active',
              account_manager_admin_id INT              NULL,
              reference                VARCHAR(100)     NULL,
              created_by_admin_id      INT              NULL,
              created_at               TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_slug (slug),
              KEY idx_manager (account_manager_admin_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inquiry_fields (
              id          INT AUTO_INCREMENT PRIMARY KEY,
              inquiry_id  INT          NOT NULL,
              field_label VARCHAR(200) NOT NULL,
              field_type  VARCHAR(20)  NOT NULL DEFAULT 'input',
              options     TEXT             NULL,
              required    TINYINT(1)   NOT NULL DEFAULT 1,
              sort_order  INT          NOT NULL DEFAULT 0,
              KEY idx_inquiry (inquiry_id, sort_order)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        /* `expires_at` is kept for the rows written before links stopped
           expiring. Nothing sets it any more - createInvite() inserts NULL. */
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inquiry_invites (
              id         INT AUTO_INCREMENT PRIMARY KEY,
              inquiry_id INT          NOT NULL,
              slug       VARCHAR(64)  NOT NULL,
              status     VARCHAR(20)  NOT NULL DEFAULT 'pending',
              expires_at DATETIME         NULL,
              created_at TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_invite_slug (slug),
              KEY idx_inquiry_status (inquiry_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inquiry_responses (
              id           INT AUTO_INCREMENT PRIMARY KEY,
              inquiry_id   INT       NOT NULL,
              invite_id    INT       NOT NULL,
              submitted_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              source         VARCHAR(20) NULL,
              submission_key CHAR(64)    NULL,
              KEY idx_inquiry (inquiry_id, submitted_at),
              KEY idx_invite (invite_id),
              UNIQUE KEY uniq_submission_key (submission_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inquiry_response_answers (
              id          INT AUTO_INCREMENT PRIMARY KEY,
              response_id INT  NOT NULL,
              field_id    INT  NOT NULL,
              answer_text TEXT     NULL,
              KEY idx_response (response_id),
              KEY idx_field (field_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");

        // Columns added to tables that already existed.
        $tables = [
            "inquiries"         => INQUIRY_EXTRA_COLUMNS,
            "inquiry_fields"    => INQUIRY_FIELD_EXTRA_COLUMNS,
            "inquiry_responses" => INQUIRY_RESPONSE_EXTRA_COLUMNS,
        ];

        foreach ($tables as $table => $columns) {

            $stmt = $pdo->prepare("
                SELECT COLUMN_NAME
                FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
            ");
            $stmt->execute([$table]);
            $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

            foreach ($columns as $column => $type) {
                if (!in_array($column, $existing, true)) {
                    $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $type");
                }
            }
        }

        /* The idempotency guarantee is the unique index, not the column -
           checked on its own so a run that added the column but died before
           the index still gets it next time. */
        $indexStmt = $pdo->query("
            SELECT 1 FROM information_schema.STATISTICS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'inquiry_responses'
              AND INDEX_NAME = 'uniq_submission_key'
            LIMIT 1
        ");
        if (!$indexStmt->fetchColumn()) {
            $pdo->exec("ALTER TABLE inquiry_responses ADD UNIQUE KEY uniq_submission_key (submission_key)");
        }
    } catch (PDOException $e) {
        // Read-only DB user: the endpoints fail on their own first query with
        // their own message rather than dying here.
    }
}

/*
|--------------------------------------------------------------------------
| Shared by the browser endpoints and api/v1
|--------------------------------------------------------------------------
|
| Rules that used to be copied endpoint by endpoint, now that the AI-facing
| api/v1 needs them too. A third copy would be one more place for a rule to
| drift - and with projectScopeSql() a drifted copy is a silent disclosure.
*/

/**
 * A write refused for a reason the caller can be told: bad input (422), not
 * yours (403), gone (404), already decided (409). Thrown by the shared write
 * functions (survey-writes.php, meeting-writes.php, task-writes.php...) so the
 * browser endpoint and api/v1 can each answer in their own shape.
 */
class PortalWriteError extends RuntimeException
{
    public $status;

    public function __construct($message, $status = 422)
    {
        parent::__construct($message);
        $this->status = (int) $status;
    }
}

/**
 * Which projects an admin may see, as SQL on `projects p`: the owner all of
 * them; anyone else the projects of clients assigned to them, the ones they
 * manage, and the ones they are a member of. Returns [$sql, $params], with
 * "" for no restriction. projects.php, project-tasks.php and api/v1 all use
 * this one.
 */
function projectScopeSql(array $actor)
{
    if (can($actor, "projects.view_all")) {
        return ["", []];
    }

    $actorId = (int) $actor["id"];

    // Being named manager counts only while they may be one (audit W-09).
    $asManager = can($actor, PROJECT_MANAGER_PERMISSION);

    $sql = "(
            p.client_id IN (
                SELECT user_id FROM admin_user_assignments WHERE admin_id = ?
            )"
        . ($asManager ? "
         OR p.account_manager_admin_id = ?" : "") . "
         OR p.id IN (
                SELECT project_id FROM project_members WHERE admin_id = ?
            )
    )";

    return [$sql, $asManager ? [$actorId, $actorId, $actorId] : [$actorId, $actorId]];
}

/*
 * A project's manager (projects.account_manager_admin_id) gets its access,
 * its edit rights and its drafts only while they hold this key. A role
 * change or the Director switching it off ends that at once, whatever the
 * row still says (audit W-09).
 */
const PROJECT_MANAGER_PERMISSION = "projects.be_manager";

/** Whether $actor is $project's manager, and still allowed to be. */
function isProjectManager(array $actor, array $project)
{
    return (int) ($project["account_manager_admin_id"] ?? 0) === (int) $actor["id"]
        && (int) $actor["id"] > 0
        && can($actor, PROJECT_MANAGER_PERMISSION);
}

/**
 * Whether $actor sees every draft phase of $project (one projectScopeSql()
 * already lets them open): tasks.see_drafts, or managing the project.
 * Everyone else sees the published phases plus their own drafts. The one
 * rule for the phase list and a single phase, in the browser and api/v1.
 */
function seesEveryPhaseDraft(array $actor, array $project)
{
    return can($actor, "tasks.see_drafts") || isProjectManager($actor, $project);
}

/** Whether $actor may read $task, a phase of $project, under that draft rule. */
function canSeePhase(array $actor, array $project, array $task)
{
    return ($task["status"] ?? "") !== "draft"
        || (int) ($task["created_by_admin_id"] ?? 0) === (int) $actor["id"]
        || seesEveryPhaseDraft($actor, $project);
}

/**
 * A link that is printed as an href (content posts, project tasks): http(s)
 * only, so javascript: and data: never reach a page. A bare domain gets
 * https:// in front. Returns the link, null for none, or throws.
 */
function normalisePortalLink($link)
{
    $link = trim((string) $link);

    if ($link === "") {
        return null;
    }

    if (mb_strlen($link) > 500) {
        throw new PortalWriteError("Link must be 500 characters or fewer.");
    }

    if (!preg_match('#^https?://#i', $link)) {
        $link = "https://" . ltrim($link, "/");
    }

    if (!filter_var($link, FILTER_VALIDATE_URL)) {
        throw new PortalWriteError("Enter a valid link, e.g. https://example.com");
    }

    return $link;
}

// can() and the permission catalog - most callers of the helpers above need them.
require_once __DIR__ . "/permissions.php";
/**
 * Direct messages between admins - admin-messages.html, through
 * api/admin-messages.php.
 *
 * One conversation per pair of admins: the two ids are stored smaller first
 * (admin_low, admin_high) under a unique key, so "Sam to Amy" and "Amy to
 * Sam" are always the same row. Each side's read marker is the id of the
 * last message they have seen; unread is everything after it that the other
 * person sent.
 *
 * Private by design: only the two admins in a conversation ever read it -
 * the Director included - and nothing about it reaches notifications or the
 * MCP.
 *
 * sql/admin_messages.sql is the same tables to run by hand.
 */
function ensureAdminMessageTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS admin_conversations (
              id                INT AUTO_INCREMENT PRIMARY KEY,
              admin_low         INT       NOT NULL,
              admin_high        INT       NOT NULL,
              low_last_read_id  BIGINT    NOT NULL DEFAULT 0,
              high_last_read_id BIGINT    NOT NULL DEFAULT 0,
              last_message_id   BIGINT    NOT NULL DEFAULT 0,
              created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              updated_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              UNIQUE KEY uniq_pair (admin_low, admin_high),
              KEY idx_low (admin_low, updated_at),
              KEY idx_high (admin_high, updated_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS admin_messages (
              id              BIGINT AUTO_INCREMENT PRIMARY KEY,
              conversation_id INT       NOT NULL,
              sender_id       INT       NOT NULL,
              body            TEXT      NOT NULL,
              created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
              edited_at       TIMESTAMP     NULL DEFAULT NULL,
              deleted_at      TIMESTAMP     NULL DEFAULT NULL,
              KEY idx_conversation (conversation_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        ensureMessageEditColumns($pdo, "admin_messages");
    } catch (PDOException $e) {
        // Read-only DB user: run sql/admin_messages.sql by hand. Until then
        // the Messages page says it can't load.
    }
}

/*
| A message can be edited or deleted by its sender for a few minutes
| (api/message-edits.php): when, if ever, each happened. Added to tables made
| before that existed; the CREATE TABLEs above and below carry them already.
*/
const MESSAGE_EDIT_COLUMNS = [
    "edited_at"  => "TIMESTAMP NULL DEFAULT NULL",
    "deleted_at" => "TIMESTAMP NULL DEFAULT NULL",
];

function ensureMessageEditColumns(PDO $pdo, $table)
{
    $stmt = $pdo->prepare("
        SELECT COLUMN_NAME
        FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
    ");
    $stmt->execute([$table]);
    $existing = $stmt->fetchAll(PDO::FETCH_COLUMN);

    foreach (MESSAGE_EDIT_COLUMNS as $column => $type) {
        if (!in_array($column, $existing, true)) {
            $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $type");
        }
    }
}

/*
| A client account's chats: with its account managers, and with the Director
| (api/client-message-writes.php), told apart by channel ('team', 'director').
| The messages hang straight off the account's id
| (user_id, the owner's users.id) - delete-client.php and the account merge find
| them by that column like every other client table. Each person's read
| marker, and how far they have been emailed, is a row of client_message_reads.
| sql/client_messages.sql is the manual version.
*/
/** The channel columns, for tables made when an account had one chat: everything there is the team chat. */
function ensureClientChatChannels(PDO $pdo)
{
    $stmt = $pdo->prepare("
        SELECT TABLE_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'channel'
          AND TABLE_NAME IN ('client_messages', 'client_message_reads')
    ");
    $stmt->execute();
    $done = $stmt->fetchAll(PDO::FETCH_COLUMN);

    if (!in_array("client_messages", $done, true)) {
        $pdo->exec("ALTER TABLE client_messages ADD COLUMN channel VARCHAR(10) NOT NULL DEFAULT 'team' AFTER user_id, ADD KEY idx_chat (user_id, channel, id)");
    }
    if (!in_array("client_message_reads", $done, true)) {
        $pdo->exec("ALTER TABLE client_message_reads ADD COLUMN channel VARCHAR(10) NOT NULL DEFAULT 'team' AFTER user_id, DROP PRIMARY KEY, ADD PRIMARY KEY (user_id, channel, reader_kind, reader_id)");
    }
}

function ensureClientMessageTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS client_messages (
              id          BIGINT AUTO_INCREMENT PRIMARY KEY,
              user_id     INT         NOT NULL,
              channel     VARCHAR(10) NOT NULL DEFAULT 'team',
              sender_kind VARCHAR(10) NOT NULL,
              sender_id   INT         NOT NULL,
              sender_name VARCHAR(190) NOT NULL DEFAULT '',
              body        TEXT        NOT NULL,
              created_at  TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
              edited_at   TIMESTAMP       NULL DEFAULT NULL,
              deleted_at  TIMESTAMP       NULL DEFAULT NULL,
              KEY idx_account (user_id, id),
              KEY idx_chat (user_id, channel, id),
              KEY idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS client_message_reads (
              user_id          INT         NOT NULL,
              channel          VARCHAR(10) NOT NULL DEFAULT 'team',
              reader_kind      VARCHAR(10) NOT NULL,
              reader_id        INT         NOT NULL,
              last_read_id     BIGINT      NOT NULL DEFAULT 0,
              emailed_up_to_id BIGINT      NOT NULL DEFAULT 0,
              PRIMARY KEY (user_id, channel, reader_kind, reader_id),
              KEY idx_reader (reader_kind, reader_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS client_message_jobs (
              name   VARCHAR(40) NOT NULL PRIMARY KEY,
              ran_at TIMESTAMP   NOT NULL DEFAULT '2000-01-01 00:00:00'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("INSERT IGNORE INTO client_message_jobs (name) VALUES ('email_sweep')");
        ensureMessageEditColumns($pdo, "client_messages");
        ensureClientChatChannels($pdo);
    } catch (PDOException $e) {
        // Read-only DB user: run sql/client_messages.sql by hand.
    }
}

/*
| Client teams. Run here rather than endpoint by endpoint because every client
| lookup and every staff client list reads these columns. The test runner calls
| it itself, after it has rebuilt the tables.
*/
require_once __DIR__ . "/client-account.php";

if (PHP_SAPI !== "cli") {
    ensureClientTeamSchema($pdo);
}
