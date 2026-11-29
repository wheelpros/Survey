<?php

/*
| Content approval - required by run.php after content-tenant, whose
| contentSave() it uses.
|
|   1. Who may ask: the Director, or someone on the client's team who is on
|      the post (its author or a teammate). Nobody else.
|   2. The client sees the post waiting for them on content.html, never on
|      the Dashboard's or Forms' lists, and only their own company's.
|   3. Asking for changes needs a comment; the team hears the answer.
|   4. Asking again, approving, then an edit: approved becomes edited.
|   5. Taking a request back returns the post to where it was.
|   6. Not for a published post, nor one without a client; deleting the post
|      deletes its rounds.
*/

require_once $root . "/api/content-approval-lib.php";

ensureContentApprovalTables($pdo);

// Everything this module notifies goes again at the end, ids and all: later modules seed fixed ids.
$approvalNotesFrom = (int) one($pdo, "SELECT COALESCE(MAX(id), 0) AS n FROM notifications")["n"];

seed($pdo, "content", [
    ["id" => 9900, "title" => "Approval reel", "client" => "Acme Ltd", "content_type" => "videos", "type_label" => "Videos",
     "status" => "draft", "created_by" => 2, "caption" => "<p>First cut</p>"],
    ["id" => 9901, "title" => "Beta approval", "client" => "Beta Co", "content_type" => "articles", "type_label" => "Articles",
     "status" => "draft", "created_by" => 3],
    ["id" => 9902, "title" => "No client yet", "content_type" => "articles", "type_label" => "Articles",
     "status" => "draft", "created_by" => 1],
]);
seed($pdo, "content_assignees", [["content_id" => 9900, "admin_id" => 5]]);
$pdo->exec("UPDATE users SET session_token = 'tok-bob' WHERE id = 11");

function approvalAsk($token, $id, $note = "")
{
    return post("api/admin-content.php", $token, ["action" => "request_approval", "content_id" => $id, "note" => $note], [], true);
}

function approvalWithdraw($token, $id)
{
    return post("api/admin-content.php", $token, ["action" => "withdraw_approval", "content_id" => $id], [], true);
}

function approvalAnswer($token, $id, $decision, $comment = "")
{
    return post("api/content-approval.php", $token, ["id" => $id, "decision" => $decision, "comment" => $comment]);
}

/** The client's feed: [id => row], with or without the approval posts. */
function approvalFeed($token, $withApproval)
{
    [, $r] = pageGet("api/user-content.php" . ($withApproval ? "?approval=1" : ""), $token);
    return array_column($r["content"] ?? [], null, "id");
}

$approvalState = function ($id) use ($pdo) {
    return one($pdo, "SELECT approval_status FROM content WHERE id = " . (int) $id)["approval_status"];
};
$approvalNotes = function ($kind, $id, $type) use ($pdo) {
    return (int) one($pdo, "SELECT COUNT(*) AS n FROM notifications WHERE recipient_kind = '$kind' AND recipient_id = " . (int) $id
        . " AND event_type = '$type'")["n"];
};

// ── 1. Who may ask ─────────────────────────────────────────────────────

check("approval: the client doesn't see a draft nobody asked about", !isset(approvalFeed($alice = "tok-client", true)[9900]));

foreach (["an account manager on Acme but not on the post" => $am, "an account manager on neither" => $am2] as $who => $token) {
    [$status] = approvalAsk($token, 9900);
    check("approval: $who can't ask", $status === 403, "HTTP $status");
}
[$status] = approvalAsk($am, 9901);
check("approval: the author who isn't on the client's team can't either", $status === 403, "HTTP $status");
check("approval: nothing was asked", $approvalState(9900) === null && $approvalState(9901) === null);

[$status, $r] = approvalAsk($sa, 9900, "Friday's reel - the first cut");
check("approval: the author on the client's team asks", $status === 200 && ($r["approval"]["status"] ?? null) === "pending"
    && ($r["approval"]["rounds"][0]["note"] ?? null) === "Friday's reel - the first cut", "HTTP $status " . json_encode($r));
