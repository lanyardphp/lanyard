# Releasing

The five packages are released together, at one version: `release_version` in [`bin/release/repos`](bin/release/repos), which also names every repository and its push URL. A release is built and tested locally, then pushed by hand. Nothing is published from GitHub Actions while the repositories are private: [`release.yml`](.github/workflows/release.yml) runs CI's full set and the conformance plans on `workflow_dispatch`, and has no publish job.

`bin/release/publish` without `--push` is the dry run: it builds the export of this repository, the five split repositories and the example app with their `v<release_version>` tags, scans them for private content, tests them as a stranger gets them, and prints the commands of the go list below, read from this file. It takes no outward step. Each split builds on the `main` its repository was last released with, which it reads first; the first release, before those repositories exist, sets `release_first=1` instead ("Later releases").

## The go list (0.1.0, private repositories)

Every outward step, in order. Each one is Robert's: he runs it, or tells a session to. Nothing is created or pushed before that.

`lanyardphp/lanyard`, the monorepo, is developed on GitHub, and others merge into its `main`, so the release reaches it as a pull request like any other change: the branch `release/0.1.0`. `bin/release/publish` builds its export but never pushes it. Nothing ever pushes to `main` or force-pushes. The split repositories and the example app come after, built from the merged `main` at `v0.1.0`, as a separate step; they matter only once the repositories are public ("When the repos go public").

1. **Robert** lets Git push by URL with `gh`'s credentials, once per machine (the scripts push to the URLs in `bin/release/repos`, never to a configured remote, and never put a token in a URL):

   ```bash
   gh auth status        # signed in, with write access to lanyardphp
   gh auth setup-git
   ```

2. **Robert** checks that the release branch is on GitHub, pushed like any other branch:

   ```bash
   gh api repos/lanyardphp/lanyard/branches/release/0.1.0 --jq .commit.sha
   ```

3. **Robert** checks that its pull request into `main` is open:

   ```bash
   gh pr view release/0.1.0 -R lanyardphp/lanyard --json state,baseRefName --jq '"\(.state) into \(.baseRefName)"'
   ```

4. **Robert** merges `main` into the branch in a clone, in a fresh folder: git merges the commits `main` gained since the branch was cut, conflicts are resolved by hand, and every check and the release's dry run (which `bin/ci/all` leaves out) run on the merged result before the pull request is merged:

   ```bash
   mkdir release-0.1.0 && cd release-0.1.0
   gh repo clone lanyardphp/lanyard lanyard-release -- --branch release/0.1.0
   cd lanyard-release
   git merge origin/main                 # resolve any conflict by hand, then git commit
   composer install && npm ci
   (cd tests/relying-party && composer install)
   bin/ci/all                            # every check, on the merged result
   release_first=1 bin/release/publish   # the release's dry run, on the merged result
   git push origin release/0.1.0
   gh pr merge release/0.1.0 --merge
   ```

5. **Robert** tags the merged `main`:

   ```bash
   gh api repos/lanyardphp/lanyard/git/refs -f ref=refs/tags/v0.1.0 -f sha="$(gh api repos/lanyardphp/lanyard/commits/main --jq .sha)"
   ```

6. **Robert**, as a separate step, creates the six repositories that don't exist yet and pushes the release to them, each with its `v0.1.0` tag as its first commit. `bin/release/publish` builds them from the checkout it runs in, so it runs from the merged `main` at `v0.1.0`, in a clone of the tag in a fresh folder, never from a branch or its export, which would miss what `main` gained before the merge. With `--push` it refuses any other commit: `HEAD` must be the one `v0.1.0` tags, on `origin/main`:

   ```bash
   mkdir release-v0.1.0 && cd release-v0.1.0
   gh repo clone lanyardphp/lanyard lanyard-v0.1.0 -- --branch v0.1.0
   cd lanyard-v0.1.0
   composer install && npm ci
   (cd tests/relying-party && composer install)
   gh repo create lanyardphp/lanyard-core --private
   gh repo create lanyardphp/lanyard-keyring --private
   gh repo create lanyardphp/lanyard-laravel --private
   gh repo create lanyardphp/lanyard-directory --private
   gh repo create lanyardphp/lanyard-connect --private
   gh repo create lanyardphp/example-app --private
   release_first=1 bin/release/publish --push lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app
   ```

7. **Robert** checks each repository has the tag:

   ```bash
   for repo in lanyard lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app; do
       printf '%s: ' "$repo"; gh api "repos/lanyardphp/$repo/tags" --jq '[.[].name] | join(" ")'
   done
   ```

`bin/release/publish --push` without names pushes all six repositories. It refuses to start anywhere but at the commit tagged `v0.1.0` on `origin/main`, and while the checkout has uncommitted changes: it pushes what's built from `HEAD`, but its tests run connect's install block as it is on disk. No token or secret is needed while nothing publishes from Actions. The split repositories and the example app carry no workflow. Development continues in the monorepo.

