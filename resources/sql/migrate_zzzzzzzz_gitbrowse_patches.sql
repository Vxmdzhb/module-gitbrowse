-- Git, v9: patches. A member proposes a branch (of a repository of theirs on
-- the git server, or of an http(s) address) to a forge repository; each update
-- becomes a new revision gitweb keeps as refs/patches/<number>/<revision>.
-- Reviewers comment on the whole patch or on single lines of its diff, approve
-- or ask for changes, and the repository's owner merges it.
--
--   forge_patch           a patch: number (per repository), title, text,
--                         where it comes from, the branch it goes to, state
--   forge_patch_revision  each revision's commit
--   forge_patch_review    approvals and requests for changes, per revision
--   forge_patch_comment   comments: on the patch, or on a line of a file of a
--                         revision (path, side, line), and replies to them
--
-- Page: WORDING_GIT_PATCHES ('git_patches', GitPatchesController).
-- Idempotent; `tools/module.php purge gitbrowse` drops it all.

ALTER TABLE `forge_repo` ADD COLUMN IF NOT EXISTS `patch_seq` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `issue_seq`;

CREATE TABLE IF NOT EXISTS `forge_patch` (
    `id`             INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `repo_id`        INT UNSIGNED NOT NULL,
    `number`         INT UNSIGNED NOT NULL,
    `title`          VARCHAR(200) NOT NULL,
    `body`           TEXT         NOT NULL,
    `author_id`      BINARY(16)   NULL,
    `source_repo_id` INT UNSIGNED NULL,
    `source_url`     VARCHAR(512) NOT NULL DEFAULT '',
    `source_branch`  VARCHAR(200) NOT NULL,
    `target_branch`  VARCHAR(200) NOT NULL,
    `state`          ENUM('open','merged','closed') NOT NULL DEFAULT 'open',
    `revisions`      INT UNSIGNED NOT NULL DEFAULT 0,
    `merged_commit`  CHAR(40)     NOT NULL DEFAULT '',
    `merged_by`      BINARY(16)   NULL,
    `created_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `updated_at`     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `closed_at`      TIMESTAMP    NULL DEFAULT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uq_forge_patch_number` (`repo_id`, `number`),
    KEY `idx_forge_patch_state` (`repo_id`, `state`, `updated_at`),
    KEY `idx_forge_patch_author` (`author_id`, `state`),
    CONSTRAINT `fk_forge_patch_repo` FOREIGN KEY (`repo_id`) REFERENCES `forge_repo` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forge_patch_source` FOREIGN KEY (`source_repo_id`) REFERENCES `forge_repo` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_forge_patch_author` FOREIGN KEY (`author_id`) REFERENCES `user` (`id`) ON DELETE SET NULL,
    CONSTRAINT `fk_forge_patch_merger` FOREIGN KEY (`merged_by`) REFERENCES `user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_patch_revision` (
    `patch_id`   INT UNSIGNED NOT NULL,
    `revision`   INT UNSIGNED NOT NULL,
    `head`       CHAR(40)     NOT NULL,
    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`patch_id`, `revision`),
    CONSTRAINT `fk_forge_patch_revision_patch` FOREIGN KEY (`patch_id`) REFERENCES `forge_patch` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_patch_review` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `patch_id`   INT UNSIGNED NOT NULL,
    `revision`   INT UNSIGNED NOT NULL,
    `author_id`  BINARY(16)   NULL,
    `verdict`    ENUM('approve','changes') NOT NULL,
    `body`       TEXT         NOT NULL,
    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_forge_patch_review_patch` (`patch_id`, `revision`),
    CONSTRAINT `fk_forge_patch_review_patch` FOREIGN KEY (`patch_id`) REFERENCES `forge_patch` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forge_patch_review_author` FOREIGN KEY (`author_id`) REFERENCES `user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `forge_patch_comment` (
    `id`         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `patch_id`   INT UNSIGNED NOT NULL,
    `revision`   INT UNSIGNED NOT NULL,
    `parent_id`  INT UNSIGNED NULL,
    `author_id`  BINARY(16)   NULL,
    `path`       VARCHAR(500) NOT NULL DEFAULT '',
    `side`       ENUM('new','old') NOT NULL DEFAULT 'new',
    `line`       INT UNSIGNED NOT NULL DEFAULT 0,
    `body`       TEXT         NOT NULL,
    `created_at` TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_forge_patch_comment_patch` (`patch_id`, `id`),
    CONSTRAINT `fk_forge_patch_comment_patch` FOREIGN KEY (`patch_id`) REFERENCES `forge_patch` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forge_patch_comment_parent` FOREIGN KEY (`parent_id`) REFERENCES `forge_patch_comment` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_forge_patch_comment_author` FOREIGN KEY (`author_id`) REFERENCES `user` (`id`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ── Page ─────────────────────────────────────────────────────────────────────
INSERT IGNORE INTO `page` (url_id, i18n, file_name, template, controller, hidden, comments)
VALUES ('WORDING_GIT_PATCHES', 1, 'git_patches', 1, 1, 0, 0);

UPDATE `page` SET `module` = 'gitbrowse' WHERE `module` = '' AND `file_name` = 'git_patches';

INSERT IGNORE INTO `page_closure` (ancestor, descendant)
SELECT id, id FROM `page` WHERE url_id = 'WORDING_GIT_PATCHES';

INSERT IGNORE INTO `page_meta` (page_id, title, description)
SELECT id, '', '' FROM `page` WHERE url_id = 'WORDING_GIT_PATCHES';

-- Patches are public, like issues.
INSERT IGNORE INTO `page_robots` (page_id, `index`, follow)
SELECT id, 1, 1 FROM `page` WHERE url_id = 'WORDING_GIT_PATCHES';
