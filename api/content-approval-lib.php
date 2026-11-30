<?php

/*
|--------------------------------------------------------------------------
| Content approval: the team asks the client to approve a post
|--------------------------------------------------------------------------
|
| Optional, post by post. Someone who may ask (canRequestContentApproval())
| clicks Request approval on a post that isn't live yet, with a note if they
| like. The client's people then see the post on content.html - even though
| it isn't published - with Approve and Request changes. Changes need a
| comment; approving takes an optional one. The team is notified either way.
|
| Each ask is a round (content_approvals), kept as the post's history: who
| asked and when, who answered, what they said. content.approval_status is
| the latest state:
|
|   NULL               never asked
|   pending            waiting for the client
|   approved           the client approved it
|   changes_requested  the client asked for changes
|   edited             approved, then the title, caption, link or images
|                      changed - the client hasn't approved what is there now
|
| Asking again is how a post moves on from changes_requested or edited.
| Approval doesn't schedule or publish anything; the team still does that.
|
| Shared by admin-content.php (staff), content-approval.php (the client's
| page) and user-content.php (the client's feed).
|
*/

require_once __DIR__ . "/db.php";
require_once __DIR__ . "/auth.php";
require_once __DIR__ . "/notify.php";
require_once __DIR__ . "/events.php";

const CONTENT_APPROVAL_PENDING = "pending";
const CONTENT_APPROVAL_APPROVED = "approved";
const CONTENT_APPROVAL_CHANGES = "changes_requested";
const CONTENT_APPROVAL_EDITED = "edited";
const CONTENT_APPROVAL_WITHDRAWN = "withdrawn";   // a round the team took back

const CONTENT_APPROVAL_NOTE_MAX = 2000;

// What the client approves: a change to any of these after approval needs approving again.
const CONTENT_APPROVAL_FIELDS = ["title", "caption", "link", "media_path", "media_paths"];

