# astrx/module-gitbrowse

Browse git repositories inside the site: files, code, history and commits — the **Git browser** module of [AstrX](https://github.com/Vxmdzhb/astrx).

![A repository on the site's Code page](docs/screenshot.png)

- Module key: `gitbrowse` (switch it on in the site's `resources/config/Modules.config.php`)
- Pages: `git_browse`, `admin_config_gitbrowse`, `git_forge`, `git_issues`, `git_patches`, and the
  endpoints `git-auth` and `git-hook`
- Requires: `astrx/auth`, `astrx/cms`, `astrx/config`, `astrx/csrf`, `astrx/http`, `astrx/i18n`, `astrx/kernel`, `astrx/module`, `astrx/module-search`, `astrx/result`, `astrx/routing`, `astrx/session`, `astrx/template`

The Code page lists the repositories of a git server and lets visitors walk
through them without leaving the site, in the site's theme and without
JavaScript: a repository's files and README, a file's code with line numbers,
the history page by page, and each commit with its colour-coded diff, plus
branches and a `git clone` line. Each file has a **blame** view (who last
changed each line, and when) and a **raw** download; every directory and tag
downloads as a `.tar.gz`; the **Releases** tab lists the tags, newest first,
with their notes. Downloads pass through the site, so gitweb never needs to be
public, and they are sent with a sandboxing Content-Security-Policy and
`nosniff`, so a file in a repository can never run as part of the site.

The repository list has a search box, and the site's Search page gets a
**Code** tab ([module-search](https://github.com/Vxmdzhb/module-search)) that
finds repositories by name and description, and lines of code across them
(`!git` jumps to it). Every repository has an Atom feed of its latest
commits.

The server is [gitweb](https://github.com/Vxmdzhb/gitweb), from
[astrx-suite](https://github.com/Vxmdzhb/astrx-suite): the site reads its JSON
API and draws the pages itself. Point the site at it in **Admin → Git
server**:

| Setting | |
|---|---|
| Server address | where the site reaches gitweb, e.g. `http://127.0.0.1:8801`, or `http://gitweb:8801` inside Docker |
| Public address | where visitors clone from (shown as `git clone <address>/<repo>.git`); empty hides the line |
| User, Password | the account, when gitweb runs with `--auth`; an empty password field keeps the saved one |
| Timeout | seconds to wait for gitweb (1–10) |

The page saves to `GitBrowse.config.php` and then checks the connection by
listing the repositories. Every name, branch and path from the server is
checked before use, answers are capped in size, and code is shown as text,
never run or rendered.

## The forge

With the forge on, members own repositories on the git server:

- **Repositories** (user menu): create one, or a pull mirror of an http(s)
  address, public or unlisted (out of the lists and the search, open to
  anyone with the link: there are no private repositories); describe it,
  delete it. Its directory on gitweb is `<owner>.<name>`.
- **Push tokens**: `git push` over HTTP with the username and a token. Only
  the token's SHA-256 is kept. gitweb asks `/git-auth` before it reads a push;
  only the owner, not banned, may push, and nobody pushes to a mirror.
- **Issues**: title, text, labels, assignee, open or closed, comments. Members
  open and comment (links need the same trust level as comments); the owner
  and staff label, assign, close and reopen; an author may close their own.
- **Patches**: a member proposes a branch of a repository of their own (or,
  with mirrors on, of an http(s) address) to someone's repository. Each
  update is a new revision, and earlier ones stay readable. The page shows
  the conversation, the commits, and the changes with numbered lines: anyone
  signed in comments on a line or on the whole patch and replies, and "what
  changed since the revision before" shows only the update. The owner and
  staff approve or ask for changes, and merge (a merge commit or a
  fast-forward) once the newest revision is approved; gitweb refuses if the
  patch or the branch moved since the page was shown. Mirrors take none.
- **Webhooks**: a signed JSON POST (`X-AstrX-Signature: sha256=…`) on every
  push (gitweb reports it to `/git-hook`), issue change and patch event. Addresses must be
  public http(s); through a proxy such as Tor's SOCKS port they may be onion
  addresses. Needs PHP's curl extension.

Switch it on in **Admin → Git server**: a secret shared with gitweb (16+
characters, or have the page generate one), the trust level needed to
create a repository, how many each member may own, mirrors, webhooks and
their proxy. Start gitweb with the same secret:

    gitweb --root /srv/repos --forge-secret-file /etc/gitweb/forge-secret \
      --forge-auth-url http://127.0.0.1:8080/git-auth \
      --forge-hook-url http://127.0.0.1:8080/git-hook \
      --mirror-proxy socks5h://127.0.0.1:9050

and expose only gitweb's clone and push paths (`/<repo>/info/refs`,
`/<repo>/git-upload-pack`, `/<repo>/git-receive-pack`) to visitors, under the
public address.

It ships its own templates, catalogs (en, it), default configuration and SQL in
`resources/`; the site overrides any of them from its own `resources/`.

AstrX isn't on Packagist and doesn't tag versions: you install from each
repository's `main`, and your `composer.lock` pins the exact commit. Tell
Composer where to find the package and the AstrX packages it depends on:

```json
{
    "minimum-stability": "dev",
    "prefer-stable": true,
    "repositories": [
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module-gitbrowse" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/result" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/support" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/config" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/auth" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/api" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/http" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/i18n" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/session" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/kernel" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/routing" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/template" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/captcha" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/csrf" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/error-handler" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/identicon" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/image" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/mail" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/injector" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/pagination" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/cms" },
        { "type": "vcs", "url": "https://github.com/Vxmdzhb/module-search" }
    ]
}
```

Then:

```sh
composer require astrx/module-gitbrowse:dev-main
```

After that, list `AstrX\GitBrowse\GitBrowseModule::class` in the
site's `ApplicationModules::INSTALLED` and run the installer to create its
tables. See [modules](https://github.com/Vxmdzhb/astrx/blob/main/docs/MODULES.md).

Issues and pull requests are welcome here. [AstrX](https://github.com/Vxmdzhb/astrx)
is the site that puts all the packages together.

## License

Released under the [Do Whatever License](LICENSE), with a code of conduct
in the same spirit: [CODE_OF_CONDUCT](CODE_OF_CONDUCT).
