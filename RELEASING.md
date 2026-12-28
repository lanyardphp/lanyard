# Releasing

The five packages are released together, at one version: `release_version` in [`bin/release/repos`](bin/release/repos), which also names every repository and its push URL. A release comes from GitHub Actions ("From Actions"): release-please's pull request, which Robert merges, then [`release.yml`](.github/workflows/release.yml), which tests the release and pushes it. The go list is the same release by hand.

`bin/release/publish` without `--push` is the dry run: it builds the export of this repository, the five split repositories and the example app with their `v<release_version>` tags, scans them for private content, tests them as a stranger gets them, and prints the commands of the go list below, read from this file. It takes no outward step. Each split builds on the `main` its repository was last released with, which it reads first; the first release, before those repositories exist, sets `release_first=1` instead ("Later releases").

## The go list

Every outward step, in order, for any version. Each one is Robert's: he runs it, or tells a session to. Nothing is created or pushed before that. The blocks run in one Bash shell, one after the other: the second sets the version and the day, and nothing else in them changes from one release to the next.

`lanyardphp/lanyard`, the monorepo, is developed on GitHub, and others merge into its `main`, so the release reaches it as a pull request like any other change: the branch `release/<version>`, holding the release commit. `bin/release/publish` builds its export but never pushes it. Nothing ever pushes to `main` or force-pushes. The split repositories and the example app come after, built from the merged `main` at `v<version>`, as a separate step; Packagist serves the five packages from the split repositories, and its GitHub hook on each picks up the push.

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

3. **Robert** makes the release commit on `release/<version>`, cut from `main` in a fresh clone: the version in `.release-please-manifest.json`, `release_version` and `release_date` in `bin/release/repos` (the date every exported commit carries, noon UTC on the day), and the release's heading, dated, in `CHANGELOG.md` (`## Unreleased`) and in each `UPGRADING.md` that has one (`## <version> (unreleased)`), all made by `bin/release/headings`. Every check and the release's dry run (which `bin/ci/all` leaves out) run on it, then it goes to GitHub as a pull request:

   ```bash
   gh repo clone lanyardphp/lanyard lanyard-release
   cd lanyard-release
   git switch -c "release/$version"
   bin/release/headings "$version" "$release_day" &&
       git diff &&               # the version, the date and the headings, nothing else
       git commit -qam "chore: release $version" &&
       composer install && npm ci &&
       (cd tests/relying-party && composer install) &&
       bin/ci/all &&             # every check, on the release commit
       clone_example_app &&
       bin/release/publish &&    # the release's dry run, on the release commit
       git push -u origin "release/$version" &&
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

`bin/release/publish --push` without names pushes all six repositories. It refuses to start anywhere but at the commit tagged `v<release_version>` on `origin/main`, and while the checkout has uncommitted changes: it pushes what's built from `HEAD`, but its tests run connect's install block as it is on disk. By hand, it takes no token or secret: Git pushes with `gh`'s credentials. The split repositories and the example app carry no workflow. Development continues in the monorepo, where the next change to a package opens a new `## Unreleased` in `CHANGELOG.md`.

## Later releases

Each split repository's history goes on from one release to the next. `bin/release/split` makes each split's commit, the package's files as the release has them, on the `main` its repository was last released with, so pushing the release fast-forwards that `main`. `bin/release/publish` reads every one of them before it exports anything, and stops, naming the one it couldn't read, rather than build a split without it. Two variables, both read from the environment, change that:

- `release_first=1` is for the first release, before the split repositories exist: each split is the package's files alone, in one commit; any other value is a later release. The go list sets it for 0.2.0 alone; a later release never does: `bin/release/publish --push` pushes each repository's `main` and tag in one atomic push, which a `main` that isn't a fast-forward refuses whole, tag and all. So does a tag that already exists, as when a push that went through is run again.
- `release_previous=<dir>` names a folder holding a copy of each split repository as `<repo>.git` (`lanyard-core.git` and the rest), read instead of GitHub, for a dry run against copies. Without it, each is read from its push URL in `bin/release/repos`.

