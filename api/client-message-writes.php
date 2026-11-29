<?php

/*
|--------------------------------------------------------------------------
| Client messages: a client account's chats with its team
|--------------------------------------------------------------------------
|
| Used by api/client-messages.php (the client's page), api/admin-messages.php
| (the Clients tab of the staff page) and api/v1 (the MCP), so a message is
| checked, rate limited and stored the same way from all three.
|
| A client account has up to two chats, told apart by client_messages.channel:
|
|   team      with its account managers - the admins on the client's team
|             today (admin_user_assignments) who hold "Write to clients in
|             Messages" (messages.clients - Account Managers unless the
|             Director changes it in Settings > Permissions). With none
|             assigned, the client can read the chat but not write in it.
|   director  with the Director. The Director starts it: the client doesn't
|             see it, and can't write in it, until the Director has sent the
|             first message (directorChatStarted()).
|
| On the client's side, everyone on the account (the owner and the teammates
| they invited) reads and writes both. Each chat is private to the people in
| it: the Director never sees the account managers' chat, the account
| managers never see the Director's, and nobody else on the staff side - a
| super admin or admin on the same client - reaches either. A chat that isn't
| the caller's is "not found", the same as a missing one.
|
| An admin is only ever on one side of the two: the Director in the director
| chat of every client, an account manager in the team chat of the clients
| they manage (clientChatChannelOf()). So staff calls name the client, never
| the channel.
|
| The team chat belongs to the account, not to the people in it: a new
| account manager reads the whole history, one taken off the team loses it
| at once.
|
| Text only, like the staff chat. Nothing a message says reaches Tracking or
| the notifications inbox. The one other way out is the email: someone with a
| message from the other side still unread after 15 minutes is emailed once,
| and not again until they have opened the chat (clientMessageEmailSweep()).
|
| The caller has run ensureAdminColumns() and ensureClientMessageTables()
| before any of this (DDL commits implicitly).
|
*/

require_once __DIR__ . "/db.php";
require_once __DIR__ . "/rate-limit.php";
require_once __DIR__ . "/permissions.php";
require_once __DIR__ . "/message-edits.php";

const CLIENT_MESSAGE_MAX_CHARS = 2000;
const CLIENT_MESSAGE_PAGE_SIZE = 50;
const CLIENT_MESSAGE_EMAIL_AFTER = 900;      // seconds unread before an email
const CLIENT_MESSAGE_EMAIL_WINDOW_DAYS = 7;  // older messages never email
const CLIENT_MESSAGE_SWEEP_EVERY = 60;       // seconds between email sweeps

// client_messages.channel
const CLIENT_CHAT_TEAM = "team";
const CLIENT_CHAT_DIRECTOR = "director";
const CLIENT_CHAT_CHANNELS = [CLIENT_CHAT_TEAM, CLIENT_CHAT_DIRECTOR];

const CLIENT_CHAT_NOT_FOUND = "No client chat with that id among the clients you manage.";
const CLIENT_CHAT_NO_MANAGER = "Your account manager hasn't been assigned yet. You can send messages once they have.";
const CLIENT_CHAT_NO_DIRECTOR = "The Director hasn't written to you. You can reply once they have.";

// sender_kind of a note the portal writes into a chat (the handover), not a person.
const CLIENT_MESSAGE_SYSTEM = "system";

/*
|--------------------------------------------------------------------------
| Who is in a chat
|--------------------------------------------------------------------------
*/

