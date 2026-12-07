---
name: swoole-library-release
description: Use when asked to tag, publish, or release Swoole Library for a specific Swoole extension version (e.g. "release swoole/library for v6.2.3", "publish the library release for 6.1.9", "tag swoole-library for the v6.0.1 Swoole release").
argument-hint: [version]
disable-model-invocation: true
allowed-tools: Bash(git:*), Bash(curl:*), Bash(env -u GH_TOKEN gh:*), Bash(grep:*), Bash(head:*), Bash(awk:*), Bash(sort:*), Read, Write, Edit
---

# Swoole Library Release

## Overview

Publishes a `swoole/library` GitHub release (repo `swoole/library`, git remote `origin`) that corresponds to an already-published Swoole extension release. The Swoole extension embeds a snapshot of this library, and every Swoole release records the exact `swoole/library` commit it embeds inside `ext-src/php_swoole_library.h`. This skill tags that commit, publishes a matching GitHub release with a changelog relative to the previous library release, and records the same changelog as a new section in `CHANGELOG.md`.

## Input

The input (`$ARGUMENTS`) is a Swoole release version. Normalize it to `vX.Y.Z` (add the `v` prefix if missing); a pre-release keeps its suffix, e.g. `v6.3.0-rc2`. Call it `$VERSION` throughout. The library tag name is always identical to the Swoole release tag name.

The **series** of a release is its `X.Y`. Every series has its own branch of this repository: the series in development (6.3; see "Release series and branches" in `CLAUDE.md`) lives on `master`, and every other series `X.Y` on `X.Y.x` (`6.2.x`, `6.1.x`). The `origin/6.3.x` branch is not used. All series are released from this checkout of `master`, because `CHANGELOG.md` and this skill live there; only the commit that gets tagged comes from the series branch.

## Failure handling

Follow the steps below in order. If any step fails, stop immediately — do not continue to later steps or attempt a workaround — and tell the user clearly, prefixing the message with `ERROR:`, explaining which step failed and why.

## GitHub authentication

The `swoole` organization rejects fine-grained personal access tokens with a lifetime greater than 366 days. If the `GH_TOKEN` environment variable is set to such a token, every `gh` call against `swoole/*` fails with a policy error. Run all `gh` commands in this workflow as `env -u GH_TOKEN gh ...` so `gh` falls back to the keyring OAuth credential, which the organization accepts.

## Step 1 — Prerequisite: the Swoole release must exist

```bash
git ls-remote https://github.com/swoole/swoole-src.git "refs/tags/$VERSION"
```

If this returns no output, the Swoole release does not exist. Report `ERROR: Swoole release $VERSION not found in swoole/swoole-src.` and stop.

A tag can exist before the GitHub release is published, and the release message links to the Swoole release page. Also check:

```bash
env -u GH_TOKEN gh release view "$VERSION" -R swoole/swoole-src --json tagName
```

If this fails, the tag exists but the release is not published yet. Do not stop — warn the user and continue.

## Step 2 — Get the swoole/library commit hash used by that Swoole release

The header comment of `ext-src/php_swoole_library.h` in the Swoole source records the hash on a line of the form `/* $Id: 26e2e98b4bdaf3da1497910c21c44cd96f7a8dc8 */` (near the top of the file):

```bash
HASH=$(curl -sfL "https://raw.githubusercontent.com/swoole/swoole-src/$VERSION/ext-src/php_swoole_library.h" | grep -oE '\$Id: [0-9a-f]{40}' | head -1 | awk '{print $2}')
```

If `$HASH` is not a 40-character hex string, report `ERROR: could not extract the swoole/library commit hash from php_swoole_library.h of Swoole $VERSION.` and stop.

## Step 3 — Verify the hash exists in this repository

```bash
git fetch origin --tags --force
git cat-file -t "$HASH"
```

`--force` matters: a plain `git fetch --tags` silently leaves an existing local tag untouched even when `origin` has moved it, which would make Step 4 compare against a stale local tag.

The object type must be `commit`. If not, report `ERROR: commit $HASH is not present in the swoole/library repository.` and stop.

Then check the commit against the branch of its series (`$BRANCH` is `master` or `X.Y.x`, see Input). Neither check stops the run, because Swoole may embed any commit, but report both in Step 11 and tell the user before Step 9, since they may mean Swoole embedded the wrong library commit:

```bash
git branch -r --contains "$HASH" | grep -E '^ *origin/'    # should list origin/$BRANCH
git rev-list --count "$HASH"..origin/"$BRANCH"             # commits of the branch newer than the snapshot
```

- `origin/$BRANCH` is not listed: the commit belongs to another series' branch. Say which.
- The count is above zero: the snapshot is older than the tip of its branch. Step 8 explains what that means for the release message.

## Step 4 — Create and push the tag

Check the remote and the local tag separately — a previous interrupted run can leave a local tag that was never pushed.

```bash
git ls-remote origin "refs/tags/$VERSION" "refs/tags/$VERSION^{}"   # remote: empty output means no tag
git rev-parse -q --verify "refs/tags/$VERSION^{commit}"             # local: empty output means no tag
```