## Later releases

Each split repository's history goes on from one release to the next. `bin/release/split` makes each split's commit, the package's files as the release has them, on the `main` its repository was last released with, so pushing the release fast-forwards that `main`. `bin/release/publish` reads every one of them before it exports anything, and stops, naming the one it couldn't read, rather than build a split without it. Two variables, both read from the environment, change that:

- `release_first=1` is for the first release, before the split repositories exist: each split is the package's files alone, in one commit; any other value is a later release. The go list above sets it; a later release never does: `bin/release/publish --push` pushes each repository's `main` and tag in one atomic push, which a `main` that isn't a fast-forward refuses whole, tag and all. So does a tag that already exists, as when a push that went through is run again.
- `release_previous=<dir>` names a folder holding a copy of each split repository as `<repo>.git` (`lanyard-core.git` and the rest), read instead of GitHub, for a dry run against copies. Without it, each is read from its push URL in `bin/release/repos`, with `gh`'s credentials.

So the second release runs the go list with its own version in `release_version` and `release_date`, and without `release_first`. The example app goes on from its last release too: `bin/release/example-app` commits on top of a clone of its repository when `apps/example-app` in `bin/release/publish`'s `release_out` folder holds one, and without one it starts the app again, which its push can't fast-forward. So before `bin/release/publish`, the dry run and the push alike, clone it there, without a remote, since publish refuses a repository that has one. A rerun takes a new clone (remove the folder first), since the last run left the release's tag in it:

```bash
release_out=~/.cache/lanyard-release   # bin/release/publish's release_out, unless bin/release/local sets another
git clone -q https://github.com/lanyardphp/example-app.git "$release_out/apps/example-app"
git -C "$release_out/apps/example-app" remote remove origin
```

## When the repos go public

Robert's call, later, once a version is stable and tested. Each step is his, in this order.

1. Make the seven repositories public:

   ```bash
   for repo in lanyard lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app; do
       gh repo edit "lanyardphp/$repo" --visibility public --accept-visibility-change-consequences
   done
   ```

2. Turn on GitHub's private vulnerability reporting on the monorepo, which [`SECURITY.md`](SECURITY.md) points at, and turn the conformance workflows back on, the monorepo's and the server's (they stay off while the repositories are private):

   ```bash
   gh api -X PUT repos/lanyardphp/lanyard/private-vulnerability-reporting
   gh workflow enable conformance.yml -R lanyardphp/lanyard
   gh workflow enable conformance.yml -R lanyardphp/server
   ```

3. Submit the packages to Packagist from Robert's account, with his main API token from his Packagist profile in the environment (`PACKAGIST_USERNAME`, `PACKAGIST_TOKEN`, never in a file). `lanyard/lanyard` goes first, since it claims the `lanyard` vendor; then the other four. The example app stays a GitHub repository only.

   ```bash
   for repo in lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect; do
       curl -fsS -X POST -H 'Content-Type: application/json' \
           -H "Authorization: Bearer $PACKAGIST_USERNAME:$PACKAGIST_TOKEN" \
           https://packagist.org/api/create-package \
           -d "{\"repository\":\"https://github.com/lanyardphp/$repo\"}"
   done
   ```

4. Keep Packagist current with its GitHub hook on the five submitted repositories (or sign in to Packagist with GitHub and grant it the `lanyardphp` organisation, which sets the hooks up itself):

   ```bash
   for repo in lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect; do
       gh api "repos/lanyardphp/$repo/hooks" -f name=web -F active=true -f 'events[]=push' \
           -f "config[url]=https://packagist.org/api/github?username=$PACKAGIST_USERNAME" \
           -f 'config[content_type]=json' -f "config[secret]=$PACKAGIST_TOKEN"
   done
   ```

5. Drop the "not on Packagist yet" sentences from the five package READMEs and the root README, and `docs/install.md`'s "Before Packagist" section, in a pull request.

6. Publish from Actions: a fine-grained token with read and write access to the contents of the five split repositories, stored on the monorepo, and a publish job in `release.yml` that pushes the splits when a `v*` tag is pushed:

   ```bash
   gh secret set RELEASE_PUSH_TOKEN -R lanyardphp/lanyard   # paste the token when asked
   ```

## Deprecations

Before a public part of a package is removed or changed in a way that breaks code using it (a class, method, parameter, event payload, config key, env var, route name, command option or table), it is marked `@deprecated`, naming what replaces it, and `UPGRADING.md` says so, one release before the change. That holds between 0.x minor versions too, although a minor version before 1.0 may break things. [`docs/public-api.md`](docs/public-api.md) lists that public part, as `bin/ci/public-api` reads it from the packages. Classes and methods marked `@internal`, the server's console classes among them, are not public and may change in any release.
