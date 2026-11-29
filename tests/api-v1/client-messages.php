<?php

/*
| Client messages - required by run.php after messages, sharing its scope.
|
|   1. A client account's chat: everyone on the account and its account
|      managers read and write it; nobody else on the staff side does - not
|      a super admin or admin on the same client, not the Director.
|   1b. The Director's own chat: the client has it only once the Director
|      has written first, and it stays apart from the account managers'.
|   2. No account manager yet: the client can't write, except to reply to
|      the Director; an account manager assigned opens the team chat.
|   3. The chat belongs to the account: a new account manager reads the
|      history, one taken off the team loses it.
|   3b. "Write to clients in Messages" decides who is on the team side.
|   4. Unread, Seen, and the staff badge counting client chats.
|   4b. Editing and deleting your own message, for 5 minutes, seen by
|      everyone on their next poll.
|   5. The email for a message left unread for 15 minutes: once, then
|      quiet until the chat is opened.
|   6. Through api/v1 (the MCP), for the client and for the account manager.
|   6b. The handover note when an account manager joins or leaves a team.
|   6c. The Messages section of the client's profile (client_preview).
|   7. Nothing in Tracking's Changes or the notifications inbox.
*/

require_once $root . "/api/client-message-writes.php";

function cmGet($query, $token)
{
    return pageGet("api/client-messages.php?" . $query, $token);
}

function cmPost($token, array $body)
{
    return post("api/client-messages.php", $token, $body);
}

function amGet($query, $token)
{
    return pageGet("api/admin-messages.php?" . $query, $token);
}

function amPost($token, array $body)
{
    return post("api/admin-messages.php", $token, $body);
}

ensureClientMessageTables($pdo);

// Only this module's own calls run the email sweep (section 5); the count
// checks the pages make would otherwise race it.
$pdo->exec("UPDATE client_message_jobs SET ran_at = NOW() + INTERVAL 1 DAY WHERE name = 'email_sweep'");

// Tia is Alice's teammate on Acme (10); Bob (11) signs in too; Nora (13) has
// only Sam on her team, so no account manager.
$pdo->exec("UPDATE users SET session_token = 'tok-bob' WHERE id = 11");
seed($pdo, "users", [
    ["id" => 30, "name" => "Tia", "email" => "tia@acme.test", "approved" => 1, "session_token" => "tok-tia", "account_owner_id" => 10],
    ["id" => 13, "name" => "Nora", "email" => "nora@north.test", "approved" => 1, "session_token" => "tok-nora", "company_name" => "North"],
]);
seed($pdo, "admin_user_assignments", [["admin_id" => 2, "user_id" => 13]]);

$alice = "tok-client";
$tia = "tok-tia";

// ── 1. Who is in the chat ───────────────────────────────────────────────

[$status, $r] = cmGet("action=thread", $alice);
check("client messages: Alice's chat is with Amy, empty", $status === 200 && array_column($r["managers"], "name") === ["Amy"]
    && $r["can_send"] === true && $r["messages"] === [], "HTTP $status " . json_encode($r));

[$status, $r] = cmPost($alice, ["action" => "send", "body" => "  Hi Amy, can we move the launch?  "]);
check("client messages: Alice writes", $status === 200 && $r["message_row"]["mine"] === true
    && $r["message_row"]["side"] === "client" && $r["message_row"]["body"] === "Hi Amy, can we move the launch?", "HTTP $status " . json_encode($r));
$aliceMessage = $r["message_row"]["id"] ?? 0;

[, $r] = cmGet("action=thread", $tia);
$m = $r["messages"][0] ?? [];
check("client messages: her teammate shares the chat", count($r["messages"]) === 1 && $m["mine"] === false
    && $m["side"] === "client" && $m["sender"]["name"] === "Alice", json_encode($r));

[, $r] = amGet("action=client_list", $am);
$c = $r["chats"][0] ?? [];
check("client messages: Amy lists Acme with one unread", ($r["available"] ?? null) === true && count($r["chats"]) === 1
    && $c["client"]["id"] === 10 && $c["unread"] === 1 && $c["last"]["preview"] === "Hi Amy, can we move the launch?"
    && $c["last"]["sender"] === "Alice", json_encode($r));

[$status, $r] = amGet("action=client_thread&client=10", $am);
check("client messages: Amy reads it", $status === 200 && count($r["messages"]) === 1 && $r["messages"][0]["side"] === "client"
    && array_column($r["people"], "name") === ["Alice", "Tia"], "HTTP $status " . json_encode($r));

foreach ([
    "a super admin on the client's team" => $sa,
    "an admin on the client's team" => $seo,
    "another client's account manager" => $am2,
] as $who => $token) {
    [$status] = amGet("action=client_thread&client=10", $token);
    check("client messages: $who can't open it", $status === 404, "HTTP $status");
    [$status] = amPost($token, ["action" => "client_send", "client" => 10, "body" => "Hello"]);
    check("client messages: $who can't write in it", $status === 404, "HTTP $status");
}
[, $r] = amGet("action=client_list", $sa);
check("client messages: a super admin has no client chats", ($r["available"] ?? null) === false && ($r["chats"] ?? null) === [], json_encode($r));

// ── 1b. The Director's own chat ─────────────────────────────────────────

$directorRows = function ($accountId) use ($pdo) {
    return (int) one($pdo, "SELECT COUNT(*) AS n FROM client_messages WHERE channel = 'director' AND user_id = " . (int) $accountId)["n"];
};