/** The approval round table and content.approval_status. sql/content_approvals.sql is the manual version. */
function ensureContentApprovalTables(PDO $pdo)
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    try {
        ensureContentColumns($pdo);
        $stmt = $pdo->query("
            SELECT COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'content' AND COLUMN_NAME = 'approval_status'
        ");
        if (!$stmt->fetchColumn()) {
            $pdo->exec("ALTER TABLE content ADD COLUMN approval_status VARCHAR(20) NULL DEFAULT NULL");
        }
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS content_approvals (
              id             INT AUTO_INCREMENT PRIMARY KEY,
              content_id     INT          NOT NULL,
              status         VARCHAR(20)  NOT NULL DEFAULT 'pending',
              prior_status   VARCHAR(20)      NULL,
              requested_by   INT          NOT NULL,
              requested_name VARCHAR(190) NOT NULL DEFAULT '',
              request_note   TEXT             NULL,
              requested_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
              answered_by    INT              NULL,
              answered_name  VARCHAR(190)     NULL,
              comment        TEXT             NULL,
              answered_at    TIMESTAMP        NULL DEFAULT NULL,
              KEY idx_content (content_id, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {
        // Read-only DB user: run sql/content_approvals.sql by hand.
    }
}

/*
|--------------------------------------------------------------------------
| Who may ask
|--------------------------------------------------------------------------
*/

/** Whether $admin is on the team of the client account named $company (admin_user_assignments). */
function isAssignedToCompany(PDO $pdo, $adminId, $company)
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM admin_user_assignments aua
        JOIN users u ON u.id = aua.user_id AND u.account_owner_id IS NULL
        WHERE aua.admin_id = ? AND u.company_name = ?
        LIMIT 1
    ");
    $stmt->execute([(int) $adminId, (string) $company]);
    return (bool) $stmt->fetchColumn();
}

/**
 * The Director, or someone both on the client's team and on the post - its
 * author or one of its teammates.
 */
function canRequestContentApproval(PDO $pdo, array $admin, array $post)
{
    if (isDirector($admin)) {
        return true;
    }
    if (trim((string) $post["client"]) === "" || !isAssignedToCompany($pdo, $admin["id"], $post["client"])) {
        return false;
    }
    if ((int) $post["created_by"] === (int) $admin["id"]) {
        return true;
    }
    $stmt = $pdo->prepare("SELECT 1 FROM content_assignees WHERE content_id = ? AND admin_id = ? LIMIT 1");
    $stmt->execute([(int) $post["id"], (int) $admin["id"]]);
    return (bool) $stmt->fetchColumn();
}

/*
|--------------------------------------------------------------------------
| Reading
|--------------------------------------------------------------------------
*/

/** Every round of the given posts, oldest first: [content_id => [round, ...]]. */
function contentApprovalRounds(PDO $pdo, array $contentIds)
{
    $ids = array_values(array_unique(array_map("intval", $contentIds)));
    if (!$ids) {
        return [];
    }
    $marks = implode(",", array_fill(0, count($ids), "?"));
    $stmt = $pdo->prepare("
        SELECT ca.*, COALESCE(a.name, ca.requested_name) AS requester, COALESCE(u.name, ca.answered_name) AS answerer
        FROM content_approvals ca
        LEFT JOIN admins a ON a.id = ca.requested_by
        LEFT JOIN users u ON u.id = ca.answered_by
        WHERE ca.content_id IN ($marks)
        ORDER BY ca.id
    ");
    $stmt->execute($ids);

    $out = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[(int) $r["content_id"]][] = [
            "id"           => (int) $r["id"],
            "status"       => (string) $r["status"],
            "requested_by" => (string) $r["requester"],
            "note"         => $r["request_note"] !== null ? (string) $r["request_note"] : null,
            "requested_at" => (string) $r["requested_at"],
            "answered_by"  => $r["answerer"] !== null ? (string) $r["answerer"] : null,
            "comment"      => $r["comment"] !== null ? (string) $r["comment"] : null,
            "answered_at"  => $r["answered_at"] !== null ? (string) $r["answered_at"] : null,
        ];
    }
    return $out;
}

/** A post's approval as the pages show it, or null when nobody ever asked. */
function contentApprovalView(array $post, array $rounds)
{
    $status = $post["approval_status"] ?? null;
    if ($status === null || $status === "") {
        return null;
    }
    return [
        "status" => (string) $status,
        // The newest first: what the page shows at the top.
        "rounds" => array_reverse(array_values(array_filter($rounds, function ($r) {
            return $r["status"] !== CONTENT_APPROVAL_WITHDRAWN;
        }))),
    ];
}

/*
|--------------------------------------------------------------------------
| The team asks, or takes it back
|--------------------------------------------------------------------------
*/

/** The post by id, with the columns approval needs. Throws 404. */
function contentForApproval(PDO $pdo, $contentId)
{
    $stmt = $pdo->prepare("SELECT id, title, client, status, created_by, approval_status FROM content WHERE id = ? LIMIT 1");
    $stmt->execute([(int) $contentId]);
    $post = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$post) {
        throw new PortalWriteError("Content not found.", 404);
    }
    return $post;
}

/**
 * Whether $admin may ask the client to approve $contentId now, with $note.
 * Returns [$post, $note, $account]; throws PortalWriteError. Changes nothing -
 * the AI tools' prepare step runs it on its own.
 */
function checkContentApprovalRequest(PDO $pdo, array $admin, $contentId, $note = "")
{
    $post = contentForApproval($pdo, $contentId);
    if (!canRequestContentApproval($pdo, $admin, $post)) {
        throw new PortalWriteError("Only the Director, or someone on this client's team and on this post, can ask the client to approve it.", 403);
    }
    if (trim((string) $post["client"]) === "") {
        throw new PortalWriteError("Pick the post's client before asking them to approve it.", 409);
    }
    if ($post["status"] === "published") {
        throw new PortalWriteError("This post is already published.", 409);
    }
    if ($post["approval_status"] === CONTENT_APPROVAL_PENDING) {
        throw new PortalWriteError("This post is already waiting for the client.", 409);
    }
    $note = trim(str_replace("\r\n", "\n", (string) $note));
    if (mb_strlen($note) > CONTENT_APPROVAL_NOTE_MAX) {
        throw new PortalWriteError("A note can be up to " . CONTENT_APPROVAL_NOTE_MAX . " characters.", 400);
    }
    $account = contentClientAccount($pdo, $post["client"]);
    if (!$account) {
        throw new PortalWriteError("This post's client has no account to approve it.", 409);
    }
    return [$post, $note, $account];
}

/**
 * Opens a round on $contentId for the client to answer. $note is optional,
 * for the client. Notifies everyone on the client's account and emails them.
 * Throws PortalWriteError.
 */
function requestContentApproval(PDO $pdo, array $admin, $contentId, $note = "")
{
    [$post, $note, $account] = checkContentApprovalRequest($pdo, $admin, $contentId, $note);

    // prior_status: where the post goes back to if the request is taken back.
    $pdo->prepare("INSERT INTO content_approvals (content_id, prior_status, requested_by, requested_name, request_note) VALUES (?, ?, ?, ?, ?)")
        ->execute([(int) $post["id"], $post["approval_status"], (int) $admin["id"], mb_substr((string) ($admin["name"] ?? ""), 0, 190), $note !== "" ? $note : null]);
    $pdo->prepare("UPDATE content SET approval_status = ? WHERE id = ?")->execute([CONTENT_APPROVAL_PENDING, (int) $post["id"]]);

    $link = "content.html?id=" . (int) $post["id"] . "#approval";
    notifyClientAccount($pdo, (int) $account["id"], NOTIFY_CONTENT_APPROVAL_REQUESTED,
        "Please review a post", (string) $post["title"], $link, "admin", (int) $admin["id"]);
    emailContentApprovalRequest($pdo, (int) $account["id"], $post, (string) ($admin["name"] ?? ""), $note);

    [, $clientId] = eventContent($pdo, $post["id"]);
    logEvent($pdo, EVENT_CONTENT_APPROVAL_REQUESTED, "content", $post["id"], $post["title"],
        "Asked " . $post["client"] . " to approve \"" . $post["title"] . "\"", $clientId);

    return CONTENT_APPROVAL_PENDING;
}

/** Whether $admin may take back the open request on $contentId. Returns the post; throws PortalWriteError. */
function checkContentApprovalWithdraw(PDO $pdo, array $admin, $contentId)
{
    $post = contentForApproval($pdo, $contentId);
    if (!canRequestContentApproval($pdo, $admin, $post)) {
        throw new PortalWriteError("Only the Director, or someone on this client's team and on this post, can take back the request.", 403);
    }
    if ($post["approval_status"] !== CONTENT_APPROVAL_PENDING) {
        throw new PortalWriteError("This post isn't waiting for the client.", 409);
    }
    return $post;
}

/** Takes back the round the client hasn't answered. The post goes back to where it was before. */
function withdrawContentApproval(PDO $pdo, array $admin, $contentId)
{
    $post = checkContentApprovalWithdraw($pdo, $admin, $contentId);
    // Back to where the post was when it was asked.
    $stmt = $pdo->prepare("SELECT prior_status FROM content_approvals WHERE content_id = ? AND status = ? ORDER BY id DESC LIMIT 1");
    $stmt->execute([(int) $post["id"], CONTENT_APPROVAL_PENDING]);
    $previous = $stmt->fetchColumn() ?: null;
    $pdo->prepare("UPDATE content_approvals SET status = ? WHERE content_id = ? AND status = ?")
        ->execute([CONTENT_APPROVAL_WITHDRAWN, (int) $post["id"], CONTENT_APPROVAL_PENDING]);
    $pdo->prepare("UPDATE content SET approval_status = ? WHERE id = ?")->execute([$previous, (int) $post["id"]]);

    [, $clientId] = eventContent($pdo, $post["id"]);
    logEvent($pdo, EVENT_CONTENT_APPROVAL_REQUESTED, "content", $post["id"], $post["title"],
        "Took back the approval request on \"" . $post["title"] . "\"", $clientId);

    return $previous;
}

/**
 * After a save: an approved post whose title, caption, link or images changed
 * is "edited" - the client approved something else. $before and $after are
 * content rows.
 */
function markContentEditedSinceApproval(PDO $pdo, array $before, array $after)
{
    if (($before["approval_status"] ?? null) !== CONTENT_APPROVAL_APPROVED) {
        return;
    }
    foreach (CONTENT_APPROVAL_FIELDS as $field) {
        if ((string) ($before[$field] ?? "") !== (string) ($after[$field] ?? "")) {
            $pdo->prepare("UPDATE content SET approval_status = ? WHERE id = ? AND approval_status = ?")
                ->execute([CONTENT_APPROVAL_EDITED, (int) $before["id"], CONTENT_APPROVAL_APPROVED]);
            return;
        }
    }
}

/*
|--------------------------------------------------------------------------
| The client answers
|--------------------------------------------------------------------------
*/

/** The approved client account whose company is $company, or null. */
function contentClientAccount(PDO $pdo, $company)
{
    $stmt = $pdo->prepare("
        SELECT id, name, company_name FROM users
        WHERE approved = 1 AND account_owner_id IS NULL AND company_name = ? AND company_name <> ''
        ORDER BY id LIMIT 1
    ");
    $stmt->execute([trim((string) $company)]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** Whether the post belongs to the client account $accountId's company. */
function contentIsForAccount(PDO $pdo, array $post, $accountId)
{
    $stmt = $pdo->prepare("SELECT company_name FROM users WHERE id = ? AND account_owner_id IS NULL");
    $stmt->execute([(int) $accountId]);
    $company = trim((string) $stmt->fetchColumn());
    return $company !== "" && strcasecmp($company, trim((string) $post["client"])) === 0;
}

/**
 * Whether $client may answer $contentId's open round. Returns [$post,
 * $comment]; throws PortalWriteError. Changes nothing.
 */
function checkContentApprovalAnswer(PDO $pdo, array $client, $contentId, $approve, $comment)
{
    $post = contentForApproval($pdo, $contentId);
    if (!contentIsForAccount($pdo, $post, $client["account_id"]) || $post["approval_status"] === null) {
        throw new PortalWriteError("Content not found.", 404);
    }
    if ($post["approval_status"] !== CONTENT_APPROVAL_PENDING) {
        throw new PortalWriteError("This post isn't waiting for your approval.", 409);
    }
    $comment = trim(str_replace("\r\n", "\n", (string) $comment));
    if (!$approve && $comment === "") {
        throw new PortalWriteError("Say what you'd like changed.", 400);
    }
    if (mb_strlen($comment) > CONTENT_APPROVAL_NOTE_MAX) {
        throw new PortalWriteError("A comment can be up to " . CONTENT_APPROVAL_NOTE_MAX . " characters.", 400);
    }
    return [$post, $comment];
}

/**
 * $client (a client principal) approves ($approve true) or asks for changes
 * in the open round of $contentId. $comment is required for changes. Notifies
 * the post's author, its teammates and whoever asked. Throws PortalWriteError.
 */
function answerContentApproval(PDO $pdo, array $client, $contentId, $approve, $comment)
{
    [$post, $comment] = checkContentApprovalAnswer($pdo, $client, $contentId, $approve, $comment);
    $status = $approve ? CONTENT_APPROVAL_APPROVED : CONTENT_APPROVAL_CHANGES;
    $stmt = $pdo->prepare("
        UPDATE content_approvals SET status = ?, answered_by = ?, answered_name = ?, comment = ?, answered_at = NOW()
        WHERE content_id = ? AND status = ?
    ");
    $stmt->execute([$status, (int) $client["id"], mb_substr((string) ($client["name"] ?? ""), 0, 190),
        $comment !== "" ? $comment : null, (int) $post["id"], CONTENT_APPROVAL_PENDING]);
    // Someone else on the account answered first.
    if ($stmt->rowCount() === 0) {
        throw new PortalWriteError("This post isn't waiting for your approval.", 409);
    }
    $pdo->prepare("UPDATE content SET approval_status = ? WHERE id = ?")->execute([$status, (int) $post["id"]]);

    $title = $approve ? "Client approved a post" : "Client asked for changes";
    $body = (string) $post["title"] . ($comment !== "" ? ": " . $comment : "");
    foreach (contentApprovalTeamIds($pdo, $post) as $adminId) {
        notify($pdo, "admin", $adminId, NOTIFY_CONTENT_APPROVAL_ANSWERED, $title, $body,
            "admin-content.html?id=" . (int) $post["id"], "user", (int) $client["id"]);
    }

    return $status;
}

/** Who hears the client's answer: the post's author, its teammates, and everyone who asked. */
function contentApprovalTeamIds(PDO $pdo, array $post)
{
    $stmt = $pdo->prepare("
        SELECT admin_id FROM content_assignees WHERE content_id = ?
        UNION SELECT requested_by FROM content_approvals WHERE content_id = ?
    ");
    $stmt->execute([(int) $post["id"], (int) $post["id"]]);
    $ids = array_map("intval", $stmt->fetchAll(PDO::FETCH_COLUMN));
    $ids[] = (int) $post["created_by"];
    return array_values(array_unique(array_filter($ids)));
}

/*
|--------------------------------------------------------------------------
| The email to the client
|--------------------------------------------------------------------------
*/

/** One email to everyone on the account. Never fails the request. */
function emailContentApprovalRequest(PDO $pdo, $accountId, array $post, $from, $note)
{
    try {
        require_once __DIR__ . "/mailer.php";
        $recipients = array_map(function ($person) {
            return ["email" => $person["email"], "name" => $person["name"]];
        }, clientAccountPeople($pdo, $accountId));
        sendPortalEmail($recipients, "Please review: " . $post["title"],
            adminEmailHtml("A post is waiting for your approval", $from . " asked you to review a post before it goes out.",
                ["Post" => $post["title"], "Note" => $note !== "" ? $note : null],
                "content.html?id=" . (int) $post["id"] . "#approval", "Review the post"));
    } catch (Throwable $e) {
        error_log("content approval email failed: " . $e->getMessage());
    }
}

/*
|--------------------------------------------------------------------------
| As api/v1 returns it (the AI tools)
|--------------------------------------------------------------------------
*/

/** A post's approval for api/v1, or null: what people typed under untrusted_content. */
function contentApprovalV1($view)
{
    if (!$view) {
        return null;
    }
    $at = function ($stamp) {
        // As the portal stores it, like v1DateTime().
        return $stamp ? substr((string) $stamp, 0, 19) : null;
    };
    return [
        "status" => $view["status"],
        "rounds" => array_map(function ($r) use ($at) {
            return [
                "status" => $r["status"],
                "requested_by" => $r["requested_by"],
                "requested_at" => $at($r["requested_at"]),
                "answered_by" => $r["answered_by"],
                "answered_at" => $at($r["answered_at"]),
                "untrusted_content" => ["note" => $r["note"], "comment" => $r["comment"]],
            ];
        }, $view["rounds"]),
    ];
}