$note = one($pdo, "SELECT title, body, link FROM notifications WHERE recipient_kind = 'user' AND recipient_id = 10 AND event_type = 'content_approval_requested' ORDER BY id DESC LIMIT 1");
check("approval: Alice is told, with a link straight to the approval", $note && $note["body"] === "Approval reel"
    && $note["link"] === "content.html?id=9900#approval", json_encode($note));
check("approval: it is in Tracking",
    (int) one($pdo, "SELECT COUNT(*) AS n FROM admin_events WHERE action = 'content.approval_requested' AND target_id = 9900")["n"] === 1);
[$status] = approvalAsk($sa, 9900);
check("approval: not twice while it waits", $status === 409, "HTTP $status");

[, $r] = pageGet("api/admin-content.php?id=9900", $seo);
check("approval: a teammate on the post sees it waiting, and may ask", ($r["content"]["approval"]["status"] ?? null) === "pending"
    && ($r["content"]["can_request_approval"] ?? null) === true, json_encode($r["content"] ?? $r));
[, $r] = pageGet("api/admin-content.php?id=9900", $am);
check("approval: an account manager not on it may not", ($r["content"]["can_request_approval"] ?? null) === false, json_encode($r["content"] ?? $r));
[, $r] = pageGet("api/admin-content.php", $sa);
$row = array_column($r["content"] ?? [], null, "id")[9900] ?? [];
check("approval: the list has the state for the grid", ($row["approval_status"] ?? null) === "pending", json_encode($row));

// ── 2. The client's view ───────────────────────────────────────────────

$feed = approvalFeed($alice, true);
check("approval: content.html has the post, not yet live", ($feed[9900]["status"] ?? null) === "approval"
    && $feed[9900]["approval"]["status"] === "pending" && $feed[9900]["approval"]["rounds"][0]["requested_by"] === "Sam", json_encode($feed[9900] ?? null));
check("approval: live posts carry no approval", array_key_exists("approval", $feed[303] ?? []) && $feed[303]["approval"] === null, json_encode($feed[303] ?? null));
check("approval: the Dashboard's and Forms' list stays live posts only", !isset(approvalFeed($alice, false)[9900]));
check("approval: another client never sees it", !isset(approvalFeed("tok-bob", true)[9900]));
[$status] = approvalAnswer("tok-bob", 9900, "approve");
check("approval: nor can answer it", $status === 404, "HTTP $status");
[$status] = approvalAnswer($am, 9900, "approve");
check("approval: staff can't answer for the client", $status === 403, "HTTP $status");

// ── 3. Changes, with a comment ─────────────────────────────────────────

[$status, $r] = approvalAnswer($alice, 9900, "changes");
check("approval: changes need a comment", $status === 400 && $approvalState(9900) === "pending", "HTTP $status " . json_encode($r));
[$status, $r] = approvalAnswer($alice, 9900, "maybe");
check("approval: only approve or changes", $status === 400, "HTTP $status");
$before = [$approvalNotes("admin", 2, "content_approval_answered"), $approvalNotes("admin", 5, "content_approval_answered"), $approvalNotes("admin", 3, "content_approval_answered")];
[$status, $r] = approvalAnswer($alice, 9900, "changes", "Use the second photo, and a shorter caption");
check("approval: Alice asks for changes", $status === 200 && $r["approval"]["status"] === "changes_requested"
    && $r["approval"]["rounds"][0]["answered_by"] === "Alice" && $r["approval"]["rounds"][0]["comment"] === "Use the second photo, and a shorter caption",
    "HTTP $status " . json_encode($r));
check("approval: the author and the teammate are told, nobody else",
    $approvalNotes("admin", 2, "content_approval_answered") === $before[0] + 1 && $approvalNotes("admin", 5, "content_approval_answered") === $before[1] + 1
    && $approvalNotes("admin", 3, "content_approval_answered") === $before[2]);