[, $r] = amGet("action=client_list", $owner);
$acme = null;
foreach ($r["chats"] ?? [] as $c) {
    if ($c["client"]["id"] === 10) {
        $acme = $c;
    }
}
check("client messages: the Director lists every client, for a chat of their own", ($r["available"] ?? null) === true
    && ($r["chat"] ?? null) === "director" && count($r["chats"]) === count(allClientChatIds($pdo))
    && $acme && $acme["unread"] === 0 && $acme["last"] === null, json_encode($r));

[$status, $r] = amGet("action=client_thread&client=10", $owner);
check("client messages: the Director doesn't see Acme's chat with Amy", $status === 200 && ($r["chat"] ?? null) === "director"
    && $r["messages"] === [] && strpos(json_encode($r), "launch") === false, "HTTP $status " . json_encode($r));
[, $r] = amGet("action=count", $owner);
check("client messages: nor has Alice's message unread", ($r["client_unread"] ?? null) === 0, json_encode($r));

[, $r] = cmGet("action=thread", $alice);
check("client messages: Alice has no chat with the Director until they write", array_column($r["chats"], "chat") === ["team"]
    && $r["director"] === null && $r["chat"] === "team", json_encode($r));
[$status] = cmGet("action=thread&chat=director", $alice);
check("client messages: so she can't open one", $status === 404, "HTTP $status");
[$status] = cmPost($alice, ["action" => "send", "chat" => "director", "body" => "Hello Director"]);
check("client messages: nor write to the Director first", $status === 404 && $directorRows(10) === 0, "HTTP $status");
[$status] = cmGet("action=thread&chat=nobody", $alice);
check("client messages: an unknown chat is not found", $status === 404, "HTTP $status");

[$status, $r] = amPost($owner, ["action" => "client_send", "client" => 10, "body" => "Hello Alice, I'm Olivia, the Director."]);
check("client messages: the Director writes first", $status === 200 && $r["message_row"]["mine"] === true
    && $r["message_row"]["side"] === "team", "HTTP $status " . json_encode($r));
$directorMessage = $r["message_row"]["id"] ?? 0;

[, $r] = cmGet("action=thread", $alice);
check("client messages: now Alice has the Director's chat too, unread", array_column($r["chats"], "chat") === ["team", "director"]
    && $r["chats"][1]["unread"] === 1 && ($r["director"]["name"] ?? null) === "Olivia"
    && array_column($r["messages"], "id") === [$aliceMessage], json_encode($r));
[$status, $r] = cmGet("action=thread&chat=director", $tia);
check("client messages: everyone on her account reads it", $status === 200 && $r["chat"] === "director"
    && array_column($r["messages"], "id") === [$directorMessage] && $r["messages"][0]["sender"]["name"] === "Olivia"
    && array_column($r["managers"], "name") === ["Olivia"] && $r["can_send"] === true, "HTTP $status " . json_encode($r));
[$status, $r] = cmPost($alice, ["action" => "send", "chat" => "director", "body" => "Thanks Olivia"]);
check("client messages: and Alice can reply to the Director", $status === 200 && $r["message_row"]["side"] === "client", "HTTP $status " . json_encode($r));
$aliceToDirector = $r["message_row"]["id"] ?? 0;
cmPost($tia, ["action" => "read", "chat" => "director"]);

[, $r] = amGet("action=count", $owner);
check("client messages: her reply is unread for the Director", ($r["client_unread"] ?? null) === 1
    && ($r["client_latest_id"] ?? 0) === $aliceToDirector, json_encode($r));
[, $r] = amGet("action=client_thread&client=10", $owner);
check("client messages: the Director's chat holds only theirs", array_column($r["messages"], "id") === [$directorMessage, $aliceToDirector], json_encode($r));
amPost($owner, ["action" => "client_read", "client" => 10]);
[, $r] = cmGet("action=thread&chat=director", $alice);
check("client messages: Alice sees the Director has read hers", ($r["seen_by"][0]["name"] ?? null) === "Olivia"
    && $r["seen_by"][0]["last_read_id"] >= $aliceToDirector, json_encode($r["seen_by"] ?? null));

[, $r] = amGet("action=client_thread&client=10", $am);
check("client messages: Amy never sees the Director's chat", array_column($r["messages"], "id") === [$aliceMessage], json_encode($r));
[, $r] = amGet("action=count", $am);
check("client messages: nor has it unread", ($r["client_unread"] ?? null) === 1, json_encode($r));
[$status] = amPost($am, ["action" => "client_edit", "client" => 10, "id" => $directorMessage, "body" => "x"]);
check("client messages: a message from one chat isn't found in the other", $status === 404, "HTTP $status");
[$status] = cmPost($alice, ["action" => "delete", "id" => $aliceToDirector]);
check("client messages: not even by its sender, from the wrong chat", $status === 404, "HTTP $status");
[$status] = cmGet("action=thread&chat=director", "tok-bob");
check("client messages: another client has no Director's chat of Acme's", $status === 404, "HTTP $status");

// Out of the sections below.
$pdo->exec("DELETE FROM client_messages WHERE channel = 'director'");
$pdo->exec("DELETE FROM client_message_reads WHERE channel = 'director'");

[, $r] = cmGet("action=thread", "tok-bob");
check("client messages: another client's chat is their own, empty", ($r["messages"] ?? null) === []
    && array_column($r["managers"], "name") === ["Andy"], json_encode($r));
