<?php
declare(strict_types=1);

namespace AstrX\GitBrowse;

use AstrX\I18n\Translator;
use AstrX\Routing\UrlGenerator;
use AstrX\Search\Tab\SearchHit;
use AstrX\Search\Tab\SearchTab;
use AstrX\Search\Tab\SearchTabPage;

/**
 * The Search page's "Code" tab: the repositories on the git server whose name
 * or description holds every word of the query. Each result opens the
 * repository in the site's git browser.
 */
final class GitBrowseTab implements SearchTab
{
    public function __construct(
        private readonly GitBrowseClient $client,
        private readonly Translator $t,
        private readonly UrlGenerator $urlGen,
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
        $hits = [];
        foreach (GitBrowseClient::filterRepos($r['repos'], $query) as $repo) {
            $name = str_ends_with($repo['name'], '.git') && strlen($repo['name']) > 4
                ? substr($repo['name'], 0, -4) : $repo['name'];
            $hits[] = new SearchHit(
                title:    $name,
                url:      $this->urlGen->toPage($slug, ['repo' => $repo['name']]),
                snippet:  $repo['description'],
                meta:     $repo['last_commit_ts'] > 0 ? [gmdate('Y-m-d', $repo['last_commit_ts'])] : [],
                external: false,
            );
        }
        // Every match on the first page: a git server has tens of repositories, not thousands.
        return new SearchTabPage(true, $page === 1 ? $hits : [], 0, false, $more);
    }
}