[$status] = approvalAnswer($alice, 9900, "approve");
check("approval: an answered round can't be answered again", $status === 409, "HTTP $status");
check("approval: she still sees the post and what she said", (approvalFeed($alice, true)[9900]["approval"]["status"] ?? null) === "changes_requested");

// ── 4. Again, approved, then edited ────────────────────────────────────

[$status] = approvalAsk($seo, 9900, "Second photo now");
check("approval: the teammate asks again", $status === 200 && $approvalState(9900) === "pending", "HTTP $status");
[$status, $r] = approvalAnswer($alice, 9900, "approve");
check("approval: Alice approves, no comment needed", $status === 200 && $r["approval"]["status"] === "approved"
    && count($r["approval"]["rounds"]) === 2 && $r["approval"]["rounds"][0]["comment"] === null, "HTTP $status " . json_encode($r));

markContentEditedSinceApproval($pdo, ["id" => 9900, "approval_status" => "approved", "title" => "Approval reel", "caption" => "<p>x</p>"],
    ["title" => "Approval reel", "caption" => "<p>x</p>"]);
check("approval: a save that changes nothing she sees keeps it approved", $approvalState(9900) === "approved");

[$status, $r] = contentSave($sa, ["id" => 9900, "title" => "Approval reel", "client" => "Acme Ltd", "status" => "draft", "caption" => "<p>Second cut</p>"]);
check("approval: changing the caption after she approved makes it edited", ($r["success"] ?? false) && $approvalState(9900) === "edited",
    "HTTP $status " . json_encode($r));

// ── 5. Taking it back ──────────────────────────────────────────────────

approvalAsk($owner, 9900);
[$status, $r] = approvalWithdraw($sa, 9900);
check("approval: taken back, it is edited again, as before", $status === 200 && $approvalState(9900) === "edited"
    && ($r["approval"]["status"] ?? null) === "edited", "HTTP $status " . json_encode($r));
check("approval: the round taken back isn't in the history", count($r["approval"]["rounds"]) === 2, json_encode($r));
[$status] = approvalWithdraw($sa, 9900);
check("approval: nothing to take back now", $status === 409, "HTTP $status");
[$status] = approvalWithdraw($am, 9900);
check("approval: nor for someone who couldn't ask", $status === 403, "HTTP $status");

// ── 6. Not for these ───────────────────────────────────────────────────

[$status] = approvalAsk($owner, 303);
check("approval: not for a published post", $status === 409, "HTTP $status");
[$status] = approvalAsk($owner, 9902);
check("approval: not for a post with no client", $status === 409, "HTTP $status");
[$status] = approvalAsk($owner, 99999);
check("approval: not for a post that doesn't exist", $status === 404, "HTTP $status");

@file_get_contents("http://127.0.0.1:$port/api/admin-content.php?id=9900", false, stream_context_create([
    "http" => ["method" => "DELETE", "header" => "Authorization: Bearer $owner", "ignore_errors" => true, "timeout" => 20],
]));
check("approval: deleting the post deletes its rounds",
    (int) one($pdo, "SELECT COUNT(*) AS n FROM content_approvals WHERE content_id = 9900")["n"] === 0
    && !one($pdo, "SELECT id FROM content WHERE id = 9900"));

// Leave the other modules the seed they expect.
$pdo->exec("DELETE FROM content WHERE id IN (9900, 9901, 9902)");
$pdo->exec("DELETE FROM content_assignees WHERE content_id IN (9900, 9901, 9902)");
$pdo->exec("DELETE FROM content_approvals");
$pdo->exec("DELETE FROM notifications WHERE id > " . $approvalNotesFrom);
$pdo->exec("ALTER TABLE notifications AUTO_INCREMENT = 1");
$pdo->exec("UPDATE users SET session_token = NULL WHERE id = 11");
