-- A client account's chats, behind messages.html (api/client-messages.php)
-- and the Clients tab of admin-messages.html. channel 'team' is the chat with
-- its account managers, 'director' the one the Director starts.
--
-- A message hangs straight off the account's id: user_id is the owner's
-- users.id, as in every other client table, and the sender is a kind ('user',
-- 'admin' or 'system') plus an id. Whoever is on the account, and whoever is
-- its account manager today, reads the whole team chat.
--
-- client_message_reads holds each person's read marker (the id of the last
-- message they have seen) and how far they have been emailed about unread
-- messages. client_message_jobs keeps the email sweep to once a minute.
--
-- Private: the client's people and the staff side of that one chat only -
-- the account managers never see the Director's chat, nor the Director theirs,
-- nor anyone else on the client's team either. Nothing here is copied into
-- notifications or the event log.
--
-- Added lazily by ensureClientMessageTables() in api/db.php; this file is the
-- manual version.

CREATE TABLE IF NOT EXISTS client_messages (
  id          BIGINT AUTO_INCREMENT PRIMARY KEY,
  user_id     INT         NOT NULL,
  channel     VARCHAR(10) NOT NULL DEFAULT 'team',
  sender_kind VARCHAR(10) NOT NULL,
  sender_id   INT         NOT NULL,
  sender_name VARCHAR(190) NOT NULL DEFAULT '',
  body        TEXT        NOT NULL,
  created_at  TIMESTAMP   NOT NULL DEFAULT CURRENT_TIMESTAMP,
  edited_at   TIMESTAMP       NULL DEFAULT NULL,
  deleted_at  TIMESTAMP       NULL DEFAULT NULL,
  KEY idx_account (user_id, id),
  KEY idx_chat (user_id, channel, id),
  KEY idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_message_reads (
  user_id          INT         NOT NULL,
  channel          VARCHAR(10) NOT NULL DEFAULT 'team',
  reader_kind      VARCHAR(10) NOT NULL,
  reader_id        INT         NOT NULL,
  last_read_id     BIGINT      NOT NULL DEFAULT 0,
  emailed_up_to_id BIGINT      NOT NULL DEFAULT 0,
  PRIMARY KEY (user_id, channel, reader_kind, reader_id),
  KEY idx_reader (reader_kind, reader_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS client_message_jobs (
  name   VARCHAR(40) NOT NULL PRIMARY KEY,
  ran_at TIMESTAMP   NOT NULL DEFAULT '2000-01-01 00:00:00'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO client_message_jobs (name) VALUES ('email_sweep');

-- Edit and delete (a sender's own message, for 5 minutes - api/message-edits.php).
-- For a table made before them; ensureMessageEditColumns() does this lazily.
-- ALTER TABLE client_messages ADD COLUMN edited_at TIMESTAMP NULL DEFAULT NULL;
-- ALTER TABLE client_messages ADD COLUMN deleted_at TIMESTAMP NULL DEFAULT NULL;

-- The Director's own chat (channel). For tables made before it; ensureClientChatChannels() does this lazily.
-- ALTER TABLE client_messages ADD COLUMN channel VARCHAR(10) NOT NULL DEFAULT 'team' AFTER user_id, ADD KEY idx_chat (user_id, channel, id);
-- ALTER TABLE client_message_reads ADD COLUMN channel VARCHAR(10) NOT NULL DEFAULT 'team' AFTER user_id, DROP PRIMARY KEY, ADD PRIMARY KEY (user_id, channel, reader_kind, reader_id);
