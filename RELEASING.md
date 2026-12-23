# Releasing

The five packages are released together, at one version: `release_version` in [`bin/release/repos`](bin/release/repos), which also names every repository and its push URL. A release is built and tested locally, then pushed by hand. Nothing is published from GitHub Actions while the repositories are private: [`release.yml`](.github/workflows/release.yml) runs CI's full set and the conformance plans on `workflow_dispatch`, and has no publish job.

`bin/release/publish` without `--push` is the dry run: it builds the export of this repository, the five split repositories and the example app with their `v<release_version>` tags, scans them for private content, tests them as a stranger gets them, and prints the commands of the go list below, read from this file. It takes no outward step.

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
   bin/release/publish                   # the release's dry run, on the merged result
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
   bin/release/publish --push lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app
   ```

7. **Robert** checks each repository has the tag:

   ```bash
   for repo in lanyard lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app; do
       printf '%s: ' "$repo"; gh api "repos/lanyardphp/$repo/tags" --jq '[.[].name] | join(" ")'
   done
   ```

`bin/release/publish --push` without names pushes all six repositories. It refuses to start anywhere but at the commit tagged `v0.1.0` on `origin/main`, and while the checkout has uncommitted changes: it pushes what's built from `HEAD`, but its tests run connect's install block as it is on disk. No token or secret is needed while nothing publishes from Actions. The split repositories and the example app carry no workflow. Development continues in the monorepo.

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
