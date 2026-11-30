-- Teardown for the Git module (tools/module.php purge gitbrowse): the forge's
-- tables (repositories the site knows, tokens, issues, patches, webhooks — the
-- repositories themselves stay on the git server), the pages, and any
-- now-orphaned navbar rows. `tools/install.php --schema-only` puts it back.

DROP TABLE IF EXISTS `forge_patch_comment`;
DROP TABLE IF EXISTS `forge_patch_review`;
DROP TABLE IF EXISTS `forge_patch_revision`;
DROP TABLE IF EXISTS `forge_patch`;
DROP TABLE IF EXISTS `forge_webhook`;
DROP TABLE IF EXISTS `forge_issue_label`;
DROP TABLE IF EXISTS `forge_label`;
DROP TABLE IF EXISTS `forge_issue_comment`;
DROP TABLE IF EXISTS `forge_issue`;
DROP TABLE IF EXISTS `forge_token`;
DROP TABLE IF EXISTS `forge_repo`;

DELETE FROM `page` WHERE `module` = 'gitbrowse';   -- cascades to meta/robots/closure/navbar_internal

-- A nav entry whose page is gone is dangling: delete its id-allocator row,
-- which cascades to the entry (navbar_entry.id references navbar_entry_ids).
-- Allocator rows with no entry at all are removed too.
DELETE nid FROM `navbar_entry_ids` nid
  JOIN `navbar_entry` ne ON ne.id = nid.id
  LEFT JOIN `navbar_internal` ni ON ni.id = ne.id
  LEFT JOIN `navbar_external` nx ON nx.id = ne.id
 WHERE ni.id IS NULL AND nx.id IS NULL;
DELETE nid FROM `navbar_entry_ids` nid
  LEFT JOIN `navbar_entry` ne ON ne.id = nid.id
 WHERE ne.id IS NULL;
