<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Forge;

use PDO;
use PDOException;

/**
 * The patch tables: patches, their revisions, reviews and comments. As in
 * {@see ForgeRepository}, a database error answers "nothing" (null, [],
 * false, 0).
 *
 * @phpstan-type Patch array{id:int, repo_id:int, number:int, title:string, body:string, author:string,
 *     author_name:string, source_repo_id:int, source_dir:string, source_url:string, source_branch:string,
 *     target_branch:string, state:string, revisions:int, merged_commit:string, merged_by_name:string,
 *     created_at:string, updated_at:string, closed_at:string, comments:int}
 * @phpstan-type Revision array{revision:int, head:string, created_at:string}
 * @phpstan-type Review array{id:int, revision:int, author:string, author_name:string, verdict:string,
 *     body:string, created_at:string}
 * @phpstan-type PatchComment array{id:int, revision:int, parent_id:int, author:string, author_name:string,
 *     path:string, side:string, line:int, body:string, created_at:string}
 */
final class PatchRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** @return list<Patch> a page of a repository's patches, most recently updated first */
    public function patches(int $repoId, string $state, int $limit, int $offset): array
    {
        return $this->patchRows(
            'p.repo_id = :r AND p.state = :s ORDER BY p.updated_at DESC, p.id DESC LIMIT '
                . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset),
            [':r' => $repoId, ':s' => $state],
        );
    }

    public function count(int $repoId, string $state): int
    {
        return $this->int('SELECT COUNT(*) FROM forge_patch WHERE repo_id = :r AND state = :s', [':r' => $repoId, ':s' => $state]);
    }

    /** Open patches one account has against one repository. */
    public function openBy(int $repoId, string $authorHex): int
    {
        return $this->int(
            "SELECT COUNT(*) FROM forge_patch WHERE repo_id = :r AND author_id = UNHEX(:a) AND state = 'open'",
            [':r' => $repoId, ':a' => $authorHex],
        );
    }

    /** @return Patch|null */
    public function patch(int $repoId, int $number): ?array
    {
        return $this->patchRows('p.repo_id = :r AND p.number = :n', [':r' => $repoId, ':n' => $number])[0] ?? null;
    }

    /**
     * Create a patch (no revision yet). Its number, or 0. Numbers count up per
     * repository, apart from the issues'.
     */
    public function create(int $repoId, string $authorHex, string $title, string $body, ?int $sourceRepoId,
                           string $sourceUrl, string $sourceBranch, string $targetBranch): int
    {
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('UPDATE forge_repo SET patch_seq = LAST_INSERT_ID(patch_seq + 1) WHERE id = :r')
                ->execute([':r' => $repoId]);
            $seq = $this->pdo->query('SELECT LAST_INSERT_ID()');
            $number = $seq === false ? 0 : self::i($seq->fetchColumn());
            if ($number <= 0) {
                $this->pdo->rollBack();
                return 0;
            }
            $this->pdo->prepare(
                'INSERT INTO forge_patch (repo_id, number, title, body, author_id, source_repo_id, source_url,
                                          source_branch, target_branch)
                 VALUES (:r, :n, :t, :b, UNHEX(:a), :sr, :su, :sb, :tb)'
            )->execute([':r' => $repoId, ':n' => $number, ':t' => $title, ':b' => $body, ':a' => $authorHex,
                        ':sr' => $sourceRepoId, ':su' => $sourceUrl, ':sb' => $sourceBranch, ':tb' => $targetBranch]);
            $this->pdo->commit();
            return $number;
        } catch (PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return 0;
        }
    }

    /** Remove a patch that never got its first revision. */
    public function discard(int $patchId): bool
    {
        return $this->exec('DELETE FROM forge_patch WHERE id = :i AND revisions = 0', [':i' => $patchId]);
    }

    /** Record revision `$revision` (the next one) at `$head`. */
    public function addRevision(int $patchId, int $revision, string $head): bool
    {
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('INSERT INTO forge_patch_revision (patch_id, revision, head) VALUES (:p, :r, :h)')
                ->execute([':p' => $patchId, ':r' => $revision, ':h' => $head]);
            $up = $this->pdo->prepare('UPDATE forge_patch SET revisions = :r, updated_at = NOW() WHERE id = :p AND revisions = :prev');
            $up->execute([':r' => $revision, ':p' => $patchId, ':prev' => $revision - 1]);
            if ($up->rowCount() !== 1) {
                $this->pdo->rollBack();
                return false;
            }
            $this->pdo->commit();
            return true;
        } catch (PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return false;
        }
    }

    public function revisionHead(int $patchId, int $revision): string
    {
        $rows = $this->rows('SELECT head FROM forge_patch_revision WHERE patch_id = :p AND revision = :r',
            [':p' => $patchId, ':r' => $revision]);
        return self::s($rows[0]['head'] ?? null);
    }

    /** @return list<Revision> oldest first */
    public function revisions(int $patchId): array
    {
        $out = [];
        foreach ($this->rows('SELECT revision, head, created_at FROM forge_patch_revision WHERE patch_id = :p ORDER BY revision', [':p' => $patchId]) as $r) {
            $out[] = ['revision' => self::i($r['revision'] ?? null), 'head' => self::s($r['head'] ?? null),
                      'created_at' => self::s($r['created_at'] ?? null)];
        }
        return $out;
    }

    public function setState(int $patchId, string $state): bool
    {
        return $this->exec(
            "UPDATE forge_patch SET state = :s, updated_at = NOW(), closed_at = IF(:s2 = 'open', NULL, NOW()) WHERE id = :i AND state <> 'merged'",
            [':s' => $state, ':s2' => $state, ':i' => $patchId],
        );
    }

    public function markMerged(int $patchId, string $commit, string $byHex): bool
    {
        return $this->exec(
            "UPDATE forge_patch SET state = 'merged', merged_commit = :c, merged_by = UNHEX(:b), updated_at = NOW(), closed_at = NOW()
              WHERE id = :i AND state = 'open'",
            [':c' => $commit, ':b' => $byHex, ':i' => $patchId],
        );
    }

    public function addReview(int $patchId, int $revision, string $authorHex, string $verdict, string $body): bool
    {
        return $this->exec(
            'INSERT INTO forge_patch_review (patch_id, revision, author_id, verdict, body) VALUES (:p, :r, UNHEX(:a), :v, :b)',
            [':p' => $patchId, ':r' => $revision, ':a' => $authorHex, ':v' => $verdict, ':b' => $body],
        ) && $this->touch($patchId);
    }

    /** @return list<Review> oldest first */
    public function reviews(int $patchId): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT v.id, v.revision, LOWER(HEX(v.author_id)) AS author, COALESCE(u.username, '') AS author_name,
                    v.verdict, v.body, v.created_at
               FROM forge_patch_review v LEFT JOIN user u ON u.id = v.author_id
              WHERE v.patch_id = :p ORDER BY v.id LIMIT 1000",
            [':p' => $patchId],
        ) as $r) {
            $out[] = ['id' => self::i($r['id'] ?? null), 'revision' => self::i($r['revision'] ?? null),
                      'author' => self::s($r['author'] ?? null), 'author_name' => self::s($r['author_name'] ?? null),
                      'verdict' => self::s($r['verdict'] ?? null) === 'approve' ? 'approve' : 'changes',
                      'body' => self::s($r['body'] ?? null), 'created_at' => self::s($r['created_at'] ?? null)];
        }
        return $out;
    }

    public function addComment(int $patchId, int $revision, ?int $parentId, string $authorHex, string $path,
                               string $side, int $line, string $body): bool
    {
        return $this->exec(
            'INSERT INTO forge_patch_comment (patch_id, revision, parent_id, author_id, path, side, line, body)
             VALUES (:p, :r, :pa, UNHEX(:a), :f, :s, :l, :b)',
            [':p' => $patchId, ':r' => $revision, ':pa' => $parentId, ':a' => $authorHex, ':f' => $path,
             ':s' => $side, ':l' => $line, ':b' => $body],
        ) && $this->touch($patchId);
    }

    /** @return PatchComment|null */
    public function comment(int $patchId, int $id): ?array
    {
        foreach ($this->comments($patchId) as $c) {
            if ($c['id'] === $id) {
                return $c;
            }
        }
        return null;
    }

    /** @return list<PatchComment> oldest first */
    public function comments(int $patchId): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT c.id, c.revision, COALESCE(c.parent_id, 0) AS parent_id, LOWER(HEX(c.author_id)) AS author,
                    COALESCE(u.username, '') AS author_name, c.path, c.side, c.line, c.body, c.created_at
               FROM forge_patch_comment c LEFT JOIN user u ON u.id = c.author_id
              WHERE c.patch_id = :p ORDER BY c.id LIMIT 5000",
            [':p' => $patchId],
        ) as $r) {
            $out[] = ['id' => self::i($r['id'] ?? null), 'revision' => self::i($r['revision'] ?? null),
                      'parent_id' => self::i($r['parent_id'] ?? null), 'author' => self::s($r['author'] ?? null),
                      'author_name' => self::s($r['author_name'] ?? null), 'path' => self::s($r['path'] ?? null),
                      'side' => self::s($r['side'] ?? null) === 'old' ? 'old' : 'new', 'line' => self::i($r['line'] ?? null),
                      'body' => self::s($r['body'] ?? null), 'created_at' => self::s($r['created_at'] ?? null)];
        }
        return $out;
    }

    private function touch(int $patchId): bool
    {
        return $this->exec('UPDATE forge_patch SET updated_at = NOW() WHERE id = :p', [':p' => $patchId]);
    }

    /**
     * @param array<string,mixed> $args
     * @return list<Patch>
     */
    private function patchRows(string $whereAndOrder, array $args): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT p.id, p.repo_id, p.number, p.title, p.body, LOWER(HEX(p.author_id)) AS author,
                    COALESCE(a.username, '') AS author_name, COALESCE(p.source_repo_id, 0) AS source_repo_id,
                    COALESCE(sr.dir, '') AS source_dir, p.source_url, p.source_branch, p.target_branch, p.state,
                    p.revisions, p.merged_commit, COALESCE(m.username, '') AS merged_by_name,
                    p.created_at, p.updated_at, p.closed_at,
                    (SELECT COUNT(*) FROM forge_patch_comment c WHERE c.patch_id = p.id) AS comments
               FROM forge_patch p
               LEFT JOIN user a ON a.id = p.author_id
               LEFT JOIN user m ON m.id = p.merged_by
               LEFT JOIN forge_repo sr ON sr.id = p.source_repo_id
              WHERE {$whereAndOrder}",
            $args,
        ) as $r) {
            $state = self::s($r['state'] ?? null);
            $out[] = [
                'id'             => self::i($r['id'] ?? null),
                'repo_id'        => self::i($r['repo_id'] ?? null),
                'number'         => self::i($r['number'] ?? null),
                'title'          => self::s($r['title'] ?? null),
                'body'           => self::s($r['body'] ?? null),
                'author'         => self::s($r['author'] ?? null),
                'author_name'    => self::s($r['author_name'] ?? null),
                'source_repo_id' => self::i($r['source_repo_id'] ?? null),
                'source_dir'     => self::s($r['source_dir'] ?? null),
                'source_url'     => self::s($r['source_url'] ?? null),
                'source_branch'  => self::s($r['source_branch'] ?? null),
                'target_branch'  => self::s($r['target_branch'] ?? null),
                'state'          => in_array($state, ['merged', 'closed'], true) ? $state : 'open',
                'revisions'      => self::i($r['revisions'] ?? null),
                'merged_commit'  => self::s($r['merged_commit'] ?? null),
                'merged_by_name' => self::s($r['merged_by_name'] ?? null),
                'created_at'     => self::s($r['created_at'] ?? null),
                'updated_at'     => self::s($r['updated_at'] ?? null),
                'closed_at'      => self::s($r['closed_at'] ?? null),
                'comments'       => self::i($r['comments'] ?? null),
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $args
     * @return list<array<string,mixed>>
     */
    private function rows(string $sql, array $args): array
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($args);
            /** @var list<array<string,mixed>> $rows */
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            return $rows;
        } catch (PDOException) {
            return [];
        }
    }

    /** @param array<string,mixed> $args */
    private function int(string $sql, array $args): int
    {
        try {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($args);
            return self::i($stmt->fetchColumn());
        } catch (PDOException) {
            return 0;
        }
    }

    /** @param array<string,mixed> $args */
    private function exec(string $sql, array $args): bool
    {
        try {
            return $this->pdo->prepare($sql)->execute($args);
        } catch (PDOException) {
            return false;
        }
    }

    private static function s(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private static function i(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }
}