For an annotated tag `ls-remote` prints two lines; the `^{}` (peeled) line holds the commit. For a lightweight tag there is one line and it is the commit.

- **Remote tag exists, points to `$HASH`**: skip tagging and continue (idempotent re-run).
- **Remote tag exists, points elsewhere**: report `ERROR: tag $VERSION already exists on origin and points to a different commit.` and stop.
- **No remote tag, local tag exists at `$HASH`**: push it, then continue.

  ```bash
  git push origin "$VERSION"
  ```

- **No remote tag, local tag exists at a different commit**: report `ERROR: a local tag $VERSION already exists and points to a different commit; delete or correct it before re-running.` and stop. Do not move or delete it automatically.
- **Neither exists**:

  ```bash
  git tag "$VERSION" "$HASH"
  git push origin "$VERSION"
  ```

## Step 5 — Skip if the release already exists

If `env -u GH_TOKEN gh release view "$VERSION" -R swoole/library` succeeds, report `ERROR: release $VERSION already exists.` and stop (the tag work above is still valid and does not need to be undone).

## Step 6 — Find the previous release to compare against

Compare against GitHub **releases**, not bare tags (some tags have no release). Exclude drafts too — `gh release list` shows drafts to maintainers, and a draft's tag may not exist yet, which would break Step 7:

```bash
env -u GH_TOKEN gh release list -R swoole/library --limit 200 --json tagName,isPrerelease,isDraft \
  --jq '.[] | select(.isPrerelease == false and .isDraft == false) | .tagName' | grep -E '^v[0-9]+\.[0-9]+\.[0-9]+$'
```

Only tags of the form `vX.Y.Z` match, so a pre-release (`v6.3.0-rc2`) is never chosen as `$PREV`. Pick `$PREV` as follows (use `sort -V` for version ordering; only consider versions strictly lower than `$VERSION`, and for a pre-release strictly lower than its base `vX.Y.Z`):

1. The highest release in the **same series** (same `X.Y` as `$VERSION`), if any.
2. Otherwise (first release of a new series, which includes every pre-release and the final release of a series that has had only pre-releases so far), the highest release overall below it — i.e. the last release of the previous series.

A release of an older series is compared within its own series, however new the other series are: `v6.1.13` against `v6.1.12`, even when `v6.2.6` exists.

If no previous release exists at all, note that in the release message instead of a comparison.

## Step 7 — Determine the differences

```bash
git log --oneline "$PREV".."$VERSION"
git diff --stat "$PREV" "$VERSION"
```

There is "no difference" when the diff is empty (both tags may even point to the same commit).

## Step 8 — Compose the release message

Always start with exactly this line (adjusting the version), followed by a blank line:

```text
Built-in PHP library included in [Swoole $VERSION](https://github.com/swoole/swoole-src/releases/tag/$VERSION).
```

Then:

- **If there are no differences** from `$PREV`:

  ```text
  This release is the same as Swoole Library [$PREV](https://github.com/swoole/library/releases/tag/$PREV).
  ```

- **If there are differences**: a `Changes since [$PREV](https://github.com/swoole/library/releases/tag/$PREV):` line followed by a blank line, then the changelog content described below.

### Changelog content (shared by the release message and CHANGELOG.md)

The release message and the matching `CHANGELOG.md` section (Step 10) carry the same changelog content. It has to describe what the tag contains, so take it from here, in this order:

1. The section of the series as it stood at the tag, if the tag has one: `git show "$VERSION:CHANGELOG.md"`, the `X.Y.Z (unreleased)` section or the section of an earlier release of that series. Version headings are `###` under a `## X.Y` series heading; tags older than that grouping use `##` for the version itself. Take the section's body only, up to the next heading. Do **not** take the pending section of `master` as it is today when the snapshot is older than the tip of the branch (Step 3), since it can list work the tag does not contain (the pending section of `6.3.0-rc2` did). Copy a curated section as it is: do not recategorize, reword or shorten it, even where it breaks a rule below, and mention the conflict in Step 11. A dangling "(see below)" in its first line is such a case.
2. Otherwise, write it from the commits and diff of Step 7, following the rules below.

A **final release that had pre-releases** (`6.3.0` after `6.3.0-rc2`) has one section for all of them. Merge the sections of its pre-releases, as they are in `CHANGELOG.md` on `master`, into the content above: where both describe the same change, keep the newer wording; add an entry that only a pre-release section has to its category. The release message and the `CHANGELOG.md` section both carry the merged content.

