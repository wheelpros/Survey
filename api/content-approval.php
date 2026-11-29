<?php

/*
|--------------------------------------------------------------------------
| The client answers a request to approve a post (content.html)
|--------------------------------------------------------------------------
|
|   POST {"id": 12, "decision": "approve", "comment": "Looks great"}
|   POST {"id": 12, "decision": "changes", "comment": "Use the second photo"}
|
| Anyone on the client's account, on a browser session; only for a post of
| their own company that is waiting for them. A comment is required to ask
| for changes. The rules are content-approval-lib.php's.
|
*/

header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

require_once "db.php";
require_once "auth.php";
require_once "content-approval-lib.php";

function reply($success, $message = "", $extra = [], $status = 200)
{
    http_response_code($status);
    echo json_encode(array_merge(["success" => $success, "message" => $message], $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

$p = currentPrincipal($pdo);
if (!$p) {
    reply(false, "Unauthorized token", [], 401);
}
if ($p["kind"] !== "user" || $p["via"] !== "session") {
    reply(false, "Only the client answers here.", [], 403);
}
if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    reply(false, "Send a POST.", [], 405);
}

ensureContentApprovalTables($pdo);
ensureNotificationsTable($pdo);

$input = json_decode(file_get_contents("php://input"), true) ?: [];
$decision = (string) ($input["decision"] ?? "");
if (!in_array($decision, ["approve", "changes"], true)) {
    reply(false, "decision must be approve or changes.", [], 400);
}

try {
    $status = answerContentApproval($pdo, $p, (int) ($input["id"] ?? 0), $decision === "approve", (string) ($input["comment"] ?? ""));
} catch (PortalWriteError $e) {
    reply(false, $e->getMessage(), [], $e->status);
}

$rounds = contentApprovalRounds($pdo, [(int) $input["id"]]);
reply(true, $decision === "approve" ? "Thanks - you approved this post." : "Thanks - the team will make your changes.", [
    "approval" => contentApprovalView(["approval_status" => $status], $rounds[(int) $input["id"]] ?? []),
]);