[$status] = amGet("action=client_thread&client=999", $am);
check("client messages: an unknown client is not found", $status === 404, "HTTP $status");

[$status] = cmGet("action=thread", $am);
check("client messages: staff are refused on the client's page", $status === 403, "HTTP $status");
[$status] = amGet("action=client_list", $alice);
check("client messages: a client is refused on the staff page", $status === 403, "HTTP $status");
[$status] = cmGet("action=thread", $mcpToken);
check("client messages: an AI token is refused on the page", $status === 403, "HTTP $status");
[$status] = cmGet("action=thread", "nobody");
check("client messages: no session is refused", $status === 401, "HTTP $status");

foreach (["an empty message" => "   ", "a message over 2000 characters" => str_repeat("x", 2001)] as $what => $body) {
    [$status] = cmPost($alice, ["action" => "send", "body" => $body]);
    check("client messages: $what is refused", $status === 400, "HTTP $status");
}

// ── 2. No account manager yet ───────────────────────────────────────────

[, $r] = cmGet("action=thread", "tok-nora");
check("client messages: without an account manager Nora reads, but can't write", ($r["managers"] ?? null) === []
    && $r["director"] === null && $r["can_send"] === false && array_column($r["chats"], "chat") === ["team"], json_encode($r));
[$status, $r] = cmPost("tok-nora", ["action" => "send", "body" => "Hello? Anyone there?"]);
check("client messages: so her message is refused", $status === 409 && strpos($r["message"], "account manager") !== false,
    "HTTP $status " . json_encode($r));
check("client messages: and nothing reaches the Director",
    (int) one($pdo, "SELECT COUNT(*) AS n FROM client_messages WHERE user_id = 13")["n"] === 0);

[$status, $r] = amPost($owner, ["action" => "client_send", "client" => 13, "body" => "Hi Nora, I'm looking after you for now."]);
check("client messages: the Director can write to her", $status === 200 && $r["message_row"]["side"] === "team", "HTTP $status " . json_encode($r));
[$status, $r] = cmPost("tok-nora", ["action" => "send", "chat" => "director", "body" => "Thanks!"]);
check("client messages: and Nora can reply there", $status === 200, "HTTP $status " . json_encode($r));
$noraMessage = $r["message_row"]["id"] ?? 0;
[$status] = cmPost("tok-nora", ["action" => "send", "body" => "Still nobody here?"]);
check("client messages: but still not in the team chat", $status === 409, "HTTP $status");
[, $r] = amGet("action=count", $owner);
check("client messages: her reply is unread for the Director", ($r["client_unread"] ?? null) === 1 && ($r["client_latest_id"] ?? 0) === $noraMessage, json_encode($r));

$noraMail = [];
$noraHtml = [];
$pdo->exec("UPDATE client_messages SET created_at = NOW() - INTERVAL 20 MINUTE WHERE user_id = 13");
clientMessageEmailSweep($pdo, function (array $to, $subject, $html) use (&$noraMail, &$noraHtml) {
    $noraMail[] = $to[0]["email"];
    $noraHtml[] = $html;
    return 1;
});
check("client messages: the Director is emailed about it after 15 minutes", $noraMail === ["o@w.test"]
    && strpos($noraHtml[0], "admin-messages.html?client=13") !== false, json_encode($noraMail));
$noraMail = [];
$noraHtml = [];
amPost($owner, ["action" => "client_send", "client" => 13, "body" => "We'll assign someone soon."]);
$pdo->exec("UPDATE client_messages SET created_at = NOW() - INTERVAL 20 MINUTE WHERE user_id = 13");
clientMessageEmailSweep($pdo, function (array $to, $subject, $html) use (&$noraMail, &$noraHtml) {
    $noraMail[] = $to[0]["email"];
    $noraHtml[] = $html;
    return 1;
});
check("client messages: and Nora about the Director's, with a link to that chat", $noraMail === ["nora@north.test"]
    && strpos($noraHtml[0], "messages.html?chat=director") !== false, json_encode($noraMail));

seed($pdo, "admin_user_assignments", [["admin_id" => 4, "user_id" => 13]]);
[, $r] = cmGet("action=thread", "tok-nora");
check("client messages: once an account manager is assigned, Nora writes to them", array_column($r["managers"], "name") === ["Andy"]
    && $r["can_send"] === true && array_column($r["chats"], "chat") === ["team", "director"], json_encode($r));
[$status, $r] = amGet("action=client_thread&client=13", $am2);
check("client messages: Andy doesn't see what the Director and Nora said", $status === 200 && $r["messages"] === [], "HTTP $status " . json_encode($r));
[$status] = amPost($owner, ["action" => "client_send", "client" => 13, "body" => "Andy is looking after you now."]);
check("client messages: the Director keeps their own chat", $status === 200, "HTTP $status");

// North's chat stays out of the sweeps below.
$pdo->exec("DELETE FROM admin_user_assignments WHERE user_id = 13 AND admin_id = 4");
$pdo->exec("DELETE FROM client_messages WHERE user_id = 13");
$pdo->exec("DELETE FROM client_message_reads WHERE user_id = 13");

// ── 3. The chat belongs to the account ─────────────────────────────────

