<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Forge;

use PDO;
use PDOException;

/**
 * The forge's tables: repositories members own, push tokens, issues and their
 * comments and labels, webhooks. Every method answers a plain value and
 * turns a database error into "nothing" (null, [], false, 0): callers show a
 * generic failure rather than a stack trace.
 *
 * @phpstan-type Repo array{id:int, owner:string, owner_name:string, name:string, dir:string,
 *     description:string, visibility:string, mirror_url:string, created_at:string, open_issues:int}
 * @phpstan-type Token array{id:int, name:string, created_at:string, last_used_at:string}
 * @phpstan-type Issue array{id:int, number:int, title:string, body:string, state:string,
 *     author:string, author_name:string, assignee:string, assignee_name:string,
 *     created_at:string, updated_at:string, closed_at:string, comments:int, labels:list<string>}
 * @phpstan-type Comment array{id:int, author:string, author_name:string, body:string, created_at:string}
 * @phpstan-type Label array{id:int, name:string}
 * @phpstan-type Webhook array{id:int, url:string, secret:string, events:list<string>, active:bool,
 *     last_status:int, last_error:string, last_at:string}
 */
final class ForgeRepository
{
    private const string REPO_COLS = "r.id, LOWER(HEX(r.owner_id)) AS owner, COALESCE(u.username, '') AS owner_name,
        r.name, r.dir, r.description, r.visibility, r.mirror_url, r.created_at,
        (SELECT COUNT(*) FROM forge_issue i WHERE i.repo_id = r.id AND i.state = 'open') AS open_issues";

    public function __construct(private readonly PDO $pdo) {}

    // ── repositories ─────────────────────────────────────────────────────────

    /** @return Repo|null */
    public function repoByDir(string $dir): ?array
    {
        $rows = $this->repos('r.dir = :d', [':d' => $dir]);
        return $rows[0] ?? null;
    }

    /** @return Repo|null */
    public function repoById(int $id): ?array
    {
        $rows = $this->repos('r.id = :i', [':i' => $id]);
        return $rows[0] ?? null;
    }

    /** @return list<Repo> */
    public function reposOf(string $ownerHex): array
    {
        return $this->repos('r.owner_id = UNHEX(:o)', [':o' => $ownerHex]);
    }

    /** @return list<Repo> every repository the forge knows */
    public function allRepos(): array
    {
        return $this->repos('1 = 1', []);
    }

    /** @return list<string> Managed directories eligible for public discovery. */
    public function publicDirs(): array
    {
        $rows = $this->rows("SELECT dir FROM forge_repo WHERE visibility = 'public'", []);
        return array_map(static fn(array $r): string => self::s($r['dir'] ?? null), $rows);
    }

    public function countOf(string $ownerHex): int
    {
        return $this->int('SELECT COUNT(*) FROM forge_repo WHERE owner_id = UNHEX(:o)', [':o' => $ownerHex]);
    }

    /** The new repository's id, or 0 (taken name, database error). */
    public function createRepo(string $ownerHex, string $name, string $dir, string $description, string $visibility, string $mirrorUrl): int
    {
        try {
            $this->pdo->prepare(
                'INSERT INTO forge_repo (owner_id, name, dir, description, visibility, mirror_url)
                 VALUES (UNHEX(:o), :n, :d, :ds, :v, :m)'
            )->execute([':o' => $ownerHex, ':n' => $name, ':d' => $dir, ':ds' => $description, ':v' => $visibility, ':m' => $mirrorUrl]);
            return (int) $this->pdo->lastInsertId();
        } catch (PDOException) {
            return 0;
        }
    }

    public function updateRepo(int $id, string $description, string $visibility): bool
    {
        return $this->exec('UPDATE forge_repo SET description = :d, visibility = :v WHERE id = :i',
            [':d' => $description, ':v' => $visibility, ':i' => $id]);
    }

    public function deleteRepo(int $id): bool
    {
        return $this->exec('DELETE FROM forge_repo WHERE id = :i', [':i' => $id]);
    }

    // ── accounts ─────────────────────────────────────────────────────────────

    /**
     * A live account by username (as the database compares it).
     *
     * @return array{id:string, username:string, type:int}|null
     */
    public function accountByName(string $username): ?array
    {
        $row = $this->row('SELECT LOWER(HEX(id)) AS id, username, type FROM user WHERE username = :u AND deleted = 0 LIMIT 1', [':u' => $username]);
        if ($row === null) {
            return null;
        }
        return ['id' => self::s($row['id'] ?? null), 'username' => self::s($row['username'] ?? null), 'type' => self::i($row['type'] ?? null)];
    }

    // ── tokens ───────────────────────────────────────────────────────────────

