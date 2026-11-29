<?php
declare(strict_types=1);

namespace AstrX\GitBrowse;

use AstrX\GitBrowse\Forge\ForgeRepository;
use AstrX\I18n\Translator;
use AstrX\Routing\UrlGenerator;
use AstrX\Search\Tab\SearchHit;
use AstrX\Search\Tab\SearchTab;
use AstrX\Search\Tab\SearchTabPage;

/**
 * The Search page's "Code" tab: the repositories on the git server whose name
 * or description holds every word of the query, then the lines of code that
 * hold it literally (gitweb's /search.json, default branches). Unlisted
 * repositories of the forge are left out of both. Each result opens in the
 * site's git browser.
 */
final class GitBrowseTab implements SearchTab
{
    public function __construct(
        private readonly GitBrowseClient $client,
        private readonly Translator $t,
        private readonly UrlGenerator $urlGen,
        private readonly ForgeRepository $forgeRepos,
    ) {}

    public function key(): string
    {
        return 'git';
    }

    public function label(): string
    {
        $this->t->load('GitBrowse');
        return $this->t->t('gitbrowse.tab');
    }

    public function order(): int
    {
        return 40;
    }

    public function search(string $query, int $page): SearchTabPage
    {
        $this->t->load('GitBrowse');
        $slug = $this->t->t('WORDING_GITBROWSE');
        $more = $this->urlGen->toPage($slug, ['q' => $query]);
        $r = $this->client->repos();
        if (!$r['ok']) {
            return SearchTabPage::unavailable($more);
        }
        $owned = [];
        foreach ($this->forgeRepos->allRepos() as $f) {
            $owned[$f['dir']] = $f;
        }
        $listed = array_values(array_filter($r['repos'], static fn (array $x): bool => ($owned[$x['name']]['visibility'] ?? 'public') !== 'unlisted'));
        $label = static function (string $dir) use ($owned): string {
            if (isset($owned[$dir])) {
                return $owned[$dir]['owner_name'] . '/' . $owned[$dir]['name'];
            }
            return str_ends_with($dir, '.git') && strlen($dir) > 4 ? substr($dir, 0, -4) : $dir;
        };
        $hits = [];
        foreach (GitBrowseClient::filterRepos($listed, $query) as $repo) {
            $name = $label($repo['name']);
            $hits[] = new SearchHit(
                title:    $name,
                url:      $this->urlGen->toPage($slug, ['repo' => $repo['name']]),
                snippet:  $repo['description'],
                meta:     $repo['last_commit_ts'] > 0 ? [gmdate('Y-m-d', $repo['last_commit_ts'])] : [],
                external: false,
            );
        }
        // The code itself, in the listed repositories only.
        if ($listed !== []) {
            $code = $this->client->searchCode($query, array_map(static fn (array $x): string => $x['name'], $listed), 50);
            foreach ($code['results'] as $m) {
                $hits[] = new SearchHit(
                    title:    $label($m['repo']) . ': ' . $m['path'] . ':' . $m['line'],
                    url:      $this->urlGen->toPage($slug, ['repo' => $m['repo'], 'view' => 'blob', 'path' => $m['path']] + ($m['ref'] !== '' ? ['ref' => $m['ref']] : [])),
                    snippet:  trim($m['text']),
                    meta:     [],
                    external: false,
                );
            }
        }
        // Every match on the first page: a git server has tens of repositories, not thousands.
        return new SearchTabPage(true, $page === 1 ? $hits : [], 0, false, $more);
    }
}
