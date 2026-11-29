-- Git, v8: the forge. Members own repositories on the git server, push to
-- them with tokens, and keep issues and webhooks beside them.
--
--   forge_repo           a repository a member owns: its directory on the git
--                        server is <owner>.<name>; unlisted ones stay out of
--                        the lists and the search but open for anyone with
--                        the link; a mirror copies an upstream address
--   forge_token          a member's push tokens (only their SHA-256 is kept)
--   forge_issue          an issue: number (per repository), title, text,
--                        state, assignee
--   forge_issue_comment  the comments under an issue
--   forge_label          a repository's labels
--   forge_issue_label    which labels an issue carries
--   forge_webhook        an address told about pushes and issues, signed with
--                        the hook's secret
--
-- Pages:
--   WORDING_GIT_FORGE   ('git_forge', GitForgeController): the member's
--                        repositories, tokens, settings and webhooks; in the
--                        user menu
--   WORDING_GIT_ISSUES  ('git_issues', GitIssuesController): a repository's issues
--   git-auth, git-hook   (i18n = 0, no template): where gitweb asks whether a
--                        push is allowed and reports what it moved; they need
--                        the forge secret
-- Idempotent; `tools/module.php purge gitbrowse` drops it all.

CREATE TABLE IF NOT EXISTS `forge_repo` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `owner_id`    BINARY(16)   NOT NULL,
    `name`        VARCHAR(40)  NOT NULL,
    `dir`         VARCHAR(110) NOT NULL,
    `description` VARCHAR(500) NOT NULL DEFAULT '',
    `visibility`  ENUM('public','unlisted') NOT NULL DEFAULT 'public',
    `mirror_url`  VARCHAR(512) NOT NULL DEFAULT '',
    `issue_seq`   INT UNSIGNED NOT NULL DEFAULT 0,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_forge_repo_dir` (`dir`),
    UNIQUE KEY `uq_forge_repo_owner_name` (`owner_id`, `name`),
    CONSTRAINT `fk_forge_repo_owner` FOREIGN KEY (`owner_id`) REFERENCES `user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_token` (
    `id`           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `user_id`      BINARY(16)   NOT NULL,
    `name`         VARCHAR(64)  NOT NULL,
    `token_hash`   CHAR(64)     NOT NULL,
    `created_at`   TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `last_used_at` TIMESTAMP    NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_forge_token_hash` (`token_hash`),
    KEY `idx_forge_token_user` (`user_id`),
    CONSTRAINT `fk_forge_token_user` FOREIGN KEY (`user_id`) REFERENCES `user` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_issue` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `repo_id`     INT UNSIGNED NOT NULL,
    `number`      INT UNSIGNED NOT NULL,
    `title`       VARCHAR(200) NOT NULL,
    `body`        TEXT         NOT NULL,
    `author_id`   BINARY(16)   NULL,
    `assignee_id` BINARY(16)   NULL,
    `state`       ENUM('open','closed') NOT NULL DEFAULT 'open',
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_at`   TIMESTAMP    NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_forge_issue_number` (`repo_id`, `number`),
    KEY `idx_forge_issue_state` (`repo_id`, `state`, `updated_at`),
    CONSTRAINT `fk_forge_issue_repo` FOREIGN KEY (`repo_id`) REFERENCES `forge_repo` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forge_issue_author` FOREIGN KEY (`author_id`) REFERENCES `user` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_forge_issue_assignee` FOREIGN KEY (`assignee_id`) REFERENCES `user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_issue_comment` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `issue_id`   INT UNSIGNED NOT NULL,
    `author_id`  BINARY(16)   NULL,
    `body`       TEXT         NOT NULL,
    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_forge_issue_comment_issue` (`issue_id`, `id`),
    CONSTRAINT `fk_forge_issue_comment_issue` FOREIGN KEY (`issue_id`) REFERENCES `forge_issue` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forge_issue_comment_author` FOREIGN KEY (`author_id`) REFERENCES `user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_label` (
    `id`      INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `repo_id` INT UNSIGNED NOT NULL,
    `name`    VARCHAR(40)  NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_forge_label_name` (`repo_id`, `name`),
    CONSTRAINT `fk_forge_label_repo` FOREIGN KEY (`repo_id`) REFERENCES `forge_repo` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_issue_label` (
    `issue_id` INT UNSIGNED NOT NULL,
    `label_id` INT UNSIGNED NOT NULL,
    PRIMARY KEY (`issue_id`, `label_id`),
    CONSTRAINT `fk_forge_issue_label_issue` FOREIGN KEY (`issue_id`) REFERENCES `forge_issue` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forge_issue_label_label` FOREIGN KEY (`label_id`) REFERENCES `forge_label` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_webhook` (
    `id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `repo_id`     INT UNSIGNED NOT NULL,
    `url`         VARCHAR(512) NOT NULL,
    `secret`      VARCHAR(64)  NOT NULL,
    `events`      VARCHAR(32)  NOT NULL DEFAULT 'push,issues',
    `active`      TINYINT(1)   NOT NULL DEFAULT 1,
    `last_status` SMALLINT     NULL DEFAULT NULL,
    `last_error`  VARCHAR(255) NOT NULL DEFAULT '',
    `last_at`     TIMESTAMP    NULL DEFAULT NULL,
    `created_at`  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_forge_webhook_repo` (`repo_id`),
    CONSTRAINT `fk_forge_webhook_repo` FOREIGN KEY (`repo_id`) REFERENCES `forge_repo` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Pages ────────────────────────────────────────────────────────────────────
INSERT IGNORE INTO `page` (url_id, i18n, file_name, template, controller, hidden, comments)
VALUES
    ('WORDING_GIT_FORGE',  1, 'git_forge',  1, 1, 0, 0),
    ('WORDING_GIT_ISSUES', 1, 'git_issues', 1, 1, 0, 0),
    ('git-auth',           0, 'git_auth',   0, 1, 0, 0),
    ('git-hook',           0, 'git_hook',   0, 1, 0, 0);

UPDATE `page` SET `module` = 'gitbrowse'
 WHERE `module` = '' AND `file_name` IN ('git_forge', 'git_issues', 'git_auth', 'git_hook');

INSERT IGNORE INTO `page_closure` (ancestor, descendant)
SELECT id, id FROM `page` WHERE url_id IN ('WORDING_GIT_FORGE', 'WORDING_GIT_ISSUES', 'git-auth', 'git-hook');

-- The member page sits under the user root, beside the other account pages.
INSERT IGNORE INTO `page_closure` (ancestor, descendant)
SELECT a.id, d.id FROM `page` a, `page` d
 WHERE a.url_id = 'WORDING_USER' AND d.url_id = 'WORDING_GIT_FORGE';

INSERT IGNORE INTO `page_meta` (page_id, title, description)
SELECT id, '', '' FROM `page` WHERE url_id IN ('WORDING_GIT_FORGE', 'WORDING_GIT_ISSUES', 'git-auth', 'git-hook');

-- Issues are public and worth indexing; the rest is personal or machinery.
INSERT IGNORE INTO `page_robots` (page_id, `index`, follow)
SELECT id, IF(url_id = 'WORDING_GIT_ISSUES', 1, 0), IF(url_id = 'WORDING_GIT_ISSUES', 1, 0)
  FROM `page` WHERE url_id IN ('WORDING_GIT_FORGE', 'WORDING_GIT_ISSUES', 'git-auth', 'git-hook');

-- ── User navbar entry ("Repositories") ───────────────────────────────────────
SET @gf_page_id     := (SELECT id FROM `page` WHERE url_id = 'WORDING_GIT_FORGE' LIMIT 1);
SET @gf_navbar_id   := (SELECT id FROM `navbar` WHERE name = 'user' LIMIT 1);
SET @gf_pin_id      := (
    SELECT id FROM `navbar_pin` WHERE navbar_id = @gf_navbar_id AND sort_mode = 0
     ORDER BY sort_order ASC, id ASC LIMIT 1
);
SET @gf_pin_id      := COALESCE(@gf_pin_id, (
    SELECT id FROM `navbar_pin` WHERE navbar_id = @gf_navbar_id ORDER BY sort_order ASC, id ASC LIMIT 1
));
SET @gf_existing    := (
    SELECT ni.id FROM `navbar_internal` ni
      JOIN `navbar_entry` e  ON e.id = ni.id
      JOIN `navbar_pin`   np ON np.id = e.pin_id
     WHERE ni.page_id = @gf_page_id AND np.navbar_id = @gf_navbar_id LIMIT 1
);
INSERT INTO `navbar_entry_ids` (id)
SELECT NULL WHERE @gf_page_id IS NOT NULL AND @gf_pin_id IS NOT NULL AND @gf_existing IS NULL;
SET @gf_nav_id := COALESCE(@gf_existing, LAST_INSERT_ID());
INSERT IGNORE INTO `navbar_entry` (id, pin_id, internal, name, i18n, active, sort_order)
SELECT @gf_nav_id, @gf_pin_id, 1, 'WORDING_GIT_FORGE', 1, 1, 16
 WHERE @gf_page_id IS NOT NULL AND @gf_pin_id IS NOT NULL AND @gf_nav_id IS NOT NULL;
INSERT IGNORE INTO `navbar_internal` (id, page_id)
SELECT @gf_nav_id, @gf_page_id
 WHERE @gf_page_id IS NOT NULL AND @gf_nav_id IS NOT NULL;