    /** @return list<Token> */
    public function tokensOf(string $userHex): array
    {
        $out = [];
        foreach ($this->rows('SELECT id, name, created_at, last_used_at FROM forge_token WHERE user_id = UNHEX(:u) ORDER BY id DESC', [':u' => $userHex]) as $r) {
            $out[] = ['id' => self::i($r['id'] ?? null), 'name' => self::s($r['name'] ?? null),
                      'created_at' => self::s($r['created_at'] ?? null), 'last_used_at' => self::s($r['last_used_at'] ?? null)];
        }
        return $out;
    }

    public function countTokens(string $userHex): int
    {
        return $this->int('SELECT COUNT(*) FROM forge_token WHERE user_id = UNHEX(:u)', [':u' => $userHex]);
    }

    public function createToken(string $userHex, string $name, string $hash): bool
    {
        return $this->exec('INSERT INTO forge_token (user_id, name, token_hash) VALUES (UNHEX(:u), :n, :h)',
            [':u' => $userHex, ':n' => $name, ':h' => $hash]);
    }

    public function deleteToken(int $id, string $userHex): bool
    {
        try {
            $stmt = $this->pdo->prepare('DELETE FROM forge_token WHERE id = :i AND user_id = UNHEX(:u)');
            $stmt->execute([':i' => $id, ':u' => $userHex]);
            return $stmt->rowCount() === 1;
        } catch (PDOException) {
            return false;
        }
    }

    /** True if $hash is one of the account's tokens; marks it used. */
    public function useToken(string $userHex, string $hash): bool
    {
        try {
            $stmt = $this->pdo->prepare('UPDATE forge_token SET last_used_at = NOW() WHERE user_id = UNHEX(:u) AND token_hash = :h');
            $stmt->execute([':u' => $userHex, ':h' => $hash]);
            if ($stmt->rowCount() === 1) {
                return true;
            }
            // Used twice in the same second: the row matched without changing.
            return $this->int('SELECT COUNT(*) FROM forge_token WHERE user_id = UNHEX(:u) AND token_hash = :h', [':u' => $userHex, ':h' => $hash]) === 1;
        } catch (PDOException) {
            return false;
        }
    }

    // ── issues ───────────────────────────────────────────────────────────────

    /**
     * A page of a repository's issues, most recently updated first.
     *
     * @return list<Issue>
     */
    public function issues(int $repoId, string $state, int $labelId, int $limit, int $offset): array
    {
        $where = 'i.repo_id = :r AND i.state = :s';
        $args  = [':r' => $repoId, ':s' => $state];
        if ($labelId > 0) {
            $where .= ' AND EXISTS (SELECT 1 FROM forge_issue_label il WHERE il.issue_id = i.id AND il.label_id = :l)';
            $args[':l'] = $labelId;
        }
        return $this->issueRows($where . ' ORDER BY i.updated_at DESC, i.id DESC LIMIT ' . max(1, min(200, $limit)) . ' OFFSET ' . max(0, $offset), $args);
    }

    public function issueCount(int $repoId, string $state, int $labelId = 0): int
    {
        $sql  = 'SELECT COUNT(*) FROM forge_issue i WHERE i.repo_id = :r AND i.state = :s';
        $args = [':r' => $repoId, ':s' => $state];
        if ($labelId > 0) {
            $sql .= ' AND EXISTS (SELECT 1 FROM forge_issue_label il WHERE il.issue_id = i.id AND il.label_id = :l)';
            $args[':l'] = $labelId;
        }
        return $this->int($sql, $args);
    }

    /** @return Issue|null */
    public function issue(int $repoId, int $number): ?array
    {
        return $this->issueRows('i.repo_id = :r AND i.number = :n', [':r' => $repoId, ':n' => $number])[0] ?? null;
    }