seed($pdo, "admin_user_assignments", [["admin_id" => 4, "user_id" => 10]]);
[$status, $r] = amGet("action=client_thread&client=10", $am2);
check("client messages: a new account manager reads the history", $status === 200 && count($r["messages"]) === 1, "HTTP $status");
[, $r] = cmGet("action=thread", $alice);
check("client messages: the client sees both account managers", array_column($r["managers"], "name") === ["Amy", "Andy"], json_encode($r));

$pdo->exec("DELETE FROM admin_user_assignments WHERE admin_id = 3 AND user_id = 10");
[$status] = amGet("action=client_thread&client=10", $am);
check("client messages: one taken off the team loses it", $status === 404, "HTTP $status");
seed($pdo, "admin_user_assignments", [["admin_id" => 3, "user_id" => 10]]);
$pdo->exec("DELETE FROM admin_user_assignments WHERE admin_id = 4 AND user_id = 10");

$pdo->exec("UPDATE admins SET active = 0 WHERE id = 3");
[, $r] = cmGet("action=thread", $alice);
check("client messages: a switched-off account manager leaves nobody to write to", ($r["managers"] ?? null) === []
    && $r["can_send"] === false, json_encode($r));
$pdo->exec("UPDATE admins SET active = 1 WHERE id = 3");

// ── 3b. Write to clients in Messages ───────────────────────────────────

$pdo->exec("INSERT INTO role_permissions (role, permission, allowed) VALUES ('super_admin', 'messages.clients', 1)");
[, $r] = amGet("action=client_list", $sa);
check("client messages: given the permission, a super admin has a Clients tab with their client", ($r["available"] ?? null) === true
    && array_column(array_column($r["chats"], "client"), "id") === [10, 13] && $r["chat"] === "team", json_encode($r));
[$status, $r] = amGet("action=client_thread&client=10", $sa);
check("client messages: and reads it", $status === 200 && $r["chat"] === "team" && count($r["messages"]) === 1, "HTTP $status");
[$status, $r] = amPost($sa, ["action" => "client_send", "client" => 10, "body" => "Sam here, covering for Amy."]);
check("client messages: and writes in it", $status === 200 && $r["message_row"]["side"] === "team", "HTTP $status " . json_encode($r));
$pdo->exec("DELETE FROM client_messages WHERE id = " . (int) ($r["message_row"]["id"] ?? 0));
[, $r] = cmGet("action=thread", $alice);
check("client messages: Alice sees Sam among her account team", array_column($r["managers"], "name") === ["Amy", "Sam"], json_encode($r));
[$status] = amGet("action=client_thread&client=11", $sa);
check("client messages: a client they aren't assigned to is still not found", $status === 404, "HTTP $status");
[$status] = amGet("action=client_thread&client=10", $seo);
check("client messages: an admin without it, on the same client, is still not found", $status === 404, "HTTP $status");

$pdo->exec("INSERT INTO admin_permission_overrides (admin_id, permission, allowed) VALUES (5, 'messages.clients', 1)");
[$status] = amGet("action=client_thread&client=10", $seo);
check("client messages: given to one admin, it opens the chat for them", $status === 200, "HTTP $status");
$pdo->exec("DELETE FROM admin_permission_overrides WHERE admin_id = 5 AND permission = 'messages.clients'");

$pdo->exec("INSERT INTO role_permissions (role, permission, allowed) VALUES ('account_manager', 'messages.clients', 0)");
[$status] = amGet("action=client_thread&client=10", $am);
check("client messages: taken from Account Managers, Amy loses the chat", $status === 404, "HTTP $status");
[, $r] = amGet("action=client_list", $am);
check("client messages: and the Clients tab", ($r["available"] ?? null) === false && $r["chats"] === [], json_encode($r));
[, $r] = cmGet("action=thread", "tok-bob");
check("client messages: Beta, with only Andy, has nobody to write to", $r["managers"] === [] && $r["can_send"] === false, json_encode($r));
$pdo->exec("DELETE FROM role_permissions WHERE permission = 'messages.clients'");
[$status] = amGet("action=client_thread&client=10", $am);
check("client messages: back to the default, Amy has it again", $status === 200, "HTTP $status");

// ── 4. Unread, Seen, the badge ─────────────────────────────────────────

[, $r] = amGet("action=count", $am);
check("client messages: the staff badge counts client chats", ($r["client_unread"] ?? null) === 1
    && $r["unread"] >= 1 && ($r["client_latest_id"] ?? 0) === $aliceMessage, json_encode($r));

[$status, $r] = amPost($am, ["action" => "client_send", "client" => 10, "body" => "Sure - Friday works. https://example.test/plan"]);
check("client messages: Amy answers", $status === 200 && $r["message_row"]["side"] === "team" && $r["message_row"]["mine"] === true,
    "HTTP $status " . json_encode($r));
$amyMessage = $r["message_row"]["id"] ?? 0;

[, $r] = amGet("action=count", $am);
check("client messages: answering reads what came before", ($r["client_unread"] ?? null) === 0, json_encode($r));

[, $r] = cmGet("action=count", $alice);
check("client messages: Alice has one unread", ($r["unread"] ?? null) === 1 && ($r["latest_id"] ?? 0) === $amyMessage, json_encode($r));
[, $r] = cmGet("action=count", $tia);
check("client messages: so does Tia", ($r["unread"] ?? null) === 1, json_encode($r));

[$status, $r] = cmPost($alice, ["action" => "read"]);
check("client messages: Alice reads it", $status === 200 && $r["unread"] === 0, "HTTP $status " . json_encode($r));
[, $r] = cmGet("action=count", $tia);
check("client messages: reading is per person", ($r["unread"] ?? null) === 1, json_encode($r));