/** The account's owner row while it is an approved account, or null. */
function clientChatAccount(PDO $pdo, $accountId)
{
    $stmt = $pdo->prepare("
        SELECT id, name, email, company_name, profile_image
        FROM users
        WHERE id = ? AND approved = 1 AND account_owner_id IS NULL
        LIMIT 1
    ");
    $stmt->execute([(int) $accountId]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

const CLIENT_CHAT_PERMISSION = "messages.clients";

/**
 * Every admin who can be on the team side of a client chat they are
 * assigned to: the active admins holding messages.clients. Never the
 * Director, who holds every permission and has a chat of their own.
 */
function clientChatWriterIds(PDO $pdo)
{
    $admins = $pdo->query("
        SELECT id, role FROM admins WHERE role <> 'owner' AND (active IS NULL OR active = 1)
    ")->fetchAll(PDO::FETCH_ASSOC);
    $ids = [];
    foreach ($admins as $admin) {
        if (can(["kind" => "admin", "id" => (int) $admin["id"], "role" => $admin["role"]], CLIENT_CHAT_PERMISSION, $pdo)) {
            $ids[] = (int) $admin["id"];
        }
    }
    return $ids;
}

/** "a.id IN (...)" for the writers above, or a clause nothing matches. */
function clientChatWriterClause(PDO $pdo, $column = "a.id")
{
    $ids = clientChatWriterIds($pdo);
    return $ids ? "$column IN (" . implode(",", $ids) . ")" : "1 = 0";
}

/** The active account managers on the account's team, by name. */
function clientChatManagers(PDO $pdo, $accountId)
{
    $stmt = $pdo->prepare("
        SELECT a.id, a.name, a.email, a.position, a.avatar_path
        FROM admin_user_assignments aua
        JOIN admins a ON a.id = aua.admin_id
        WHERE aua.user_id = ? AND " . clientChatWriterClause($pdo) . "
        GROUP BY a.id, a.name, a.email, a.position, a.avatar_path
        ORDER BY a.name, a.id
    ");
    $stmt->execute([(int) $accountId]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** The Director while their account is active. */
function clientChatDirector(PDO $pdo)
{
    $row = $pdo->query("
        SELECT id, name, email, position, avatar_path FROM admins
        WHERE role = 'owner' AND (active IS NULL OR active = 1)
        ORDER BY id LIMIT 1
    ")->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * The staff side of one chat today: the account managers for the team chat,
 * the Director for theirs. Who is emailed, and whose reading counts as "Seen".
 */
function clientChatTeam(PDO $pdo, $accountId, $channel = CLIENT_CHAT_TEAM)
{
    if ($channel === CLIENT_CHAT_DIRECTOR) {
        $director = clientChatDirector($pdo);
        return $director ? [$director] : [];
    }
    return clientChatManagers($pdo, $accountId);
}

/** Whether the Director has written in the account's director chat - until then the client has no such chat. */
function directorChatStarted(PDO $pdo, $accountId)
{
    $stmt = $pdo->prepare("
        SELECT 1 FROM client_messages WHERE user_id = ? AND channel = ? AND sender_kind = 'admin' LIMIT 1
    ");
    $stmt->execute([(int) $accountId, CLIENT_CHAT_DIRECTOR]);
    return (bool) $stmt->fetchColumn();
}

/** The channels the client sees: the team chat, and the Director's once it has started. */
function clientChannelsFor(PDO $pdo, $accountId)
{
    return directorChatStarted($pdo, $accountId) ? CLIENT_CHAT_CHANNELS : [CLIENT_CHAT_TEAM];
}

/** Everyone on the client's side who can sign in: the owner and teammates. */
function clientChatPeople(PDO $pdo, $accountId)
{
    return clientAccountPeople($pdo, $accountId);
}

/** The one chat of a client's an admin can be in: the Director's own, or the team chat. */
function clientChatChannelOf(array $admin)
{
    return isDirector($admin) ? CLIENT_CHAT_DIRECTOR : CLIENT_CHAT_TEAM;
}

/**
 * The accounts whose chat this admin is in: the ones they are account
 * manager of, and for the Director every client. None for anyone else.
 */
function managedClientIds(PDO $pdo, array $admin)
{
    if (($admin["kind"] ?? "") !== "admin") {
        return [];
    }
    if (isDirector($admin)) {
        return allClientChatIds($pdo);
    }
    if (!in_array((int) $admin["id"], clientChatWriterIds($pdo), true)) {
        return [];
    }
    $stmt = $pdo->prepare("
        SELECT DISTINCT u.id
        FROM admin_user_assignments aua
        JOIN users u ON u.id = aua.user_id AND u.approved = 1 AND u.account_owner_id IS NULL
        WHERE aua.admin_id = ?
    ");
    $stmt->execute([(int) $admin["id"]]);
    return array_map("intval", $stmt->fetchAll(PDO::FETCH_COLUMN));
}

/** Every approved client account's id - the clients the Director can write to. */
function allClientChatIds(PDO $pdo)
{
    return array_map("intval", $pdo->query("
        SELECT id FROM users WHERE approved = 1 AND account_owner_id IS NULL
    ")->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * The chat $p may open: the account's row, plus "side" - "client" for
 * someone on the account, "team" for the staff side - and "channel". A
 * client always gets their own account's chat, whatever $accountId says, and
 * picks the channel; the Director's is "not found" until it has started.
 * Staff get the one channel they are in. Throws PortalWriteError 404 for
 * anything else.
 */
function openClientChat(PDO $pdo, array $p, $accountId = null, $channel = CLIENT_CHAT_TEAM)
{
    if ($p["kind"] === "user") {
        $account = clientChatAccount($pdo, $p["account_id"]);
        if (!$account) {
            throw new PortalWriteError("Your account can't use Messages right now.", 404);
        }
        if (!in_array($channel, CLIENT_CHAT_CHANNELS, true)) {
            throw new PortalWriteError("No chat with that name.", 404);
        }
        if ($channel === CLIENT_CHAT_DIRECTOR && !directorChatStarted($pdo, $account["id"])) {
            throw new PortalWriteError(CLIENT_CHAT_NO_DIRECTOR, 404);
        }
        return $account + ["side" => "client", "channel" => $channel];
    }

    $accountId = (int) $accountId;
    if ($accountId > 0 && in_array($accountId, managedClientIds($pdo, $p), true)) {
        return clientChatAccount($pdo, $accountId) + ["side" => "team", "channel" => clientChatChannelOf($p)];
    }
    throw new PortalWriteError(CLIENT_CHAT_NOT_FOUND, 404);
}

/** The sender kind of the other side: what counts as unread for $p. */
function clientChatOtherKind(array $p)
{
    return $p["kind"] === "user" ? "admin" : "user";
}

/*
|--------------------------------------------------------------------------
| Reading
|--------------------------------------------------------------------------
*/

/** The SELECT every message read shares: the row plus the sender's name today. */
function clientMessageSelect()
{
    return "
        SELECT m.id, m.user_id, m.channel, m.sender_kind, m.sender_id, m.sender_name, m.body, m.created_at,
               UNIX_TIMESTAMP(m.created_at) AS created_ts, " . messageEditColumns("m") . ",
               COALESCE(a.name, u.name) AS live_name
        FROM client_messages m
        LEFT JOIN admins a ON m.sender_kind = 'admin' AND a.id = m.sender_id
        LEFT JOIN users u ON m.sender_kind = 'user' AND u.id = m.sender_id
    ";
}

/** Whether $p sent message row $m. */
function isOwnClientMessage(array $m, array $p)
{
    return $m["sender_kind"] === ($p["kind"] === "user" ? "user" : "admin") && (int) $m["sender_id"] === (int) $p["id"];
}

/**
 * One message as the pages show it. A deleted one keeps its place, without
 * its words. "side" is client, team, or system - a note the portal wrote.
 */
function clientMessageRow(array $m, array $p)
{
    $side = $m["sender_kind"] === "user" ? "client" : ($m["sender_kind"] === CLIENT_MESSAGE_SYSTEM ? "system" : "team");
    $name = (string) ($m["live_name"] ?? "") !== "" ? (string) $m["live_name"] : (string) $m["sender_name"];
    $mine = isOwnClientMessage($m, $p);
    $edits = messageEditFields($m, $mine);
    $teamName = ($m["channel"] ?? CLIENT_CHAT_TEAM) === CLIENT_CHAT_DIRECTOR ? "Director" : "Account manager";

    return [
        "id"         => (int) $m["id"],
        "side"       => $side,
        "mine"       => $mine,
        "sender"     => ["id" => (int) $m["sender_id"], "name" => $name !== "" ? $name : ($side === "team" ? $teamName : "Teammate")],
        "body"       => $edits["deleted"] ? "" : (string) $m["body"],
        "created_at" => (string) $m["created_at"],
        "created_ts" => (int) $m["created_ts"],
    ] + $edits;
}

/**
 * A page of $chat (openClientChat()), oldest first: [$rows, $hasOlder].
 * $after > 0 is polling (everything newer, $hasOlder null); otherwise the
 * latest page, or the page before $before.
 */
function clientChatMessages(PDO $pdo, array $chat, $after = 0, $before = 0, $limit = CLIENT_MESSAGE_PAGE_SIZE)
{
    $key = [(int) $chat["id"], (string) $chat["channel"]];

    if ($after > 0) {
        $stmt = $pdo->prepare(clientMessageSelect() . " WHERE m.user_id = ? AND m.channel = ? AND m.id > ? ORDER BY m.id ASC LIMIT 200");
        $stmt->execute(array_merge($key, [(int) $after]));
        return [$stmt->fetchAll(PDO::FETCH_ASSOC), null];
    }

    $stmt = $pdo->prepare(
        clientMessageSelect() . " WHERE m.user_id = ? AND m.channel = ?" . ($before > 0 ? " AND m.id < ?" : "")
        . " ORDER BY m.id DESC LIMIT " . ((int) $limit + 1)
    );
    $stmt->execute($before > 0 ? array_merge($key, [(int) $before]) : $key);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    return [array_reverse(array_slice($rows, 0, (int) $limit)), count($rows) > $limit];
}

/**
 * Messages of $chat up to $upToId edited or deleted since $since (a
 * messageClock() value) - what a poll needs besides the new ones.
 */
function clientChatChanged(PDO $pdo, array $chat, $upToId, $since)
{
    [$clause, $params] = messageChangedClause($since);
    $stmt = $pdo->prepare(clientMessageSelect() . " WHERE m.user_id = ? AND m.channel = ? AND m.id <= ? AND $clause ORDER BY m.id ASC LIMIT 200");
    $stmt->execute(array_merge([(int) $chat["id"], (string) $chat["channel"], (int) $upToId], $params));
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** Newest first, up to $limit + 1 rows of $chat older than $beforeId (null: from the latest) - api/v1's paging. */
function clientChatNewestFirst(PDO $pdo, array $chat, $beforeId, $limit)
{
    $key = [(int) $chat["id"], (string) $chat["channel"]];
    $stmt = $pdo->prepare(
        clientMessageSelect() . " WHERE m.user_id = ? AND m.channel = ?" . ($beforeId !== null ? " AND m.id < ?" : "")
        . " ORDER BY m.id DESC LIMIT " . ((int) $limit + 1)
    );
    $stmt->execute($beforeId !== null ? array_merge($key, [(int) $beforeId]) : $key);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

/** A message as api/v1 returns it: what people typed under untrusted_content. */
function clientMessageV1Item(array $m, array $p)
{
    $row = clientMessageRow($m, $p);
    return [
        "id" => $row["id"],
        "side" => $row["side"],
        "mine" => $row["mine"],
        "from" => $row["side"] === "system" ? null : $row["sender"]["name"],
        "created_at" => gmdate("Y-m-d\\TH:i:s\\Z", $row["created_ts"]),
        "edited" => $row["edited"],
        "deleted" => $row["deleted"],
        "untrusted_content" => ["body" => $row["deleted"] ? null : $row["body"]],
    ];
}

/** One message by id, with its sender's name. */
function clientMessageById(PDO $pdo, $id)
{
    $stmt = $pdo->prepare(clientMessageSelect() . " WHERE m.id = ?");
    $stmt->execute([(int) $id]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

/**
 * Who on the other side of $p in $chat has read how far: [{name,
 * last_read_id}], for the people in the chat today. The page marks its
 * side's last message "Seen".
 */
function clientChatSeenBy(PDO $pdo, array $p, array $chat)
{
    $accountId = (int) $chat["id"];
    $people = $p["kind"] === "user" ? clientChatTeam($pdo, $accountId, $chat["channel"]) : clientChatPeople($pdo, $accountId);

    $stmt = $pdo->prepare("SELECT reader_id, last_read_id FROM client_message_reads WHERE user_id = ? AND channel = ? AND reader_kind = ?");
    $stmt->execute([$accountId, (string) $chat["channel"], clientChatOtherKind($p)]);
    $reads = array_map("intval", $stmt->fetchAll(PDO::FETCH_KEY_PAIR));

    return array_map(function ($person) use ($reads) {
        return ["name" => (string) $person["name"], "last_read_id" => $reads[(int) $person["id"]] ?? 0];
    }, $people);
}

/** How many messages from the other side $p hasn't read, in the given accounts' $channel chats. */
function clientUnreadIn(PDO $pdo, array $p, array $accountIds, $channel)
{
    if (!$accountIds) {
        return [];
    }
    $marks = implode(",", array_fill(0, count($accountIds), "?"));
    $stmt = $pdo->prepare("
        SELECT m.user_id, COUNT(*) AS n
        FROM client_messages m
        LEFT JOIN client_message_reads r ON r.user_id = m.user_id AND r.channel = m.channel AND r.reader_kind = ? AND r.reader_id = ?
        WHERE m.user_id IN ($marks) AND m.channel = ? AND m.sender_kind = ? AND m.id > COALESCE(r.last_read_id, 0) AND m.deleted_at IS NULL
        GROUP BY m.user_id
    ");
    $stmt->execute(array_merge([$p["kind"], (int) $p["id"]], array_map("intval", $accountIds), [$channel, clientChatOtherKind($p)]));
    return array_map("intval", $stmt->fetchAll(PDO::FETCH_KEY_PAIR));
}

/** A client's unread count in each of their chats: [channel => n], the Director's only once it has started. */
function clientUnreadByChannel(PDO $pdo, array $p)
{
    $accountId = (int) $p["account_id"];
    if (!clientChatAccount($pdo, $accountId)) {
        return [];
    }
    $counts = [];
    foreach (clientChannelsFor($pdo, $accountId) as $channel) {
        $counts[$channel] = clientUnreadIn($pdo, $p, [$accountId], $channel)[$accountId] ?? 0;
    }
    return $counts;
}

/** $p's unread total across their client chats. */
function clientMessageUnreadCount(PDO $pdo, array $p)
{
    if ($p["kind"] === "user") {
        return array_sum(clientUnreadByChannel($pdo, $p));
    }
    return array_sum(clientUnreadIn($pdo, $p, managedClientIds($pdo, $p), clientChatChannelOf($p)));
}

/** The newest message from the other side in any of $p's chats, read or not - for the new message sound. */
function clientMessageLatestIncoming(PDO $pdo, array $p)
{
    if ($p["kind"] === "user") {
        $ids = clientChatAccount($pdo, $p["account_id"]) ? [(int) $p["account_id"]] : [];
        $channel = null;
    } else {
        $ids = managedClientIds($pdo, $p);
        $channel = clientChatChannelOf($p);
    }
    if (!$ids) {
        return 0;
    }
    $marks = implode(",", array_fill(0, count($ids), "?"));
    $stmt = $pdo->prepare("
        SELECT COALESCE(MAX(id), 0) FROM client_messages
        WHERE user_id IN ($marks) AND sender_kind = ?" . ($channel !== null ? " AND channel = ?" : "")
    );
    $stmt->execute(array_merge($ids, [clientChatOtherKind($p)], $channel !== null ? [$channel] : []));
    return (int) $stmt->fetchColumn();
}

/**
 * An admin's client chats: every client they manage - for the Director,
 * every client - the latest message first, then the quiet ones by name.
 */
function clientChatsFor(PDO $pdo, array $admin)
{
    $ids = managedClientIds($pdo, $admin);
    if (!$ids) {
        return [];
    }
    $channel = clientChatChannelOf($admin);

    $marks = implode(",", array_fill(0, count($ids), "?"));
    $accounts = $pdo->prepare("SELECT id, name, company_name, profile_image FROM users WHERE id IN ($marks)");
    $accounts->execute($ids);

    $latest = $pdo->prepare(clientMessageSelect() . "
        WHERE m.id IN (SELECT MAX(id) FROM client_messages WHERE user_id IN ($marks) AND channel = ? GROUP BY user_id)
    ");
    $latest->execute(array_merge($ids, [$channel]));
    $lastByAccount = [];
    foreach ($latest->fetchAll(PDO::FETCH_ASSOC) as $m) {
        $lastByAccount[(int) $m["user_id"]] = $m;
    }

    $unread = clientUnreadIn($pdo, $admin, $ids, $channel);

    $chats = array_map(function ($a) use ($admin, $lastByAccount, $unread) {
        $id = (int) $a["id"];
        $last = $lastByAccount[$id] ?? null;
        return [
            "client" => clientChatPerson($a),
            "unread" => $unread[$id] ?? 0,
            "last"   => $last ? clientChatPreview($last, $admin) : null,
        ];
    }, $accounts->fetchAll(PDO::FETCH_ASSOC));

    usort($chats, function ($x, $y) {
        $byLast = ($y["last"]["id"] ?? 0) <=> ($x["last"]["id"] ?? 0);
        return $byLast !== 0 ? $byLast : strcasecmp($x["client"]["company_name"] ?: $x["client"]["name"], $y["client"]["company_name"] ?: $y["client"]["name"]);
    });

    return $chats;
}

/** A client account as the chat list shows it. */
function clientChatPerson(array $a)
{
    return [
        "id"           => (int) $a["id"],
        "name"         => (string) $a["name"],
        "company_name" => (string) ($a["company_name"] ?? ""),
        "avatar_path"  => ($a["profile_image"] ?? "") ?: null,
    ];
}

/** The last message of a chat, cut for the list. */
function clientChatPreview(array $m, array $p)
{
    $row = clientMessageRow($m, $p);
    $body = $row["deleted"] ? "Message deleted" : $row["body"];
    return [
        "id"         => $row["id"],
        "mine"       => $row["mine"],
        "side"       => $row["side"],
        "sender"     => $row["sender"]["name"],
        "preview"    => mb_strlen($body) > 120 ? mb_substr($body, 0, 119) . "…" : $body,
        "created_ts" => $row["created_ts"],
    ];
}

/** An account manager, or the Director, as the client's page shows them. */
function clientChatManagerRow(array $a)
{
    return [
        "id"          => (int) $a["id"],
        "name"        => (string) $a["name"],
        "position"    => (string) ($a["position"] ?? ""),
        "avatar_path" => ($a["avatar_path"] ?? "") ?: null,
    ];
}

/*
|--------------------------------------------------------------------------
| Writing
|--------------------------------------------------------------------------
*/

/** The message $p is about to send to $chat, checked. Throws PortalWriteError. */
function checkClientMessage(PDO $pdo, array $p, array $chat, $rawBody)
{
    $body = trim(str_replace("\r\n", "\n", (string) $rawBody));
    if ($body === "") {
        throw new PortalWriteError("Write a message first.", 400);
    }
    if (mb_strlen($body) > CLIENT_MESSAGE_MAX_CHARS) {
        throw new PortalWriteError("A message can be up to " . CLIENT_MESSAGE_MAX_CHARS . " characters.", 400);
    }
    // A client writes only to someone who is there: their own account
    // managers, or the Director once the Director has written.
    if ($p["kind"] === "user" && !clientChatTeam($pdo, $chat["id"], $chat["channel"])) {
        throw new PortalWriteError($chat["channel"] === CLIENT_CHAT_DIRECTOR ? CLIENT_CHAT_NO_DIRECTOR : CLIENT_CHAT_NO_MANAGER, 409);
    }
    return $body;
}

/** Sends one message from $p into $chat and returns the stored row. */
function sendClientMessage(PDO $pdo, array $p, array $chat, $rawBody)
{
    $body = checkClientMessage($pdo, $p, $chat, $rawBody);

    if (rateLimited($pdo, "client-message:" . $p["kind"] . ":" . (int) $p["id"], 30, 30, 60)) {
        throw new PortalWriteError("You're sending messages too quickly. Wait a minute and try again.", 429);
    }

    try {
        $pdo->prepare("INSERT INTO client_messages (user_id, channel, sender_kind, sender_id, sender_name, body) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([(int) $chat["id"], (string) $chat["channel"], $p["kind"], (int) $p["id"], mb_substr((string) $p["name"], 0, 190), $body]);
        $messageId = (int) $pdo->lastInsertId();
    } catch (PDOException $e) {
        throw new PortalWriteError("Could not send the message.", 500);
    }

    // Sending means I've read everything up to my own message.
    moveClientReadMarker($pdo, $p, $chat, $messageId);

    return clientMessageById($pdo, $messageId);
}

/**
 * Edits ($rawBody a string) or deletes ($rawBody null) $p's own message $id
 * in $chat, within MESSAGE_EDIT_WINDOW of sending (message-edits.php).
 * Returns the stored row. Throws PortalWriteError: 404 for a message not in
 * this chat, 403 for someone else's, 409 when too late or already deleted.
 */
function changeClientMessage(PDO $pdo, array $p, array $chat, $id, $rawBody)
{
    $stmt = $pdo->prepare(clientMessageSelect() . " WHERE m.id = ? AND m.user_id = ? AND m.channel = ?");
    $stmt->execute([(int) $id, (int) $chat["id"], (string) $chat["channel"]]);
    $m = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$m) {
        throw new PortalWriteError("No message with that id in this chat.", 404);
    }
    checkMessageChange($m, isOwnClientMessage($m, $p));

    $body = $rawBody === null ? null : checkEditedBody($rawBody, CLIENT_MESSAGE_MAX_CHARS);
    if ($body !== null && $body === (string) $m["body"]) {
        return $m;
    }
    applyMessageChange($pdo, "client_messages", $m["id"], $body);
    return clientMessageById($pdo, $m["id"]);
}

/** Marks $p's side of $chat (openClientChat()) read up to its latest message. Returns the new marker. */
function markClientChatRead(PDO $pdo, array $p, array $chat)
{
    $stmt = $pdo->prepare("SELECT COALESCE(MAX(id), 0) FROM client_messages WHERE user_id = ? AND channel = ?");
    $stmt->execute([(int) $chat["id"], (string) $chat["channel"]]);
    $latest = (int) $stmt->fetchColumn();
    moveClientReadMarker($pdo, $p, $chat, $latest);
    return $latest;
}

/** Moves $p's read marker in $chat forward to $messageId, never back. */
function moveClientReadMarker(PDO $pdo, array $p, array $chat, $messageId)
{
    $pdo->prepare("
        INSERT INTO client_message_reads (user_id, channel, reader_kind, reader_id, last_read_id) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE last_read_id = GREATEST(last_read_id, VALUES(last_read_id))
    ")->execute([(int) $chat["id"], (string) $chat["channel"], $p["kind"], (int) $p["id"], (int) $messageId]);
}

/*
|--------------------------------------------------------------------------
| Notes from the portal: the handover
|--------------------------------------------------------------------------
|
| When an account manager joins or leaves a client's team, the team chat
| says so in a line of its own (sender_kind 'system'), so the client knows
| who they are talking to now and a new account manager sees where they came
| in. Nobody sent it: it is never unread, never emailed, never "Seen", and
| nobody can edit or delete it.
|
*/

/** Writes a note from the portal into the account's team chat. Nothing for an account that has no chat. */
function postClientChatNote(PDO $pdo, $accountId, $body)
{
    if (!clientChatAccount($pdo, $accountId)) {
        return;
    }
    $pdo->prepare("INSERT INTO client_messages (user_id, channel, sender_kind, sender_id, sender_name, body) VALUES (?, ?, ?, 0, '', ?)")
        ->execute([(int) $accountId, CLIENT_CHAT_TEAM, CLIENT_MESSAGE_SYSTEM, mb_substr((string) $body, 0, CLIENT_MESSAGE_MAX_CHARS)]);
}

/**
 * The handover note for $admin (an admins row with id and name) being added
 * to ($added) or taken off a client's team - only when they are someone who
 * answers clients (clientChatWriterIds()). Never fails the team change.
 */
function noteClientManagerChange(PDO $pdo, $accountId, array $admin, $added)
{
    try {
        ensureClientMessageTables($pdo);
        if (!in_array((int) $admin["id"], clientChatWriterIds($pdo), true)) {
            return;
        }
        postClientChatNote($pdo, $accountId, $admin["name"] . ($added ? " is now your account manager" : " is no longer your account manager"));
    } catch (Throwable $e) {
        error_log("client chat handover note failed: " . $e->getMessage());
    }
}

/*
|--------------------------------------------------------------------------
| The email for a message left unread
|--------------------------------------------------------------------------
|
| The host has no background jobs, so the unread-count checks every open
| portal page makes run this, at most once a minute (runClientMessageSweep()).
|
| Each person in a chat - the client's people, and the account managers or
| the Director - is emailed when a message from the other side has been
| unread for 15 minutes. emailed_up_to_id then records the newest message at
| the time, and while it is past their read marker nothing more is sent: one
| email, then quiet until they open the chat.
*/

/**
 * Emails everyone due one. $send(recipients, subject, html) does the sending
 * (sendPortalEmail by default) and returns how many went. Returns the number
 * of people emailed.
 */
function clientMessageEmailSweep(PDO $pdo, ?callable $send = null)
{
    if ($send === null) {
        require_once __DIR__ . "/mailer.php";
        $send = function (array $recipients, $subject, $html) {
            return sendPortalEmail($recipients, $subject, $html);
        };
    }

    $stmt = $pdo->prepare("
        SELECT DISTINCT user_id, channel FROM client_messages
        WHERE created_at >= NOW() - INTERVAL " . CLIENT_MESSAGE_EMAIL_WINDOW_DAYS . " DAY
          AND created_at <= NOW() - INTERVAL " . CLIENT_MESSAGE_EMAIL_AFTER . " SECOND
          AND deleted_at IS NULL
    ");
    $stmt->execute();

    $emailed = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $chatKey) {
        $account = clientChatAccount($pdo, $chatKey["user_id"]);
        if (!$account) {
            continue;
        }
        $chat = $account + ["channel" => (string) $chatKey["channel"]];
        foreach (clientChatPeople($pdo, $account["id"]) as $person) {
            $emailed += emailClientChatReader($pdo, $chat, "user", $person, $send);
        }
        foreach (clientChatTeam($pdo, $account["id"], $chat["channel"]) as $manager) {
            $emailed += emailClientChatReader($pdo, $chat, "admin", $manager, $send);
        }
    }
    return $emailed;
}

/** One person's email about $chat, if one is due. 1 when it was sent, else 0. */
function emailClientChatReader(PDO $pdo, array $chat, $kind, array $person, callable $send)
{
    $key = [(int) $chat["id"], (string) $chat["channel"]];
    $otherKind = $kind === "user" ? "admin" : "user";

    $stmt = $pdo->prepare("SELECT last_read_id, emailed_up_to_id FROM client_message_reads WHERE user_id = ? AND channel = ? AND reader_kind = ? AND reader_id = ?");
    $stmt->execute(array_merge($key, [$kind, (int) $person["id"]]));
    $read = $stmt->fetch(PDO::FETCH_ASSOC) ?: ["last_read_id" => 0, "emailed_up_to_id" => 0];
    $lastRead = (int) $read["last_read_id"];

    // Emailed already, and the chat not opened since.
    if ((int) $read["emailed_up_to_id"] > $lastRead) {
        return 0;
    }

    $stmt = $pdo->prepare("
        SELECT COUNT(*) AS unread, MAX(id) AS newest,
               SUM(created_at <= NOW() - INTERVAL " . CLIENT_MESSAGE_EMAIL_AFTER . " SECOND) AS due
        FROM client_messages
        WHERE user_id = ? AND channel = ? AND sender_kind = ? AND id > ? AND deleted_at IS NULL
    ");
    $stmt->execute(array_merge($key, [$otherKind, $lastRead]));
    $unread = $stmt->fetch(PDO::FETCH_ASSOC);
    if ((int) $unread["due"] === 0) {
        return 0;
    }

    // Marked before sending: a mail server that is down costs this one email,
    // not an attempt every minute.
    $pdo->prepare("
        INSERT INTO client_message_reads (user_id, channel, reader_kind, reader_id, emailed_up_to_id) VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE emailed_up_to_id = VALUES(emailed_up_to_id)
    ")->execute(array_merge($key, [$kind, (int) $person["id"], (int) $unread["newest"]]));

    $newest = clientMessageById($pdo, $unread["newest"]);
    [$subject, $html] = clientChatEmail($chat, $kind, $newest, (int) $unread["unread"]);

    return $send([["email" => $person["email"], "name" => $person["name"]]], $subject, $html) > 0 ? 1 : 0;
}

/** [subject, html] of the email to someone on $kind's side of $chat about $newest. */
function clientChatEmail(array $chat, $kind, array $newest, $unread)
{
    if (!function_exists("adminEmailHtml")) {
        require_once __DIR__ . "/mailer.php";
    }
    $from = clientMessageRow($newest, ["kind" => "", "id" => 0])["sender"]["name"];
    $body = (string) $newest["body"];
    $preview = mb_strlen($body) > 300 ? mb_substr($body, 0, 299) . "…" : $body;
    $more = $unread > 1 ? $unread . " unread messages" : null;

    if ($kind === "user") {
        $fromDirector = $chat["channel"] === CLIENT_CHAT_DIRECTOR;
        return [
            "New message from " . $from,
            adminEmailHtml("You have a new message", $from . ($fromDirector ? ", our Director," : " from your account team") . " wrote to you in the portal.",
                ["From" => $from, "Message" => $preview, "Waiting" => $more],
                $fromDirector ? "messages.html?chat=director" : "messages.html", "Open Messages"),
        ];
    }

    $client = trim((string) $chat["company_name"]) !== "" ? (string) $chat["company_name"] : (string) $chat["name"];
    return [
        "New message from " . $client,
        adminEmailHtml("A client wrote to you", $from . " at " . $client . " sent a message in the portal.",
            ["Client" => $client, "From" => $from, "Message" => $preview, "Waiting" => $more],
            "admin-messages.html?client=" . (int) $chat["id"], "Open the chat"),
    ];
}

/** True when the sweep is due, and claims it so no other request runs it too. */
function claimClientMessageSweep(PDO $pdo)
{
    $stmt = $pdo->prepare("
        UPDATE client_message_jobs SET ran_at = NOW()
        WHERE name = 'email_sweep' AND ran_at <= NOW() - INTERVAL " . CLIENT_MESSAGE_SWEEP_EVERY . " SECOND
    ");
    $stmt->execute();
    return $stmt->rowCount() === 1;
}

/**
 * Runs the email sweep once the reply has gone out, if a minute has passed
 * since the last one. Never fails the request that triggered it.
 */
function runClientMessageSweep(PDO $pdo)
{
    register_shutdown_function(function () use ($pdo) {
        if (function_exists("fastcgi_finish_request")) {
            fastcgi_finish_request();
        }
        try {
            if (claimClientMessageSweep($pdo)) {
                clientMessageEmailSweep($pdo);
            }
        } catch (Throwable $e) {
            error_log("client message email sweep failed: " . $e->getMessage());
        }
    });
}