    /** The new issue's number, or 0. Numbers count up per repository. */
    public function createIssue(int $repoId, string $authorHex, string $title, string $body): int
    {
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('UPDATE forge_repo SET issue_seq = LAST_INSERT_ID(issue_seq + 1) WHERE id = :r')->execute([':r' => $repoId]);
            $seq = $this->pdo->query('SELECT LAST_INSERT_ID()');
            $number = $seq === false ? 0 : self::i($seq->fetchColumn());
            if ($number <= 0) {
                $this->pdo->rollBack();
                return 0;
            }
            $this->pdo->prepare(
                'INSERT INTO forge_issue (repo_id, number, title, body, author_id) VALUES (:r, :n, :t, :b, UNHEX(:a))'
            )->execute([':r' => $repoId, ':n' => $number, ':t' => $title, ':b' => $body, ':a' => $authorHex]);
            $this->pdo->commit();
            return $number;
        } catch (PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return 0;
        }
    }

    public function setState(int $issueId, string $state): bool
    {
        return $this->exec(
            "UPDATE forge_issue SET state = :s, updated_at = NOW(), closed_at = IF(:s2 = 'closed', NOW(), NULL) WHERE id = :i",
            [':s' => $state, ':s2' => $state, ':i' => $issueId]
        );
    }

    public function setAssignee(int $issueId, ?string $userHex): bool
    {
        return $this->exec('UPDATE forge_issue SET assignee_id = UNHEX(:a), updated_at = NOW() WHERE id = :i',
            [':a' => $userHex, ':i' => $issueId]);
    }

    /** @return list<Comment> */
    public function comments(int $issueId): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT c.id, LOWER(HEX(c.author_id)) AS author, COALESCE(u.username, '') AS author_name, c.body, c.created_at
               FROM forge_issue_comment c LEFT JOIN user u ON u.id = c.author_id
              WHERE c.issue_id = :i ORDER BY c.id LIMIT 1000",
            [':i' => $issueId]
        ) as $r) {
            $out[] = ['id' => self::i($r['id'] ?? null), 'author' => self::s($r['author'] ?? null),
                      'author_name' => self::s($r['author_name'] ?? null), 'body' => self::s($r['body'] ?? null),
                      'created_at' => self::s($r['created_at'] ?? null)];
        }
        return $out;
    }

    public function addComment(int $issueId, string $authorHex, string $body): bool
    {
        return $this->exec('INSERT INTO forge_issue_comment (issue_id, author_id, body) VALUES (:i, UNHEX(:a), :b)',
                [':i' => $issueId, ':a' => $authorHex, ':b' => $body])
            && $this->exec('UPDATE forge_issue SET updated_at = NOW() WHERE id = :i', [':i' => $issueId]);
    }

    /** @return list<Label> */
    public function labels(int $repoId): array
    {
        $out = [];
        foreach ($this->rows('SELECT id, name FROM forge_label WHERE repo_id = :r ORDER BY name', [':r' => $repoId]) as $r) {
            $out[] = ['id' => self::i($r['id'] ?? null), 'name' => self::s($r['name'] ?? null)];
        }
        return $out;
    }

    public function addLabel(int $repoId, string $name): bool
    {
        return $this->exec('INSERT IGNORE INTO forge_label (repo_id, name) VALUES (:r, :n)', [':r' => $repoId, ':n' => $name]);
    }

    public function deleteLabel(int $labelId, int $repoId): bool
    {
        return $this->exec('DELETE FROM forge_label WHERE id = :l AND repo_id = :r', [':l' => $labelId, ':r' => $repoId]);
    }

    /** @return list<int> */
    public function issueLabelIds(int $issueId): array
    {
        return array_map(static fn (array $r): int => self::i($r['label_id'] ?? null),
            $this->rows('SELECT label_id FROM forge_issue_label WHERE issue_id = :i', [':i' => $issueId]));
    }

    /**
     * Give an issue exactly these labels (ids of the repository's own labels).
     *
     * @param list<int> $labelIds
     */
    public function setIssueLabels(int $issueId, int $repoId, array $labelIds): bool
    {
        try {
            $this->pdo->beginTransaction();
            $this->pdo->prepare('DELETE FROM forge_issue_label WHERE issue_id = :i')->execute([':i' => $issueId]);
            $add = $this->pdo->prepare(
                'INSERT IGNORE INTO forge_issue_label (issue_id, label_id)
                 SELECT :i, id FROM forge_label WHERE id = :l AND repo_id = :r'
            );
            foreach (array_unique($labelIds) as $l) {
                $add->execute([':i' => $issueId, ':l' => $l, ':r' => $repoId]);
            }
            $this->pdo->prepare('UPDATE forge_issue SET updated_at = NOW() WHERE id = :i')->execute([':i' => $issueId]);
            $this->pdo->commit();
            return true;
        } catch (PDOException) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            return false;
        }
    }

    // ── webhooks ─────────────────────────────────────────────────────────────

    /** @return list<Webhook> */
    public function webhooks(int $repoId): array
    {
        $out = [];
        foreach ($this->rows('SELECT id, url, secret, events, active, last_status, last_error, last_at FROM forge_webhook WHERE repo_id = :r ORDER BY id', [':r' => $repoId]) as $r) {
            $events = array_values(array_filter(explode(',', self::s($r['events'] ?? null)), static fn (string $e): bool => $e !== ''));
            $out[] = ['id' => self::i($r['id'] ?? null), 'url' => self::s($r['url'] ?? null), 'secret' => self::s($r['secret'] ?? null),
                      'events' => $events, 'active' => self::i($r['active'] ?? null) === 1,
                      'last_status' => self::i($r['last_status'] ?? null), 'last_error' => self::s($r['last_error'] ?? null),
                      'last_at' => self::s($r['last_at'] ?? null)];
        }
        return $out;
    }

    public function countWebhooks(int $repoId): int
    {
        return $this->int('SELECT COUNT(*) FROM forge_webhook WHERE repo_id = :r', [':r' => $repoId]);
    }

    /** @param list<string> $events */
    public function addWebhook(int $repoId, string $url, string $secret, array $events): bool
    {
        return $this->exec('INSERT INTO forge_webhook (repo_id, url, secret, events) VALUES (:r, :u, :s, :e)',
            [':r' => $repoId, ':u' => $url, ':s' => $secret, ':e' => implode(',', $events)]);
    }

    public function deleteWebhook(int $id, int $repoId): bool
    {
        return $this->exec('DELETE FROM forge_webhook WHERE id = :i AND repo_id = :r', [':i' => $id, ':r' => $repoId]);
    }

    public function recordDelivery(int $id, int $status, string $error): bool
    {
        return $this->exec('UPDATE forge_webhook SET last_status = :s, last_error = :e, last_at = NOW() WHERE id = :i',
            [':s' => $status, ':e' => mb_substr($error, 0, 255), ':i' => $id]);
    }

    // ── plumbing ─────────────────────────────────────────────────────────────

    /**
     * @param array<string,mixed> $args
     * @return list<Repo>
     */
    private function repos(string $where, array $args): array
    {
        $out = [];
        foreach ($this->rows('SELECT ' . self::REPO_COLS . " FROM forge_repo r LEFT JOIN user u ON u.id = r.owner_id WHERE {$where} ORDER BY r.dir", $args) as $r) {
            $out[] = [
                'id'          => self::i($r['id'] ?? null),
                'owner'       => self::s($r['owner'] ?? null),
                'owner_name'  => self::s($r['owner_name'] ?? null),
                'name'        => self::s($r['name'] ?? null),
                'dir'         => self::s($r['dir'] ?? null),
                'description' => self::s($r['description'] ?? null),
                'visibility'  => self::s($r['visibility'] ?? null) === 'unlisted' ? 'unlisted' : 'public',
                'mirror_url'  => self::s($r['mirror_url'] ?? null),
                'created_at'  => self::s($r['created_at'] ?? null),
                'open_issues' => self::i($r['open_issues'] ?? null),
            ];
        }
        return $out;
    }

    /**
     * @param array<string,mixed> $args
     * @return list<Issue>
     */
    private function issueRows(string $whereAndOrder, array $args): array
    {
        $out = [];
        foreach ($this->rows(
            "SELECT i.id, i.number, i.title, i.body, i.state, i.created_at, i.updated_at, i.closed_at,
                    LOWER(HEX(i.author_id)) AS author, COALESCE(a.username, '') AS author_name,
                    LOWER(HEX(i.assignee_id)) AS assignee, COALESCE(s.username, '') AS assignee_name,
                    (SELECT COUNT(*) FROM forge_issue_comment c WHERE c.issue_id = i.id) AS comments,
                    (SELECT GROUP_CONCAT(l.name ORDER BY l.name SEPARATOR '\\n') FROM forge_issue_label il
                       JOIN forge_label l ON l.id = il.label_id WHERE il.issue_id = i.id) AS labels
               FROM forge_issue i
               LEFT JOIN user a ON a.id = i.author_id
               LEFT JOIN user s ON s.id = i.assignee_id
              WHERE {$whereAndOrder}",
            $args
        ) as $r) {
            $labels = self::s($r['labels'] ?? null);
            $out[] = [
                'id'            => self::i($r['id'] ?? null),
                'number'        => self::i($r['number'] ?? null),
                'title'         => self::s($r['title'] ?? null),
                'body'          => self::s($r['body'] ?? null),
                'state'         => self::s($r['state'] ?? null) === 'closed' ? 'closed' : 'open',
                'author'        => self::s($r['author'] ?? null),
                'author_name'   => self::s($r['author_name'] ?? null),
                'assignee'      => self::s($r['assignee'] ?? null),
                'assignee_name' => self::s($r['assignee_name'] ?? null),
                'created_at'    => self::s($r['created_at'] ?? null),
                'updated_at'    => self::s($r['updated_at'] ?? null),
                'closed_at'     => self::s($r['closed_at'] ?? null),
                'comments'      => self::i($r['comments'] ?? null),
                'labels'        => $labels === '' ? [] : explode("\n", $labels),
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

    /**
     * @param array<string,mixed> $args
     * @return array<string,mixed>|null
     */
    private function row(string $sql, array $args): ?array
    {
        return $this->rows($sql, $args)[0] ?? null;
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