[, $r] = amGet("action=client_thread&client=10", $am);
$seen = array_column($r["seen_by"], "last_read_id", "name");
check("client messages: Amy sees who has read her message", ($seen["Alice"] ?? 0) >= $amyMessage && ($seen["Tia"] ?? 0) === 0, json_encode($r["seen_by"]));
[, $r] = cmGet("action=thread", $alice);
check("client messages: Alice sees Amy has read hers", ($r["seen_by"][0]["last_read_id"] ?? 0) >= $aliceMessage, json_encode($r["seen_by"] ?? null));

[, $r] = cmGet("action=thread&after=" . $aliceMessage, $tia);
check("client messages: after= returns only newer ones", array_column($r["messages"], "id") === [$amyMessage], json_encode($r));

// ── 4b. Edit and delete ────────────────────────────────────────────────

[, $r] = cmGet("action=thread", $tia);
$since = $r["clock"];
[, $r] = cmPost($alice, ["action" => "send", "body" => "Can we mvoe it?"]);
$typo = $r["message_row"]["id"] ?? 0;
[$status, $r] = cmPost($tia, ["action" => "edit", "id" => $typo, "body" => "Hacked"]);
check("client messages: a teammate can't edit Alice's message", $status === 403, "HTTP $status " . json_encode($r));
[$status] = amPost($am, ["action" => "client_edit", "client" => 10, "id" => $typo, "body" => "Hacked"]);
check("client messages: nor can her account manager", $status === 403, "HTTP $status");
[$status] = amPost($owner, ["action" => "client_delete", "client" => 10, "id" => $typo]);
check("client messages: nor the Director, who doesn't find it", $status === 404, "HTTP $status");
[$status] = cmPost("tok-bob", ["action" => "delete", "id" => $typo]);
check("client messages: another client doesn't find it", $status === 404, "HTTP $status");
[$status, $r] = cmPost($alice, ["action" => "edit", "id" => $typo, "body" => "Can we move it?"]);
check("client messages: Alice fixes her typo", $status === 200 && $r["message_row"]["body"] === "Can we move it?"
    && $r["message_row"]["edited"] === true && $r["message_row"]["editable_for"] > 0, "HTTP $status " . json_encode($r));
[, $r] = cmGet("action=thread&after=$typo&since=$since", $tia);
check("client messages: Tia's next poll brings the edit", array_column($r["changed"], "id") === [$typo]
    && $r["changed"][0]["body"] === "Can we move it?" && $r["changed"][0]["edited"] === true, json_encode($r));

[, $before] = amGet("action=count", $am);
$since = $r["clock"];
[$status, $r] = cmPost($alice, ["action" => "delete", "id" => $typo]);
check("client messages: Alice deletes it", $status === 200 && $r["message_row"]["deleted"] === true && $r["message_row"]["body"] === "",
    "HTTP $status " . json_encode($r));
[, $r] = amGet("action=client_thread&client=10&after=" . ($typo - 1) . "&since=$since", $am);
check("client messages: Amy sees \"Message deleted\", never the words", ($r["messages"][0]["deleted"] ?? null) === true
    && $r["messages"][0]["body"] === "" && strpos(json_encode($r), "move it") === false, json_encode($r));
[, $after] = amGet("action=count", $am);
check("client messages: and it no longer counts as unread", $after["client_unread"] === $before["client_unread"] - 1, json_encode([$before, $after]));
[, $r] = amGet("action=client_list", $am);
check("client messages: the chat list says it was deleted", ($r["chats"][0]["last"]["preview"] ?? "") === "Message deleted", json_encode($r));
[$status] = cmPost($alice, ["action" => "edit", "id" => $typo, "body" => "Back again"]);
check("client messages: a deleted message stays deleted", $status === 409, "HTTP $status");
[, $r] = get("client-messages.php?client=10&limit=1", $am);
check("v1 client messages: read_client_chat shows it deleted, body null", ($r["data"]["items"][0]["deleted"] ?? null) === true
    && $r["data"]["items"][0]["untrusted_content"]["body"] === null, json_encode($r));

[, $r] = amPost($am, ["action" => "client_send", "client" => 10, "body" => "Noted."]);
$late = $r["message_row"]["id"] ?? 0;
$pdo->exec("UPDATE client_messages SET created_at = NOW() - INTERVAL 6 MINUTE WHERE id = $late");
[$status, $r] = amPost($am, ["action" => "client_edit", "client" => 10, "id" => $late, "body" => "Noted!"]);
check("client messages: after 5 minutes Amy can't edit hers", $status === 409 && strpos($r["message"], "5 minutes") !== false, "HTTP $status " . json_encode($r));
[$status] = amPost($am, ["action" => "client_delete", "client" => 10, "id" => $late]);
check("client messages: nor delete it", $status === 409, "HTTP $status");

// Out of the sweeps below.
$pdo->exec("DELETE FROM client_messages WHERE id IN ($typo, $late)");

// ── 5. The email for a message left unread ─────────────────────────────

$sent = [];
$record = function (array $to, $subject, $html) use (&$sent) {
    $sent[] = ["to" => $to[0]["email"], "subject" => $subject, "html" => $html];
    return 1;
};

clientMessageEmailSweep($pdo, $record);
check("client messages: nothing is emailed before 15 minutes", $sent === [], json_encode($sent));

