# Releasing

The five packages are released together, at one version: `release_version` in [`bin/release/repos`](bin/release/repos), which also names every repository and its push URL. A release is built and tested locally, then pushed by hand. Nothing is published from GitHub Actions while the repositories are private: [`release.yml`](.github/workflows/release.yml) runs CI's full set and the conformance plans on `workflow_dispatch`, and has no publish job.

`bin/release/publish` without `--push` is the dry run: it builds the export of this repository, the five split repositories and the example app with their `v<release_version>` tags, scans them for private content, tests them as a stranger gets them, and prints the commands of the go list below, read from this file. It takes no outward step. Each split builds on the `main` its repository was last released with, which it reads first; the first release, before those repositories exist, sets `release_first=1` instead ("Later releases").

## The go list (private repositories)

Every outward step, in order, for any version. Each one is Robert's: he runs it, or tells a session to. Nothing is created or pushed before that. The blocks run in one Bash shell, one after the other: the second sets the version and the day, and nothing else in them changes from one release to the next.

`lanyardphp/lanyard`, the monorepo, is developed on GitHub, and others merge into its `main`, so the release reaches it as a pull request like any other change: the branch `release/<version>`, holding the release commit. `bin/release/publish` builds its export but never pushes it. Nothing ever pushes to `main` or force-pushes. The split repositories and the example app come after, built from the merged `main` at `v<version>`, as a separate step; they matter only once the repositories are public ("When the repos go public").

1. **Robert** lets Git push by URL with `gh`'s credentials, once per machine (the scripts push to the URLs in `bin/release/repos`, never to a configured remote, and never put a token in a URL):

   ```bash
   gh auth status        # signed in, with write access to lanyardphp
   gh auth setup-git
   ```

2. **Robert** sets the version and the day, in a fresh folder for everything the release makes. 0.2.0, the first release, comes before the split repositories exist, so it alone sets `release_first=1` ("Later releases"); a later release builds each split on its repository, and the example app on a clone of its own, made again before each run of `bin/release/publish`:

   ```bash
   version=0.2.0                 # the release, a patch, minor or major version as "Deprecations" says
   release_day=$(date -u +%F)    # the day it's released, in UTC
   mkdir "release-$version" && cd "release-$version"
   export release_out=$PWD/out   # where bin/release/publish builds it
   if [[ $version == 0.2.0 ]]; then export release_first=1; else unset release_first; fi
   clone_example_app() {         # a later release's example app goes on from its repository
       [[ -n ${release_first-} ]] && return
       rm -rf "$release_out/apps/example-app"
       git clone -q https://github.com/lanyardphp/example-app.git "$release_out/apps/example-app"
       git -C "$release_out/apps/example-app" remote remove origin
   }
   ```

3. **Robert** makes the release commit on `release/<version>`, cut from `main` in a fresh clone: `release_version` and `release_date` in `bin/release/repos` (the date every exported commit carries, noon UTC on the day), the version in `docs/install.md`'s "Before Packagist" block, and the release's heading, dated, in `CHANGELOG.md` (`## Unreleased`) and in each `UPGRADING.md` that has one (`## <version> (unreleased)`). Every check and the release's dry run (which `bin/ci/all` leaves out) run on it, then it goes to GitHub as a pull request:

   ```bash
   gh repo clone lanyardphp/lanyard lanyard-release
   cd lanyard-release
   git switch -c "release/$version"
   perl -pi -e "s/^release_version=.*/release_version=$version/; s/^release_date=.*/release_date='${release_day}T12:00:00+0000'/" bin/release/repos
   perl -pi -e "s/\d+\.\d+\.\d+/$version/g if /^(git clone --branch v|composer config repositories\.lanyard )/" docs/install.md
   perl -pi -e "s/^## Unreleased\$/## $version ($release_day)/" CHANGELOG.md
   perl -pi -e "s/^## \Q$version\E \(unreleased\)\$/## $version ($release_day)/" packages/*/UPGRADING.md
   git diff                      # the version, the date and the headings, nothing else
   git commit -qam "chore: release $version"
   composer install && npm ci
   (cd tests/relying-party && composer install)
   bin/ci/all                    # every check, on the release commit
   clone_example_app
   bin/release/publish           # the release's dry run, on the release commit
   git push -u origin "release/$version"
   gh pr create -R lanyardphp/lanyard --base main --head "release/$version" --fill
   ```

4. **Robert** merges the pull request once its checks pass, while `main` is still where the branch was cut, so what merges is what the checks and the dry run ran on. When `main` has moved (the `merge-base` line fails and nothing merges), he merges it into the branch (`git merge origin/main`, conflicts resolved by hand), runs `bin/ci/all`, `clone_example_app` and the dry run again, pushes, and runs this block again:

   ```bash
   gh pr checks "release/$version" -R lanyardphp/lanyard --watch &&
       git fetch origin && git merge-base --is-ancestor origin/main HEAD &&
       gh pr merge "release/$version" -R lanyardphp/lanyard --merge
   ```

