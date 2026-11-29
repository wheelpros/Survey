<?php

/*
| GET  me/messages.php?chat=&cursor=&limit=   my_messages
| POST me/messages.php {"read": true, "chat": "team"}   mark_my_messages_read
|
| The client's own chats - messages.html. chat is "team" (the default), the
| chat with their account managers, or "director", the Director's chat, a 404
| until the Director has written first. Newest first, page by page, with who
| the chat is with and which chats the client has. With no account manager
| assigned, the team chat can be read but not written in.
| Sending goes through prepare/confirm (send_my_message in ../_writes.php).
|
| The account comes from the token: a client only ever reaches their own
| account's chats. The rules are client-message-writes.php's. Message bodies
| were typed by people, so they come back under untrusted_content.
*/

require_once __DIR__ . "/_me.php";
require_once __DIR__ . "/../../client-message-writes.php";

ensureAdminColumns($pdo);
ensureClientMessageTables($pdo);

$in = $_SERVER["REQUEST_METHOD"] === "POST" ? json_decode(file_get_contents("php://input"), true) : null;
$channel = is_array($in) ? ($in["chat"] ?? CLIENT_CHAT_TEAM) : ($_GET["chat"] ?? CLIENT_CHAT_TEAM);
if (!in_array($channel, CLIENT_CHAT_CHANNELS, true)) {
    v1Error(422, "invalid_parameter", "chat must be team or director.");
}

try {
    $account = openClientChat($pdo, $p, null, $channel);
} catch (PortalWriteError $e) {
    v1Error($e->status, "not_found", $e->getMessage());
}

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    v1RequireScope($p, "self:write");
    if (!is_array($in) || ($in["read"] ?? null) !== true) {
        v1Error(422, "invalid_parameter", "Send read: true.");
    }
    markClientChatRead($pdo, $p, $account);
    v1Reply(200, ["marked" => true, "unread_count" => clientMessageUnreadCount($pdo, $p)]);
}

v1RequireMethod("GET");
v1RequireScope($p, "self:read");

$limit = v1Limit();
$page = v1Page(clientChatNewestFirst($pdo, $account, v1IdCursor(), $limit), $limit, function ($m) {
    return [(int) $m["id"]];
}, function ($m) use ($p) {
    return clientMessageV1Item($m, $p);
});

$team = clientChatTeam($pdo, $account["id"], $channel);
$teamRead = max(array_merge([0], array_column(clientChatSeenBy($pdo, $p, $account), "last_read_id")));
$chats = [];
foreach (clientUnreadByChannel($pdo, $p) as $name => $unread) {
    $chats[] = ["chat" => $name, "unread" => $unread];
}

v1Reply(200, array_merge([
    "chat" => $channel,
    "chats" => $chats,
    // Who this chat is with: the account managers, or the Director.
    "with" => array_map(function ($a) {
        return ["id" => (int) $a["id"], "name" => (string) $a["name"], "position" => v1NullableString($a["position"] ?? null)];
    }, $team),
    "can_send" => (bool) $team,
], $page, [
    "unread_count" => clientMessageUnreadCount($pdo, $p),
    // The newest message the other side has seen; yours up to it show as Seen.
    "team_last_read_id" => (int) $teamRead,
]));