$pdo->exec("UPDATE client_messages SET created_at = NOW() - INTERVAL 20 MINUTE");
clientMessageEmailSweep($pdo, $record);
check("client messages: only Tia still has an unread message, and is emailed", array_column($sent, "to") === ["tia@acme.test"]
    && $sent[0]["subject"] === "New message from Amy" && strpos($sent[0]["html"], "messages.html") !== false
    && strpos($sent[0]["html"], "Friday works") !== false, json_encode($sent));

$sent = [];
cmPost($alice, ["action" => "send", "body" => "And the budget?"]);
$pdo->exec("UPDATE client_messages SET created_at = NOW() - INTERVAL 20 MINUTE");
clientMessageEmailSweep($pdo, $record);
check("client messages: once only, then Amy for Alice's unread message", array_column($sent, "to") === ["a@w.test"]
    && $sent[0]["subject"] === "New message from Acme Ltd" && strpos($sent[0]["html"], "admin-messages.html?client=10") !== false,
    json_encode($sent));

$sent = [];
clientMessageEmailSweep($pdo, $record);
check("client messages: a second sweep sends nothing", $sent === [], json_encode($sent));

cmPost($tia, ["action" => "read"]);
amPost($am, ["action" => "client_send", "client" => 10, "body" => "Budget is fine."]);
$pdo->exec("UPDATE client_messages SET created_at = NOW() - INTERVAL 20 MINUTE");
clientMessageEmailSweep($pdo, $record);
check("client messages: opened since, so emailed again about the new one", in_array("tia@acme.test", array_column($sent, "to"), true), json_encode($sent));

check("client messages: the sweep runs at most once a minute",
    (function () use ($pdo) {
        $pdo->exec("UPDATE client_message_jobs SET ran_at = NOW() - INTERVAL 2 MINUTE");
        $first = claimClientMessageSweep($pdo);
        return $first && !claimClientMessageSweep($pdo);
    })());
$pdo->exec("UPDATE client_message_jobs SET ran_at = NOW() + INTERVAL 1 DAY WHERE name = 'email_sweep'");
cmPost($alice, ["action" => "read"]);
cmPost($tia, ["action" => "read"]);
amPost($am, ["action" => "client_read", "client" => 10]);

// ── 6. Through api/v1 (the MCP) ────────────────────────────────────────

setSiteSetting($pdo, "mcp_clients_enabled", "1");

[$status, $r] = get("me/messages.php?limit=2", $alice);
check("v1 client messages: the client's chat, newest first", $status === 200 && count($r["data"]["items"]) === 2
    && $r["data"]["items"][0]["untrusted_content"]["body"] === "Budget is fine." && $r["data"]["items"][0]["side"] === "team"
    && $r["data"]["items"][0]["from"] === "Amy" && is_string($r["data"]["next_cursor"])
    && array_column($r["data"]["with"], "name") === ["Amy"] && $r["data"]["can_send"] === true && $r["data"]["chat"] === "team",
    "HTTP $status " . json_encode($r));
$fixtures["my_messages"] = $r["data"] ?? null;

[$status, $r] = post("api/v1/me/messages.php", $tia, ["read" => true]);
check("v1 client messages: marking read", $status === 200 && $r["data"]["marked"] === true && $r["data"]["unread_count"] === 0,
    "HTTP $status " . json_encode($r));
$fixtures["mark_my_messages_read"] = $r["data"] ?? null;

[$prep] = change("v1 client messages: send_my_message", $alice, "send_my_message", ["body" => "  Sent by Alice's assistant  "]);
check("v1 client messages: the summary names the account manager and the words", strpos($prep["data"]["summary"] ?? "", "Amy") !== false
    && strpos($prep["data"]["summary"], "\"Sent by Alice's assistant\"") !== false, json_encode($prep));
$last = one($pdo, "SELECT user_id, sender_kind, sender_id, body FROM client_messages ORDER BY id DESC LIMIT 1");
check("v1 client messages: it lands in Acme's chat as Alice", (int) $last["user_id"] === 10 && $last["sender_kind"] === "user"
    && (int) $last["sender_id"] === 10 && $last["body"] === "Sent by Alice's assistant", json_encode($last));
refusedChange("v1 client messages: without an account manager there's nobody to send to", "tok-nora", "send_my_message", ["body" => "Hello"], 409);
[$status, $r] = get("me/messages.php", "tok-nora");
check("v1 client messages: my_messages says so", $status === 200 && $r["data"]["with"] === [] && $r["data"]["can_send"] === false,
    "HTTP $status " . json_encode($r));
refusedChange("v1 client messages: nor to the Director, who hasn't written", "tok-nora", "send_my_message", ["body" => "Hello", "chat" => "director"], 404);
refusedChange("v1 client messages: staff can't use the client's tool", $am, "send_my_message", ["body" => "Hello"], 404);
[$status] = get("me/messages.php", $am);
check("v1 client messages: staff are refused the client's view", $status === 403, "HTTP $status");

[$status, $r] = get("client-messages.php", $am);
$c = $r["data"]["items"][0] ?? [];
check("v1 client messages: Amy lists her client chats", $status === 200 && count($r["data"]["items"]) === 1
    && $c["client"]["company_name"] === "Acme Ltd" && $c["unread"] === 1 && $c["last_from"] === "Alice"
    && $c["untrusted_content"]["last_message"] === "Sent by Alice's assistant", "HTTP $status " . json_encode($r));