- **What to include**: the major changes since `$PREV` — new features, behavior changes, bug fixes, deprecations/removals, and large internal efforts (e.g. a refactoring or modernization pass across the codebase). Leave out minor housekeeping (coding-style fixes touching a few files, CI tweaks, documentation typos, merge commits) unless such a change is big enough to be worth recording (e.g. a coding-style update across many files) or it is the only change in the release.
- **Grouping**: group the bullets under Keep-a-Changelog-style category labels, each written as a `Label:` paragraph followed by a blank line and a bullet list — `Backward-incompatible changes:`, `Added:`, `Changed:`, `Deprecated:`, `Removed:`, `Fixed:`, `Security:`. Include only the categories that have entries, in that order. See the existing sections of `CHANGELOG.md` for examples.
- **Backward-incompatible changes**: this category comes first and holds every change that can break code that worked on `$PREV` — a different return value or exception, a changed default, a removed symbol, a dependency that is no longer installed. List such a change there only, not a second time under `Changed:` or `Removed:`.
- **Bullets**: plain language, written from a library user's perspective. Reference PRs and issues the way existing entries do (`PR swoole/library#177`, `Fix issue swoole/library#164`, `swoole/swoole-src#5595`) or link the commit; credit external contributors with `(by @username)`.

## Step 9 — Publish the release

Write the message with the Write tool to a scratch file outside the repository (never inside the working tree), then:

```bash
env -u GH_TOKEN gh release create "$VERSION" -R swoole/library --verify-tag --latest=false --title "$VERSION" --notes-file <file>
```

`--verify-tag` requires the tag to be on `origin` already, which Step 4 guarantees.

Hard rules:

- NEVER pass `--prerelease`, not even for a version with an `-rc` or `-beta` suffix: Swoole's own release of it is not marked a pre-release either.
- ALWAYS pass `--latest=false`. The release must never become the "latest" release, because these releases track Swoole versions, not the library's own timeline.

**Known GitHub limitation:** `--latest=false` only excludes this release from being *chosen* as latest at creation time — it does not guarantee another release stays latest. If no release in the repo has ever been explicitly pinned latest, GitHub can still fall back to showing the most recently published release as "Latest" regardless of this flag. After publishing, verify:

```bash
env -u GH_TOKEN gh api repos/swoole/library/releases/latest --jq .tag_name
```

If this prints `$VERSION`, do not try to silently correct it (`gh release edit --latest=false` mutates a shared, already-published resource) — call it out in the final report so the user can decide.

## Step 10 — Update CHANGELOG.md

Record the release in `CHANGELOG.md` on `master` (the file lives on `master`, not on the tagged commit — the tag usually points to an older snapshot commit):

1. Make sure the local `master` branch is checked out and clean, and fast-forward it to `origin/master` (`git fetch origin master`, then `git pull --ff-only origin master`): other commits may have landed while the release was prepared.
2. Insert a new section in the block of its series, which starts at the `## X.Y` heading: directly above the first **dated** section of that block (headed `### X.Y.Z (YYYY-MM-DD)`), so below the `### X.Y.Z (unreleased)` section if the series has one. The highest version of a series comes first; if the release is not the highest one, put it where its version belongs. If the series has no `## X.Y` heading yet, add it above the older series. Head the section `### X.Y.Z (YYYY-MM-DD)` — version without the `v` prefix, a pre-release keeping its suffix (`### 6.3.0-rc2 (YYYY-MM-DD)`), date being the day the corresponding Swoole release was published (from Step 1's `gh release view`), falling back to today when that release is not published yet. Its body is the release message minus the `Changes since ...:` line (the per-version heading already scopes the section): the `Built-in PHP library included in ...` line, then either the `This release is the same as ...` line or the grouped changelog content from Step 8.
3. The `### X.Y.Z (unreleased)` section is the pending section of one series, and only that series' final release folds it:
   - A release of any other series (`6.1.x`, `6.2.x` while `6.3.0` is pending) leaves it alone.
   - A pre-release (`6.3.0-rc2`) leaves it as it is and gets a dated section of its own, whose body is the section from Step 8.
   - The final release of the pending version (`6.3.0`) takes the items that shipped in it, i.e. whose commits are contained in `$PREV..$VERSION`, into the new dated section, and deletes the pending section if that empties it. It also removes the `CHANGELOG.md` sections of its pre-releases, whose entries are merged into the new section (Step 8); their tags and GitHub releases stay. Items already in the pending section that cover commits newer than the tagged commit stay in a pending section for the next version, which is first in the series, above the new dated section; when no next version is planned, it is the next patch version after this release (`6.3.1` after `6.3.0`). Never draft a pending section or new entries for commits that no section records until the user explicitly asks for it. This does not cover the notes of the release being published: when the tag has no section of its own (Step 8, item 2), write them from the commits, show them to the user and wait for approval before Step 9.
4. Commit with the message `Add CHANGELOG entry for X.Y.Z` (or `X.Y.Z-rc2`) and push to `origin master`.

## Step 11 — Report

Report a short summary: the tag created (or reused), the commit hash it points to and the branch of its series, how many commits of that branch are newer than the snapshot, the previous release used for comparison, where the changelog content came from (the tag's own `CHANGELOG.md` or the commits), the URL of the published release, whether the latest-release check in Step 9 came back clean, and the `CHANGELOG.md` commit pushed in Step 10 (and whether the pending section was left as it is, and which pre-release sections were merged and removed). Add any conflict between a curated section and the content rules.