The example app goes on from its last release too: `bin/release/example-app` commits on top of a clone of its repository when `apps/example-app` in `bin/release/publish`'s `release_out` folder holds one, and without one it starts the app again, which its push can't fast-forward. So before each run of `bin/release/publish` for a later release, the dry run and the push alike, the go list's `clone_example_app` clones it there: without a remote, since publish refuses a repository that has one, and afresh, since the last run left the release's tag in it.

## From Actions

[`release-please.yml`](.github/workflows/release-please.yml) runs on every push to `main`. While `CHANGELOG.md` has `## Unreleased`, it keeps a pull request open, `chore: release <version>`, from the branch `release-please--branches--main`; without it, no release pull request opens, whatever was merged. release-please writes the version into `.release-please-manifest.json`, from the Conventional Commits merged since the last release ([`release-please-config.json`](release-please-config.json)): a `feat:` makes a minor version, and before 1.0.0 so does a breaking change, as "Deprecations" says; anything else makes a patch version. A `Release-As: <version>` footer sets it, on the newest commit release-please reads that has one. A merge commit's first line is GitHub's, `Merge pull request …`, so release-please reads a merge commit only from its description, the pull request's title, and only when that's a Conventional title without `!`; and it reads a pull request's own commits only when they're dated after the last release. So a breaking pull request counts through a commit of its own made after the last release (`feat!:`, or a `BREAKING CHANGE:` footer), or through a `Release-As` there or in a merge commit's description that starts with a title without `!` (GitHub's merge dialog lets Robert edit it), as does a move to a new minor version of Keyring ("Deprecations"). An `UPGRADING.md` heading naming the version ahead, `## <version> (unreleased)`, makes `bin/release/headings` refuse a release of any other version.

`bin/release/headings` then makes the rest of the go list's release commit on the branch, dated the day it runs, and `bin/ci/lint` fails on a release branch it hasn't dated. Each merge to `main` builds the pull request again, from `main`, so prose goes into `## Unreleased` on `main`, never on the branch. Run by hand on the day of a release, Release Please dates it again.

1. **Robert** runs the release gate on the pull request's branch: CI's full set, the conformance plans and `bin/release/publish`'s dry run. Once it passes on the head it ran on, he merges that head, with his bypass, since the pull request is his token's and its commits are unsigned. The block waits for each run before the next step:

   ```bash
   gh workflow run release-please.yml -R lanyardphp/lanyard &&    # dates it today
       sleep 10 &&
       gh run watch "$(gh run list -R lanyardphp/lanyard -w release-please.yml -e workflow_dispatch -L 1 --json databaseId --jq '.[0].databaseId')" -R lanyardphp/lanyard --exit-status &&
       head=$(gh pr view release-please--branches--main -R lanyardphp/lanyard --json headRefOid --jq .headRefOid) &&
       gh workflow run release.yml -R lanyardphp/lanyard --ref release-please--branches--main &&
       sleep 10 &&
       gh run watch "$(gh run list -R lanyardphp/lanyard -w release.yml -e workflow_dispatch -c "$head" -L 1 --json databaseId --jq '.[0].databaseId')" -R lanyardphp/lanyard --exit-status &&
       [[ $(gh api "repos/lanyardphp/lanyard/compare/$head...main" --jq .ahead_by) == 0 ]] &&    # main has nothing the gate didn't run on
       gh pr merge release-please--branches--main -R lanyardphp/lanyard --merge --admin --match-head-commit "$head"
   ```

   When `main` has moved, Release Please builds the pull request again on it: the block runs again once that's done.

