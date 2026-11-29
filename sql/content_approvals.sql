-- The client approving a post before it goes out (api/content-approval-lib.php).
--
-- content.approval_status is the latest state: NULL (never asked), pending,
-- approved, changes_requested, or edited (approved, then changed). Each ask
-- is a round in content_approvals: who asked and when, with an optional note
-- for the client, then who on the client's account answered, with their
-- comment. A round the team took back is 'withdrawn'.
--
-- Added lazily by ensureContentApprovalTables(); this file is the manual version.

ALTER TABLE content ADD COLUMN approval_status VARCHAR(20) NULL DEFAULT NULL;

CREATE TABLE IF NOT EXISTS content_approvals (
  id             INT AUTO_INCREMENT PRIMARY KEY,
  content_id     INT          NOT NULL,
  status         VARCHAR(20)  NOT NULL DEFAULT 'pending',
  prior_status   VARCHAR(20)      NULL,     -- the post's approval_status when asked, for a take-back
  requested_by   INT          NOT NULL,
  requested_name VARCHAR(190) NOT NULL DEFAULT '',
  request_note   TEXT             NULL,
  requested_at   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
  answered_by    INT              NULL,
  answered_name  VARCHAR(190)     NULL,
  comment        TEXT             NULL,
  answered_at    TIMESTAMP        NULL DEFAULT NULL,
  KEY idx_content (content_id, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
