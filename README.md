# fog-version-check

The service behind **`https://fogproject.org/version/`** — the thing every FOG
install asks "am I running the latest version?".

`packages/web/status/mainversion.php` POSTs the server's own `FOG_VERSION` here
and renders whatever comes back on the About page. That is the only caller in
`FOGProject/fogproject`; the JSON parameters below are a public contract with
anything else already pointed at this URL.

## Endpoints

| Request | Answer |
|---|---|
| `POST version=<FOG_VERSION>` | HTML: up to date, or the latest of every branch |
| `?stable` `?dev` `?beta` `?rc` | JSON, any combination — e.g. `{"stable":"1.6.0.0","dev":"1.6.0.7","beta":"1.6.0-beta.246","rc":"1.6.0"}` |
| `/version.php` | The bare `VERSION` constant from `config.php`. Vestigial — see that file |

`beta` is the highest `working-X.Y` branch. It is a nightly: it can have bugs, but
it does not break FOG as a whole. An alpha would be new, completely unstable work,
to use at your own risk. FOG publishes no alpha.

`?alpha` is the old name of `?beta`. It still answers with the beta version,
because callers may exist that we cannot see. Use `?beta`.

## Where each version comes from

| Branch | Source |
|---|---|
| `stable` | the highest release tag shaped `X.Y.Z` or `X.Y.Z.N` from the releases API, with `.0` appended to a three-part tag (`1.6.0` → `1.6.0.0`). A stable install reports the release tag it sits on (`fog-version.sh`), and every release so far is tagged on the stable tip. A higher release tagged off stable would break that |
| `dev-branch` | the release prefix from `packages/web/src/Base/System.php` (1.5's `lib/fog/system.class.php` as a fallback), **plus the compare API count** (`master...dev-branch`) |
| `working-X.Y` | the highest `working-X.Y` branch in the git ref list. `X.Y.0-beta` from the branch name, **plus a commit count from the GitHub compare API** |
| `rc-*` | `packages/web/src/Base/System.php` on the highest `rc-*` branch by version, found in the git ref list. No `rc-*` branch means no rc answer |

An rc branch commits its version (`1.6.0-RC-1`, `-RC-2`, …) into `System.php`,
so the source is exactly what a running RC server reports. The branch name
changes per release, so it is resolved the way the installer's
`channelToBranch` does it: highest version wins, and `rc-1.6.10` beats
`rc-1.6.2`.

That third row is the whole reason this repo exists rather than a file edited in
place on the host.

`FOG_VERSION` on a working branch is `X.Y.0-beta.` plus
the number of commits since the 1.6.0 release commit (`BETA_BASE`), which never
moves, so a release cannot lower it. Since
[GH-1513](https://github.com/FOGProject/fogproject/pull/1513) it is **generated**
at commit, checkout and install time into the gitignored
`packages/web/commons/version.php`. `System.php` on that branch holds the last
release (`1.8.1` on `working-1.9`), so it cannot supply the prefix. The branch
name does. The branch is looked up, never written down: when `working-1.6` was
deleted, a fixed name left this endpoint on `1.6.0-beta.258`.

The count is recovered from GitHub's compare API, which reports exactly that
number as `ahead_by`:

```
/repos/FOGProject/fogproject/compare/e445a422e9512ffe1a8e8ab57490dde1165f7de5...working-1.9?per_page=1&page=2
```

`per_page=1&page=2` is load-bearing. The `files[]` diff of `BETA_BASE...working-X.Y`
is attached to page 1 only, so asking for page 2 takes the response from ~2.5 MB
to ~13 KB while `ahead_by` stays present on every page. The API also rejects
any request that sends no `User-Agent`.

### API budget

Unauthenticated GitHub allows 60 API requests an hour per IP, and
`download.php` on the same host shares that IP. On 2026-11-16 this endpoint
spent 48 an hour (four calls per 300-second refresh) and the download page ran
out.

So every answer is keyed on the git refs it depends on. One fetch of
`https://github.com/FOGProject/fogproject.git/info/refs?service=git-upload-pack`
(git's own ref list, not the API, so it does not count) every 300 seconds gives
the sha of every branch and tag. An answer goes back to the API only when one
of its refs has moved, or once it is an hour old:

| Answer | Key | API call |
|---|---|---|
| `stable` | the tag list | releases list |
| `dev` | `master` + `dev-branch` shas | compare |
| `beta` | the `working-X.Y` name and sha | compare |
| `rc` | the `rc-*` branch sha | none |

With no pushes that is 3 API calls an hour. Each `bin/diagnose.php` run adds
two more.

One exception: `stable` is not pinned to the tag list while the highest
`X.Y.Z(.N)` tag has no published (non-draft, non-prerelease) release. It then
asks the releases API every 300 s, 12 an hour, until the release is published.
A release-shaped tag that is never released keeps it there: still under the
limit, but worth fixing by releasing or deleting that tag.

If the ref list itself cannot be fetched, every answer stays on the last refs
seen until it can.

## Deploy

The document root for `fogproject.org` is `/var/www/html/website`, so the served
path is **`/var/www/html/website/version`** — a clone at `/var/www/html/version`
is not reachable at `fogproject.org/version/`.

```sh
cd /var/www/html/website
mv version version.pre-repo                      # keep the old copy until this is proven
git clone https://github.com/FOGProject/fog-version-check.git version
chown -R nginx:nginx version/cache               # ONLY cache/ -- see below
php version/bin/diagnose.php
```

Only `cache/` is writable by the web user. Nothing that serves a request can
then rewrite `index.php`, which is the point of not making the checkout writable.

The `cache/*.txt` files are runtime state and gitignored. Deleting them
costs one GitHub fetch.

## Updating

```sh
cd /var/www/html/website/version && git pull && systemctl reload php-fpm
```

**The reload is not optional if opcache is set to skip timestamp checks** — the
classic symptom is replacing the file and seeing the old behavior unchanged.
`bin/diagnose.php` reports the setting.

## Diagnosing

```sh
sudo -u nginx php /var/www/html/website/version/bin/diagnose.php
```

Checks the deploy (right file on disk, opcache revalidation), GitHub (every
source, the rc branch lookup, the compare API, the rate limit) and the cache (writable, contents,
age) — independently, sharing no code with `index.php`, so it can tell you the
endpoint itself is broken. Exit status is non-zero if anything failed.

## The agent release manifest

`agent-stable.json` and `agent-stable.json.sig` are served from this repo as
**static files**, and they are what makes fog-agent self-update work. An
agent fetches the manifest to find out what a version *is* — the sha256, size
and URL of each artifact — then fetches the `.sig` beside it and verifies both
against a root compiled into its own binary.

    https://fogproject.org/version/agent-stable.json
    https://fogproject.org/version/agent-stable.json.sig

That URL is compiled into every agent (`DefaultManifestURL`), which is why the
filename names its channel: it cannot be changed for an agent already
deployed, so a beta manifest has to be a sibling file rather than a rename.

**Nothing here is trusted, and that is the design.** This service can serve
nothing, an old manifest (which the agent refuses by sequence floor) or the
real one — there is no fourth option, because only the signature decides what
an agent will install. Hosting the file is therefore free of security
consequence; the root key that would matter is offline and not in this repo.

### How it gets here

`.github/workflows/publish-agent-manifest.yml`, run from the Actions tab after
a fog-agent release (**Run workflow**, optionally naming a tag). It downloads
that release's artifacts, hashes them, merges the versions already in
`agent-stable.json`, signs, and commits both files in one commit.

It signs *here* rather than in fog-agent's release workflow because it runs
after the release exists: the artifacts it hashes are the ones people
download, so it cannot describe pre-signing bytes that Authenticode later
rewrote. Two secrets are needed, both from `build/mint-signing-ca.sh` in
fog-agent — see `docs/signing/release-signing-ca.md` there:

| Secret | Value |
|---|---|
| `FOG_AGENT_SIGNING_LEAF_KEY` | contents of `leaf.key` |
| `FOG_AGENT_SIGNING_LEAF_CRT` | contents of `leaf.crt` |

The **root** key is never here. It lives offline; its certificate is compiled
into the agent. The leaf is short-lived and reissuable under the same root, so
a leaked leaf costs a reissue and touches no deployed machine.

### Two traps

- **Serve it as a static file.** The signature is over the manifest's exact
  bytes. Anything that re-encodes the JSON — `jq`, an editor, generating it
  from `index.php` — invalidates every signature, and agents report
  `signature_invalid`, which names the wrong cause.
- **Both files move together.** The agent fetches the manifest and the `.sig`
  as two requests. A commit that updated one without the other leaves a window
  where every polling agent in the world reads a mismatched pair. The workflow
  commits them together for this reason; a manual fix must too.

### Versions accumulate

One file offers every release ever published, because `Manifest.Find()` looks a
version up by exact key. A manifest holding only the newest release answers
`no_artifact` for anything older — and naming an older version is the only
recovery from a build that installs, starts and polls perfectly well and then
behaves badly, which local rollback cannot catch. Growth is about 1.8 KB per
release. To withdraw a version, delete its key from `agent-stable.json` before
the next release merges it forward.
