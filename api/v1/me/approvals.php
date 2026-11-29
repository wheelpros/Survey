<?php

/*
| GET me/approvals.php?all=1&cursor=&limit=   my_pending_approvals
|
| The posts the team asked this client to approve (content-approval-lib.php):
| only the ones waiting for an answer, or with all=1 every post ever asked
| about, answered or not. Waiting ones first, then the newest request first.
| Each carries its approval and every round; what people typed is under
| untrusted_content. Answer with answer_content_approval (../_writes.php).
*/

require_once __DIR__ . "/_me.php";
require_once __DIR__ . "/../../content-approval-lib.php";

v1RequireMethod("GET");
v1RequireScope($p, "self:read");

ensureContentApprovalTables($pdo);

$company = trim((string) (meRow($pdo, $p)["company_name"] ?? ""));
if ($company === "") {
    v1Reply(200, ["items" => [], "next_cursor" => null]);
}

$all = ($_GET["all"] ?? "") === "1";
$limit = v1Limit();
$offset = v1IdCursor() ?? 0;

$stmt = $pdo->prepare("
    SELECT c.*, " . contentLiveAtSql("c") . " AS live_at,
           (SELECT MAX(ca.id) FROM content_approvals ca WHERE ca.content_id = c.id AND ca.status <> 'withdrawn') AS last_round
    FROM content c
    WHERE c.client = ? AND c.approval_status IS NOT NULL" . ($all ? "" : " AND c.approval_status = 'pending'") . "
    ORDER BY c.approval_status = 'pending' DESC, last_round DESC, c.id DESC
    LIMIT " . ((int) $limit + 1) . " OFFSET " . (int) $offset
);
$stmt->execute([$company]);
$rows = $stmt->fetchAll();
$rounds = contentApprovalRounds($pdo, array_column(array_slice($rows, 0, $limit), "id"));

v1Reply(200, [
    "items" => array_map(function ($r) use ($rounds) {
        return meContentItem($r, null) + [
            "waiting_for_you" => $r["approval_status"] === CONTENT_APPROVAL_PENDING,
            "approval" => contentApprovalV1(contentApprovalView($r, $rounds[(int) $r["id"]] ?? [])),
        ];
    }, array_slice($rows, 0, $limit)),
    "next_cursor" => count($rows) > $limit ? v1EncodeCursor([$offset + $limit]) : null,
]);