2. Release Please tags the merge commit `v<version>`, makes its GitHub Release, and dispatches `release.yml` at the tag: the gate again, then, in a job of its own, `bin/release/publish --push`, which pushes only the commits the dry run tested. A red gate pushes nothing. A failed job runs again from the run's page or with `gh run rerun <run> --failed -R lanyardphp/lanyard`, which keeps what the jobs that passed made, the dry run's list of commits included; `gh workflow run release.yml -R lanyardphp/lanyard --ref v<version>` runs it all again. A push that went through stays, and a rerun refuses it, tag and all ("Later releases"): a run that pushed some of the six repositories is finished by hand, in a clone of the tag, with `bin/release/publish --push <the others>` (go list step 6). A gate that fails at the tag for a cause a rerun doesn't fix leaves `v<version>` tagged, with nothing pushed: the fix goes into `main`, and the next patch version is the release.

The gate calls `conformance.yml` whether it's on or off; `gh workflow enable conformance.yml -R lanyardphp/lanyard` also runs it on pull requests again.

Release Please and the push each take a fine-grained token of Robert's, for the resource owner `lanyardphp`. Each token has what its job needs, and nothing more:

| Secret | Repositories | Permissions (read and write) |
| --- | --- | --- |
| `RELEASE_PLEASE_TOKEN` | `lanyard` | Contents, Pull requests, Workflows |
| `RELEASE_PUSH_TOKEN` | `lanyard-core`, `lanyard-keyring`, `lanyard-laravel`, `lanyard-directory`, `lanyard-connect`, `example-app` | Contents |

`RELEASE_PLEASE_TOKEN` makes the pull request, its branch, the tag and the GitHub Release; it isn't `GITHUB_TOKEN`, since what that makes starts no workflow, so the pull request would get no CI. Workflows, because release-please moves its branch onto the latest `main`, and tags it, after a merge that may have changed a workflow, and GitHub refuses that to a token without it.

Both are secrets of the `release` environment, which the two jobs that use them name, set before the first run: without its secret, Release Please fails at once, and the push job after the gate, naming it. The environment admits only `main` and `v*` tags, and a tag ruleset (Settings, Rules, Rulesets: a tag ruleset on `v*` restricting creations, updates and deletions, with the Repository admin role as its only bypass) keeps anyone else from making a `v*` tag: anyone who may push a branch could otherwise reach the tokens from a workflow of their own. The environment comes first, since a secret goes only into one that exists. Fine-grained tokens expire, within a year at most for the organisation; a new one goes in with the same `gh secret set`.

```bash
gh api -X PUT repos/lanyardphp/lanyard/environments/release \
    -F 'deployment_branch_policy[protected_branches]=false' -F 'deployment_branch_policy[custom_branch_policies]=true'
gh api -X POST repos/lanyardphp/lanyard/environments/release/deployment-branch-policies -f name=main -f type=branch
gh api -X POST repos/lanyardphp/lanyard/environments/release/deployment-branch-policies -f name='v*' -f type=tag
gh secret set RELEASE_PLEASE_TOKEN -R lanyardphp/lanyard --env release   # paste the token when asked
gh secret set RELEASE_PUSH_TOKEN -R lanyardphp/lanyard --env release
```

## Deprecations

The versions are semantic, as 0.x versions are, from 0.2.0, the first release, until 1.0.0. A patch version fixes, and neither removes a public part of a package (a class, method, parameter, event payload, config key, env var, route name, command option or table) nor changes it in a way that breaks code using it. A minor version adds, and may also remove a public part or break it: where it can, that part is marked `@deprecated` in a minor version before, naming what replaces it, and the minor version that removes or breaks it says so in `UPGRADING.md`, with what to change. [`docs/public-api.md`](docs/public-api.md) lists that public part, as `bin/ci/public-api` reads it from the packages. Classes and methods marked `@internal`, the server's console classes among them, are not public and may change in any release. `lanyard/keyring` moves to a new minor version of Keyring only in a new minor version of all five packages, whose `UPGRADING.md` says what the move takes.
