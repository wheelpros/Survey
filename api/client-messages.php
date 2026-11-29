<?php

/*
|--------------------------------------------------------------------------
| Messages for a client: their account's chats with its team
|--------------------------------------------------------------------------
|
| Backs messages.html and the client sidebar badge (assets/messages-badge.js).
|
|   GET  ?action=thread[&chat=][&after=|before=][&since=]  a chat, who is in it, who has read what
|   GET  ?action=count                     my unread total and newest incoming id, for the badge
|   POST {"action":"send","chat":"team","body":"..."}
|   POST {"action":"edit","chat":"team","id":5,"body":"..."}   my own message, for 5 minutes
|   POST {"action":"delete","chat":"team","id":5}              likewise
|   POST {"action":"read","chat":"team"}
|
| chat is "team" (the default) - the account managers - or "director", the
| Director's chat, which is "not found" until the Director has written first.
| Every thread reply lists the chats the client has ("chats"), with their
| unread counts, so the page knows when the Director's appears.
|
| A thread reply carries "clock", the server's time; a poll sends it back as
| since= and gets "changed" - the messages edited or deleted since - along
| with the new ones (message-edits.php).
|
| A client on a browser session only, and only their own account's chats - the
| account comes from the session, never from the request. Staff open the same
| chat from admin-messages.php; a client's AI connection through
| api/v1/me/messages.php. The rules are client-message-writes.php's.
|
| Like the staff page, the page polls ?action=thread&after= every few seconds
| while it is open. Every count check may also run the email sweep for
| messages left unread (runClientMessageSweep()), after the reply has gone.
|
*/

header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

require_once "db.php";
require_once "auth.php";
require_once "client-message-writes.php";

function reply($success, $message = "", $extra = [], $status = 200)
{
    http_response_code($status);
    echo json_encode(
        array_merge(["success" => $success, "message" => $message], $extra),
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

$p = currentPrincipal($pdo);

if (!$p) {
    reply(false, "Unauthorized token", [], 401);
}

if ($p["kind"] !== "user" || $p["via"] !== "session") {
    reply(false, "This is the client's Messages page.", [], 403);
}

// DDL commits implicitly, so before anything else.
ensureAdminColumns($pdo);
ensureClientMessageTables($pdo);

$input = json_decode(file_get_contents("php://input"), true) ?: [];
$action = $_GET["action"] ?? $input["action"] ?? "";
$channel = (string) ($_GET["chat"] ?? $input["chat"] ?? CLIENT_CHAT_TEAM);

try {
    $account = openClientChat($pdo, $p, null, $action === "count" ? CLIENT_CHAT_TEAM : $channel);
} catch (PortalWriteError $e) {
    reply(false, $e->getMessage(), [], $e->status);
}

if ($action === "count") {
    runClientMessageSweep($pdo);
    reply(true, "", [
        "unread" => clientMessageUnreadCount($pdo, $p),
        "latest_id" => clientMessageLatestIncoming($pdo, $p),
    ]);
}

if ($action === "thread") {
    $team = clientChatTeam($pdo, $account["id"], $account["channel"]);
    $clock = messageClock($pdo);
    $after = (int) ($_GET["after"] ?? 0);
    [$rows, $hasOlder] = clientChatMessages($pdo, $account, $after, (int) ($_GET["before"] ?? 0));
    $changed = $after > 0 && (int) ($_GET["since"] ?? 0) > 0 ? clientChatChanged($pdo, $account, $after, (int) $_GET["since"]) : [];
    $director = directorChatStarted($pdo, $account["id"]) ? clientChatDirector($pdo) : null;
    $row = function ($m) use ($p) {
        return clientMessageRow($m, $p);
    };

    $chats = [];
    foreach (clientUnreadByChannel($pdo, $p) as $name => $unread) {
        $chats[] = ["chat" => $name, "unread" => $unread];
    }

    reply(true, "", [
        "chat" => $account["channel"],
        "chats" => $chats,
        // The account managers, or the Director: who this chat is with.
        "managers" => array_map("clientChatManagerRow", $team),
        // The Director, once they have written to this client - null until then.
        "director" => $director ? clientChatManagerRow($director) : null,
        "can_send" => (bool) $team,
        "messages" => array_map($row, $rows),
        "changed" => array_map($row, $changed),
        "clock" => $clock,
        "has_older" => $hasOlder,
        "seen_by" => clientChatSeenBy($pdo, $p, $account),
    ]);
}

if ($_SERVER["REQUEST_METHOD"] !== "POST") {
    reply(false, "Unknown action", [], 400);
}

if ($action === "read") {
    markClientChatRead($pdo, $p, $account);
    reply(true, "", ["unread" => clientMessageUnreadCount($pdo, $p)]);
}

if ($action === "edit" || $action === "delete") {
    try {
        $row = changeClientMessage($pdo, $p, $account, $input["id"] ?? 0, $action === "edit" ? (string) ($input["body"] ?? "") : null);
    } catch (PortalWriteError $e) {
        reply(false, $e->getMessage(), [], $e->status);
    }
    reply(true, "", ["message_row" => clientMessageRow($row, $p)]);
}

if ($action === "send") {
    try {
        $row = sendClientMessage($pdo, $p, $account, $input["body"] ?? "");
    } catch (PortalWriteError $e) {
        reply(false, $e->getMessage(), [], $e->status);
    }
    reply(true, "", ["message_row" => clientMessageRow($row, $p)]);
}

reply(false, "Unknown action", [], 400);