5. **Robert** tags the release's merge commit on `main` (an empty `sha` while the pull request hasn't merged, which GitHub refuses):

   ```bash
   sha=$(gh pr view "release/$version" -R lanyardphp/lanyard --json state,mergeCommit --jq 'select(.state == "MERGED") | .mergeCommit.oid')
   gh api repos/lanyardphp/lanyard/git/refs -f ref="refs/tags/v$version" -f sha="$sha"
   ```

6. **Robert**, as a separate step, pushes the release to the five split repositories and the example app, each with its `v<version>` tag; for 0.2.0 he first creates them, and each gets the release as its first commit. `bin/release/publish` builds them from the checkout it runs in, so it runs from the merged `main` at `v<version>`, in a clone of the tag, never from the release branch or its export, which would miss what `main` gained before the merge. With `--push` it refuses any other commit: `HEAD` must be the one `v<version>` tags, on `origin/main`:

   ```bash
   cd ..
   gh repo clone lanyardphp/lanyard "lanyard-v$version" -- --branch "v$version"
   cd "lanyard-v$version"
   composer install && npm ci
   (cd tests/relying-party && composer install)
   if [[ -n ${release_first-} ]]; then
       for repo in lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app; do
           gh repo create "lanyardphp/$repo" --private
       done
   fi
   clone_example_app
   bin/release/publish --push lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app
   ```

7. **Robert** checks each repository has the tag:

   ```bash
   for repo in lanyard lanyard-core lanyard-keyring lanyard-laravel lanyard-directory lanyard-connect example-app; do
       printf '%s: ' "$repo"; gh api "repos/lanyardphp/$repo/tags" --jq '[.[].name] | join(" ")'
   done
   ```

`bin/release/publish --push` without names pushes all six repositories. It refuses to start anywhere but at the commit tagged `v<release_version>` on `origin/main`, and while the checkout has uncommitted changes: it pushes what's built from `HEAD`, but its tests run connect's install block as it is on disk. No token or secret is needed while nothing publishes from Actions. The split repositories and the example app carry no workflow. Development continues in the monorepo, where the next change to a package opens a new `## Unreleased` in `CHANGELOG.md`.

## Later releases

Each split repository's history goes on from one release to the next. `bin/release/split` makes each split's commit, the package's files as the release has them, on the `main` its repository was last released with, so pushing the release fast-forwards that `main`. `bin/release/publish` reads every one of them before it exports anything, and stops, naming the one it couldn't read, rather than build a split without it. Two variables, both read from the environment, change that:

- `release_first=1` is for the first release, before the split repositories exist: each split is the package's files alone, in one commit; any other value is a later release. The go list sets it for 0.2.0 alone; a later release never does: `bin/release/publish --push` pushes each repository's `main` and tag in one atomic push, which a `main` that isn't a fast-forward refuses whole, tag and all. So does a tag that already exists, as when a push that went through is run again.
- `release_previous=<dir>` names a folder holding a copy of each split repository as `<repo>.git` (`lanyard-core.git` and the rest), read instead of GitHub, for a dry run against copies. Without it, each is read from its push URL in `bin/release/repos`, with `gh`'s credentials.

The example app goes on from its last release too: `bin/release/example-app` commits on top of a clone of its repository when `apps/example-app` in `bin/release/publish`'s `release_out` folder holds one, and without one it starts the app again, which its push can't fast-forward. So before each run of `bin/release/publish` for a later release, the dry run and the push alike, the go list's `clone_example_app` clones it there: without a remote, since publish refuses a repository that has one, and afresh, since the last run left the release's tag in it.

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

The versions are semantic, as 0.x versions are, from 0.2.0, the first release, until 1.0.0. A patch version fixes, and neither removes a public part of a package (a class, method, parameter, event payload, config key, env var, route name, command option or table) nor changes it in a way that breaks code using it. A minor version adds, and may also remove a public part or break it: where it can, that part is marked `@deprecated` in a minor version before, naming what replaces it, and the minor version that removes or breaks it says so in `UPGRADING.md`, with what to change. [`docs/public-api.md`](docs/public-api.md) lists that public part, as `bin/ci/public-api` reads it from the packages. Classes and methods marked `@internal`, the server's console classes among them, are not public and may change in any release. `lanyard/keyring` moves to a new minor version of Keyring only in a new minor version of all five packages, whose `UPGRADING.md` says what the move takes.