$fixtures["list_client_chats"] = $r["data"] ?? null;

[$status, $r] = get("client-messages.php?client=10&limit=3", $am);
check("v1 client messages: Amy reads Acme's chat", $status === 200 && count($r["data"]["items"]) === 3
    && $r["data"]["items"][0]["from"] === "Alice" && array_column($r["data"]["people"], "name") === ["Alice", "Tia"],
    "HTTP $status " . json_encode($r));
$fixtures["read_client_chat"] = $r["data"] ?? null;

[$status, $r] = get("client-messages.php?client=10&limit=2", $owner);
check("v1 client messages: the Director reads their own chat with Acme, not Amy's", $status === 200 && ($r["data"]["chat"] ?? null) === "director"
    && $r["data"]["items"] === [], "HTTP $status " . json_encode($r));
[$prep] = change("v1 client messages: the Director writes to Acme", $owner, "send_client_message", ["client" => 10, "body" => "Hi from Olivia"]);
check("v1 client messages: the summary says the account managers don't see it", strpos($prep["data"]["summary"] ?? "", "account managers don't see") !== false, json_encode($prep));
[$status, $r] = get("me/messages.php?chat=director", $alice);
check("v1 client messages: Alice reads the Director's chat", $status === 200 && $r["data"]["chat"] === "director"
    && ($r["data"]["items"][0]["from"] ?? null) === "Olivia" && array_column($r["data"]["with"], "name") === ["Olivia"]
    && array_column($r["data"]["chats"], "chat") === ["team", "director"], "HTTP $status " . json_encode($r));
[$prep] = change("v1 client messages: send_my_message to the Director", $alice, "send_my_message", ["body" => "Hi Olivia", "chat" => "director"]);
check("v1 client messages: the summary names the Director", strpos($prep["data"]["summary"] ?? "", "Olivia, the Director") !== false, json_encode($prep));
$last = one($pdo, "SELECT user_id, channel, sender_kind, body FROM client_messages ORDER BY id DESC LIMIT 1");
check("v1 client messages: it lands in Acme's chat with the Director", (int) $last["user_id"] === 10 && $last["channel"] === "director"
    && $last["sender_kind"] === "user" && $last["body"] === "Hi Olivia", json_encode($last));
[$status, $r] = post("api/v1/client-messages.php", $owner, ["client" => 10]);
check("v1 client messages: the Director marks their chat read", $status === 200 && $r["data"]["unread_count"] === 0, "HTTP $status " . json_encode($r));
[, $r] = get("client-messages.php", $owner);
check("v1 client messages: the Director lists every client", count($r["data"]["items"] ?? []) === count(allClientChatIds($pdo))
    && ($r["data"]["chat"] ?? null) === "director", json_encode($r));
[, $r] = get("client-messages.php?client=10", $am);
check("v1 client messages: Amy's read_client_chat never has the Director's", strpos(json_encode($r), "Olivia") === false, json_encode($r));
[$status] = get("me/messages.php?chat=director", "tok-bob");
check("v1 client messages: another client has no Director's chat", $status === 404, "HTTP $status");
$pdo->exec("DELETE FROM client_messages WHERE channel = 'director'");
$pdo->exec("DELETE FROM client_message_reads WHERE channel = 'director'");

foreach (["a super admin on the team" => $sa, "another account manager" => $am2] as $who => $token) {
    [$status] = get("client-messages.php?client=10", $token);
    check("v1 client messages: $who can't read it", $status === 404, "HTTP $status");
    refusedChange("v1 client messages: $who can't write in it", $token, "send_client_message", ["client" => 10, "body" => "Hi"], 404);
}
[, $r] = get("client-messages.php", $sa);
check("v1 client messages: a super admin's list is empty", ($r["data"]["items"] ?? null) === [], json_encode($r));
[$status] = get("client-messages.php", $alice);
check("v1 client messages: a client is refused the staff view", $status === 403, "HTTP $status");

[$prep, $done] = change("v1 client messages: send_client_message", $am, "send_client_message", ["client" => 10, "body" => "Got it, thanks"]);
check("v1 client messages: the summary names the client", strpos($prep["data"]["summary"] ?? "", "Acme Ltd") !== false, json_encode($prep));
$last = one($pdo, "SELECT sender_kind, sender_id, body FROM client_messages ORDER BY id DESC LIMIT 1");
check("v1 client messages: it lands as Amy", $last["sender_kind"] === "admin" && (int) $last["sender_id"] === 3
    && $last["body"] === "Got it, thanks" && ($done["data"]["result"]["message_id"] ?? 0) > 0, json_encode($last));
refusedChange("v1 client messages: not empty", $am, "send_client_message", ["client" => 10, "body" => "   "], 422);

[$status, $r] = post("api/v1/client-messages.php", $am, ["client" => 10]);
check("v1 client messages: Amy marks it read", $status === 200 && $r["data"]["marked"] === true && $r["data"]["unread_count"] === 0,
    "HTTP $status " . json_encode($r));
$fixtures["mark_client_chat_read"] = $r["data"] ?? null;
[$status] = post("api/v1/client-messages.php", $am2, ["client" => 10]);
check("v1 client messages: marking read needs the chat to be yours", $status === 404, "HTTP $status");

// ── 6b. The handover note ──────────────────────────────────────────────

