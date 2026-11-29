<?php

require_once "db.php";
require_once "upload-helpers.php";
require_once "content-approval-lib.php";

header("Content-Type: application/json; charset=UTF-8");

if ($_SERVER["REQUEST_METHOD"] === "OPTIONS") {
    http_response_code(204);
    exit;
}

/*
|--------------------------------------------------------------------------
| Authenticate the portal user
|--------------------------------------------------------------------------
|
| Same guard as the other portal endpoints: the token must match a users row
| and the account must be approved.
|
*/

$headers = function_exists("getallheaders") ? getallheaders() : [];

$authorization =
    $headers["Authorization"]
    ?? $headers["authorization"]
    ?? $_SERVER["HTTP_AUTHORIZATION"]
    ?? "";

if (!preg_match('/Bearer\s+(.+)/i', $authorization, $matches)) {
    http_response_code(401);
    echo json_encode([
        "success" => false,
        "message" => "Unauthorized access.",
        "content" => []
    ]);
    exit;
}

$token = trim($matches[1]);

try {

    ensureUserProfileColumns($pdo);
    ensureContentColumns($pdo);
    ensureContentApprovalTables($pdo);

    $user = clientFromSessionToken($pdo, $token);

    if (!$user) {
        http_response_code(401);
        echo json_encode([
            "success" => false,
            "message" => "Invalid session token.",
            "content" => []
        ]);
        exit;
    }

} catch (Throwable $e) {

    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Authentication database error.",
        "content" => []
    ]);
    exit;
}

/*
|--------------------------------------------------------------------------
| Published content for this user's client
|--------------------------------------------------------------------------
|
| A post with no client is public - every approved user sees it. A post with
| a client only reaches users whose company_name matches, which is what the
| Client dropdown on admin-content-form.html selects from.
|
| Drafts stay out of it entirely, and a scheduled post stays out until its
| own date and time have passed (contentIsLiveSql() in db.php). `live_at` is
| that moment - the scheduled one, or the creation time for "Publish
| immediately" - and is what the list is sorted by and the Dashboard
| calendar files each post under.
|
| With ?approval=1 (content.html), a post the team asked the client to
| approve (content-approval-lib.php) is in the list too, live or not: the
| client reviews it there before it goes out. Its status is "approval"
| until it is live. Every post carries its approval, or null. The Dashboard
| and Forms leave the flag off and keep to live posts.
|
| `created_by` holds an admins.id, but content.html prints the value straight
| into the "Created by" field - so resolve it to a name here, exactly as
| api/admin-content.php does.
|
*/

$company = trim($user["company_name"] ?? "");
$withApproval = ($_GET["approval"] ?? "") === "1";

try {

    $stmt = $pdo->prepare("
        SELECT
            c.id,
            c.title,
            c.client,
            c.link,
            c.caption,
            c.content_type,
            c.type_label,
            c.platform,
            c.category,
            c.orientation,
            c.media_path,
            c.media_paths,
            c.post_date,
            c.post_time,
            c.publish_now,
            IF(" . contentIsLiveSql("c") . ", 'published', 'approval') AS status,
            c.approval_status,
            c.created_at,
            c.updated_at,
            " . contentLiveAtSql("c") . " AS live_at,

            COALESCE(a.name, 'Unknown') AS created_by

        FROM content c

        LEFT JOIN admins a
            ON a.id = c.created_by

        WHERE (
                " . contentIsLiveSql("c") . "
             OR (? = 1 AND c.approval_status IS NOT NULL AND ? <> '' AND c.client = ?)
          )
          AND (
                c.client IS NULL
             OR c.client = ''
             OR (? <> '' AND c.client = ?)
          )

        ORDER BY live_at DESC, c.id DESC
    ");

    $stmt->execute([contentNow(), contentNow(), $withApproval ? 1 : 0, $company, $company, $company, $company]);

    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // The files the team shared with the client (never the team's own),
    // downloaded through api/attachment.php with this same token.
    ensureAttachmentsTable($pdo);
    $files = attachmentsFor($pdo, CLIENT_FILES_OWNER, array_column($rows, "id"));

    $rounds = contentApprovalRounds($pdo, array_column($rows, "id"));

    // Every image on the post, for the detail panel's thumbnails.
    foreach ($rows as &$row) {
        $row["approval"] = contentApprovalView($row, $rounds[(int) $row["id"]] ?? []);
        unset($row["approval_status"]);
        $row["images"] = contentImages($row);
        unset($row["media_paths"]);
        $row["files"] = $files[(int) $row["id"]] ?? [];
    }
    unset($row);

    echo json_encode([
        "success" => true,
        "content" => $rows
    ], JSON_UNESCAPED_UNICODE);

} catch (Throwable $e) {

    http_response_code(500);
    echo json_encode([
        "success" => false,
        "message" => "Failed to load content.",
        "content" => []
    ]);
}
