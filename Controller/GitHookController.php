<?php
declare(strict_types=1);

namespace AstrX\GitBrowse\Controller;

use AstrX\GitBrowse\Forge\ForgeService;
use AstrX\GitBrowse\GitBrowseConfig;
use AstrX\Http\Request;
use AstrX\Kernel\AbstractController;
use AstrX\Result\DiagnosticsCollector;
use AstrX\Result\Result;

/**
 * /git-hook: gitweb reports a push. A POST with the forge secret and a JSON
 * body `{"repo":…, "user":…, "updates":[{"ref":…, "before":…, "after":…}]}`;
 * the repository's webhooks are told (ForgeService::pushed). 204, or 400 for
 * a body that isn't one.
 */
final class GitHookController extends AbstractController
{
    private const int MAX_BODY = 262144;
    private const int MAX_UPDATES = 100;

    public function __construct(
        DiagnosticsCollector            $collector,
        private readonly Request        $request,
        private readonly GitBrowseConfig $config,
        private readonly ForgeService   $forge,
    ) {
        parent::__construct($collector);
    }

    /** @return Result<mixed> */
    public function handle(): Result
    {
        if (!GitAuthController::secretOk($this->config, $this->request)) {
            GitAuthController::reply($this->config->forgeEnabled() ? 403 : 404, "no\n");
            exit;
        }
        $raw = (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY);
        $parsed = self::parse($raw);
        if ($parsed === null) {
            GitAuthController::reply(400, "bad request\n");
            exit;
        }
        $this->forge->pushed($parsed['repo'], $parsed['user'], $parsed['updates']);
        GitAuthController::reply(204, '');
        exit;
    }

    /**
     * The push report, checked, or null.
     *
     * @return array{repo:string, user:string, updates:list<array{ref:string, before:string, after:string}>}|null
     */
    public static function parse(string $raw): ?array
    {
        $d = json_decode($raw, true);
        if (!is_array($d) || !is_string($d['repo'] ?? null) || !is_string($d['user'] ?? null) || !is_array($d['updates'] ?? null)) {
            return null;
        }
        if (preg_match('/^[A-Za-z0-9_][A-Za-z0-9._-]{0,127}$/', $d['repo']) !== 1
            || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $d['user']) !== 1) {
            return null;
        }
        $hex = static fn (mixed $v): bool => is_string($v) && preg_match('/^([0-9a-f]{40}|[0-9a-f]{64})$/', $v) === 1;
        $updates = [];
        foreach (array_slice($d['updates'], 0, self::MAX_UPDATES) as $u) {
            if (!is_array($u) || !is_string($u['ref'] ?? null) || !$hex($u['before'] ?? null) || !$hex($u['after'] ?? null)) {
                continue;
            }
            if (preg_match('#^refs/[A-Za-z0-9._/-]{1,250}$#', $u['ref']) !== 1 || str_contains($u['ref'], '..')) {
                continue;
            }
            /** @var string $before */
            $before = $u['before'];
            /** @var string $after */
            $after = $u['after'];
            $updates[] = ['ref' => $u['ref'], 'before' => $before, 'after' => $after];
        }
        return ['repo' => $d['repo'], 'user' => $d['user'], 'updates' => $updates];
    }
}