$notes = function () use ($pdo) {
    return array_column($pdo->query("SELECT body FROM client_messages WHERE user_id = 10 AND sender_kind = 'system' ORDER BY id")->fetchAll(), "body");
};
[, $aliceBefore] = cmGet("action=count", $alice);
[, $amyBefore] = amGet("action=count", $am);

[$status] = post("api/client-team.php", $owner, ["user_id" => 10, "action" => "add", "admin_id" => 4]);
check("handover: adding an account manager says so in the chat", $status === 200 && $notes() === ["Andy is now your account manager"],
    "HTTP $status " . json_encode($notes()));
[, $r] = cmGet("action=thread", $alice);
$note = end($r["messages"]);
check("handover: the client sees it as a note from the portal", $note["side"] === "system" && $note["mine"] === false
    && $note["body"] === "Andy is now your account manager" && $note["editable_for"] === 0, json_encode($note));
[, $r] = cmGet("action=count", $alice);
check("handover: it isn't unread for the client", $r["unread"] === $aliceBefore["unread"], json_encode($r));
[, $r] = amGet("action=count", $am);
check("handover: nor for the account managers", $r["client_unread"] === $amyBefore["client_unread"], json_encode($r));
[$status] = amPost($am, ["action" => "client_edit", "client" => 10, "id" => $note["id"], "body" => "x"]);
check("handover: nobody can edit it", $status === 403, "HTTP $status");
[, $r] = get("client-messages.php?client=10&limit=1", $am);
check("v1 handover: api/v1 shows it as system, from nobody", ($r["data"]["items"][0]["side"] ?? null) === "system"
    && $r["data"]["items"][0]["from"] === null, json_encode($r));

[$status] = post("api/client-team.php", $owner, ["user_id" => 10, "action" => "remove", "admin_id" => 4]);
check("handover: taking one off says so too", $status === 200
    && $notes() === ["Andy is now your account manager", "Andy is no longer your account manager"], "HTTP $status " . json_encode($notes()));
post("api/client-team.php", $owner, ["user_id" => 10, "action" => "remove", "admin_id" => 4]);
check("handover: removing someone who isn't there writes nothing", count($notes()) === 2, json_encode($notes()));

$pdo->exec("DELETE FROM admin_user_assignments WHERE admin_id = 5 AND user_id = 10");
post("api/client-team.php", $owner, ["user_id" => 10, "action" => "add", "admin_id" => 5]);
check("handover: an admin who doesn't answer clients joining isn't announced", count($notes()) === 2, json_encode($notes()));

// Everything a person sent is read, so only the notes are left.
cmPost($alice, ["action" => "read"]);
cmPost($tia, ["action" => "read"]);
amPost($am, ["action" => "client_read", "client" => 10]);
$sent = [];
$pdo->exec("UPDATE client_messages SET created_at = NOW() - INTERVAL 20 MINUTE");
clientMessageEmailSweep($pdo, $record);
check("handover: notes never send the unread email", $sent === [], json_encode($sent));
$pdo->exec("DELETE FROM client_messages WHERE sender_kind = 'system'");

// ── 6c. The client's profile ───────────────────────────────────────────

[$status, $r] = amGet("action=client_preview&client=10", $am);
$newest = one($pdo, "SELECT MAX(id) AS id FROM client_messages WHERE user_id = 10")["id"];
check("profile: Amy gets the last 3 messages of Acme's chat", $status === 200 && $r["chat"] === "team"
    && count($r["messages"]) === 3 && end($r["messages"])["id"] === (int) $newest && is_int($r["unread"]), "HTTP $status " . json_encode($r));
[$status, $r] = amGet("action=client_preview&client=10", $owner);
check("profile: the Director sees their own chat with the client, never Amy's", $status === 200 && $r["chat"] === "director"
    && $r["messages"] === [] && $r["unread"] === 0, "HTTP $status " . json_encode($r));
foreach (["an admin who can't open the chat" => $seo, "another client's account manager" => $am2] as $who => $token) {
    [$status] = amGet("action=client_preview&client=10", $token);
    check("profile: $who gets no Messages section", $status === 404, "HTTP $status");
}
[$status] = amGet("action=client_preview&client=10", $alice);
check("profile: a client is refused", $status === 403, "HTTP $status");

// ── 7. Private ─────────────────────────────────────────────────────────

check("client messages: Tracking's Changes records nothing about them",
    (int) one($pdo, "SELECT COUNT(*) AS n FROM admin_events WHERE summary LIKE '%launch%' OR summary LIKE '%Budget%' OR action LIKE 'message.%'")["n"] === 0);
check("client messages: nobody's reading is logged in Tracking",
    (int) one($pdo, "SELECT COUNT(*) AS n FROM admin_events WHERE action = 'client.chat_read'")["n"] === 0);
check("client messages: nothing reaches the notifications inbox",
    (int) one($pdo, "SELECT COUNT(*) AS n FROM notifications WHERE body LIKE '%launch%' OR title LIKE '%launch%' OR body LIKE '%Budget%'")["n"] === 0);

// Leave the other modules the seed they expect.
$pdo->exec("DELETE FROM users WHERE id IN (13, 30)");
$pdo->exec("DELETE FROM admin_user_assignments WHERE user_id = 13");
$pdo->exec("UPDATE users SET session_token = NULL WHERE id = 11");
$pdo->exec("DELETE FROM client_messages");
$pdo->exec("DELETE FROM client_message_reads");
setSiteSetting($pdo, "mcp_clients_enabled", "0");
