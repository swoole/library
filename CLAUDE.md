# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What This Project Is

This is the original source code of the `swoole/library` package — the PHP-land portion of the [Swoole](https://www.swoole.com) extension. The code here is compiled into the C header file `ext-src/php_swoole_library.h` of [swoole-src](https://github.com/swoole/swoole-src) (via swoole-src's `tools/build-library.php`) and shipped inside the extension itself. The version number of this package always matches the Swoole extension version.

Because the library also ships embedded in the extension, tests and scripts must run PHP with `-d swoole.enable_library=Off` so the source files in this repository are loaded instead of the copy built into the installed extension. The `composer test` script already does this.

## Swoole / PHP Version Support Matrix

| Swoole series | Supported PHP versions      |
|---------------|-----------------------------|
| 6.3           | 8.2, 8.3, 8.4, 8.5          |
| 6.2           | 8.2, 8.3, 8.4, 8.5          |
| 6.1           | 8.1, 8.2, 8.3, 8.4          |
| 6.0           | 8.1, 8.2, 8.3, 8.4          |
| 5.1           | 8.0, 8.1, 8.2, 8.3          |
| 5.0           | 8.0, 8.1, 8.2               |
| 4.8           | 7.2, 7.3, 7.4, 8.0, 8.1, 8.2 |

Since Swoole 6.0, ZTS (Zend Thread Safety) builds are available; the `Swoole\Thread` classes and their tests require a ZTS build.

### Release series and branches

Each Swoole series has a branch of this repository, and a Swoole release embeds a snapshot of that branch:

| Series | Library branch | swoole-src branch                | State                                                       |
|--------|----------------|----------------------------------|-------------------------------------------------------------|
| 6.3    | `master`       | `master` (there is no `6.3` yet) | All development. Latest release: `6.3.0`.                   |
| 6.2    | `6.2.x`        | `6.2`                            | Critical bug fixes only, backported when asked.             |
| 6.1    | `6.1.x`        | `6.1`                            | Maintenance: Swoole releases tag the branch as it is.       |

- 6.3.x is maintained on `master`; the `origin/6.3.x` branch, last updated on 2026-09-22, is not used. All new work goes to `master`, and its CHANGELOG entries, of every category, belong to the next 6.3 version. When no next version is planned, assume it is the next patch version after the latest stable release (`6.3.1` after `6.3.0`). Nothing is ported to `6.2.x` or `6.1.x` unless asked. A change meant for `6.2.x` must stay backward-compatible with 6.2.
- Releases of all three series are published from a checkout of `master`: `CHANGELOG.md` and the `swoole-library-release` skill live there. `6.2.x` carries older copies of `CLAUDE.md` and of the skills, and `6.1.x` carries none, so edit the ones on `master`.
- The commit a Swoole release embeds, which the skill tags, can be well behind the tip of its branch. `6.3.0-rc2` points to a commit from 2026-10-12, about 60 commits before `master`, so the unreleased section of `CHANGELOG.md` as it is today can describe code the release does not contain.

## Common Commands

Development happens inside Docker (the `app` container runs `phpswoole/swoole` with all backing services linked: MySQL, PostgreSQL, Oracle, Redis, MongoDB, Kafka, Consul, Nacos, PHP-FPM, WordPress).

```bash
# Start the environment
docker compose up -d

# Install dependencies inside the app container (so composer.lock matches the
# container's PHP version; composer.lock is git-ignored)
docker compose exec app composer update -n

# Run the full test suite: the "concurrent" suite under counit, then the "serial" one under PHPUnit.
# Both always run, even if the first fails; the exit code is the first failing one.
docker compose exec app composer test

# Run just one of the two suites
docker compose exec app composer test-concurrent
docker compose exec app composer test-serial

# Run a single test file (use ./vendor/bin/phpunit for a file of the "serial" suite)
docker compose exec app php -d swoole.enable_library=Off ./vendor/bin/counit tests/unit/StringObjectTest.php

# Run a single test by name
docker compose exec app php -d swoole.enable_library=Off ./vendor/bin/counit --filter=testSplit tests/unit/StringObjectTest.php

# Coding style (PHP-CS-Fixer; CI runs the same script with -- --dry-run)
docker compose exec app composer cs-fix

# Static analysis (PHPStan level 5 over ./src)
docker compose exec app ./vendor/bin/phpstan analyse --no-progress --memory-limit 2G

# Run examples
docker compose exec app php examples/mysqli/base.php
```

Notes:

- Many tests depend on the Docker services defined in `docker-compose.yml`; connection constants (hosts, credentials) are defined in `tests/bootstrap.php`. Give services (especially Oracle/MySQL) time to boot before running database tests.
- The HTTP/curl tests (`tests/unit/Coroutine/HttpFunctionTest.php`, most of `tests/unit/Curl/HandlerTest.php`) query the `httpbin` service of `docker-compose.yml` (`mccutchen/go-httpbin`, a local stand-in for httpbin.org), which the app container reaches as `local.httpbin.org` on port 80 — no external network access is involved. Mind one difference when writing assertions: go-httpbin reports request values (args, headers, form) as arrays of strings, where httpbin.org reports single values as plain strings.
- `src/vendor_init.php` (the only `autoload.files` entry) returns early when `SWOOLE_LIBRARY` is already defined, so the main Composer autoloader can be loaded with `swoole.enable_library=On` without redeclaring constants or functions; its PSR-4 rules then supply the Composer-only components (FastCGI, Grpc, Kafka, Debugger, Proxy) that the extension does not pack. The same `composer.json` therefore serves both modes: `composer update` installs the test tooling, and `php ./vendor/bin/counit --testsuite concurrent` plus `php ./vendor/bin/phpunit --testsuite serial` run against the embedded library. The `app` container sets `swoole.enable_library=off` in its php.ini, so those commands load this repository's sources there instead. To do that on a host with Swoole installed, use `php -d swoole.enable_library=Off ...`; PHPStan needs that setting in an ini file because its worker processes do not inherit `-d` flags.
- PHPStan resolves Swoole symbols from the `swoole/ide-helper` stubs, wired up through `scanDirectories` in `phpstan.neon.dist`, so the analysis gives the same result on NTS and ZTS builds. The stubs are what supply `SWOOLE_THREAD` and the `Swoole\Thread` classes, which an NTS build does not expose. Because the stubs are more complete than the extension's own reflection, several `@phpstan-ignore` comments are unnecessary and must not be reintroduced — an unmatched ignore is itself a non-ignorable error. Note that `swoole/ide-helper` is required as `dev-master`, so a stub change can start or stop an error at any time.
- The default remote object server (`swoole_get_default_remote_object_client()`, used by `RemoteObjectTest`, the `src/ext/standard.php` functions and `Swoole\MongoDB\Client`) is a daemon that keeps five `remote-object-server.*` files in its directory, which `tests/bootstrap.php` sets to `examples/remote-object`. Nothing in the library stops it, so `tests/bootstrap.php` does: it stops a server left by an earlier run and removes its files when it is loaded, and again when the process ends if that process used the server. Every test run and every example that requires `examples/bootstrap.php` therefore starts a fresh server, running the current code, and leaves no file behind. An example that uses the server has to require `examples/bootstrap.php`; with the plain autoloader the server directory is `~/.swoole`, where the daemon finds neither the library nor the classes of `examples/remote-object/bootstrap.php`.
- `tests/unit/Thread` is excluded from both suites because it requires a ZTS build of PHP/Swoole. The `thread-tests` job of `tests.yml` runs it, and `examples/thread/pool.php`, in the nightly ZTS images of `phpswoole/swoole`, on the oldest and the newest PHP version. To run it by hand: `docker run --rm -v "$(pwd):/var/www" -w /var/www phpswoole/swoole:php8.4-zts php -d swoole.enable_library=Off ./vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/unit/Thread`.
- The tests are split into two suites in `phpunit.xml.dist`, and `composer test` runs both in turn — both always run, even when the first fails, so one suite's failure cannot hide the other's results, and the exit code is the first failing suite's. The **concurrent** suite runs under `./vendor/bin/counit` (`deminy/counit`), which puts the whole run inside one coroutine and gives every test its own, so time/IO bound tests overlap instead of queueing up: its 204 tests take about 4 seconds, against about 16.5 seconds for the same tests under plain PHPUnit. The **serial** suite runs under plain `./vendor/bin/phpunit`, because those eight files cannot share a run with the others — see the comment on each `<testsuite>` for why. In short, each of them changes something every other test can see, or stops the others running at all: `Coroutine/FunctionTest` sets hook flags process-wide, `Coroutine/HttpFunctionTest` sets the process-wide `http_client_driver` option, `Database/MysqliReportModeTest` switches the process-wide mysqli report mode, `Database/PDOPoolTest::testOracle` blocks the scheduler for ~0.9s because PDO_OCI is not coroutine-hooked, `Database/RedisPoolTest` sets a server-wide Redis `requirepass`, `Process/ProcessManagerTest` forks (Swoole refuses to fork inside a coroutine), `RemoteObject/DefaultServerTest` points the process-wide `default_remote_object_server_dir` option at a directory of its own, and `Kafka/BrokerTest` produces and consumes on the shared Kafka broker and calls `Coroutine::run()`. `tests/bootstrap.php` swaps `SWOOLE_HOOK_NATIVE_CURL` for `SWOOLE_HOOK_CURL` once for the whole run, which is what lets `Curl/HandlerTest` run concurrently; the two hooks are mutually exclusive, so `Coroutine\Http`'s curl driver is covered through `Swoole\Curl\Handler` rather than native curl. **A new test that spawns processes, mutates process-wide state — hook flags, library options, a shared server's configuration — or blocks the scheduler with an unhooked driver belongs in the serial suite.** A test that measures elapsed time can run concurrently, but only with bounds wide enough to survive a busy scheduler. A fixture over a resource the test bodies use has to be per test (`setUp()`/`tearDown()`) rather than per class: PHPUnit runs `setUpBeforeClass()` and `tearDownAfterClass()` outside the test coroutines, so a class-level fixture is torn down while its own tests are still running — see the SQLite pool in `tests/DatabaseTestCase.php`.
- Tests written for the concurrent suite must not call `Swoole\Coroutine\run()`: under counit the run is already inside a coroutine, and a second scheduler cannot be started there. Use `self::coRun()` from `Swoole\Tests\TestCase` (`tests/TestCase.php`) instead — it calls `Coroutine\run()` when there is no coroutine yet and otherwise runs the callback directly, waiting for the coroutines it spawned either way. For the same reason `HookFlagsTrait::setHookFlags()` is a no-op inside a coroutine: hook flags are process-wide, and counit picks them for the run as a whole.
- CI (GitHub Actions) has two workflows. `tests.yml` runs syntax checks, coding style, static analysis and unit tests in that order, in a single job over a matrix of `phpswoole/swoole` image tags and PHP versions. No check runs across the whole matrix: unit tests run on the oldest and newest PHP version only (8.2 and 8.5), syntax checks run once per PHP version, and coding style and static analysis run once overall (see the `if:` condition and comment on each step). Every combination still builds its image and boots the services, which is what keeps "the extension compiles on this PHP version" covered for the versions in between. Syntax checks come first because they need nothing but the checkout, so they fail before the images are built. `build-swoole.yml` verifies this library still compiles into the Swoole extension from source, then runs the unit tests against that build with the embedded library enabled (`swoole.enable_library=On`), on the oldest and newest PHP version only. Those tests run on the runner itself rather than in the `app` container: the backing services are started from `docker-compose.yml` plus `docker-compose.host.yml` (which publishes their ports on the host), the compose service hostnames are mapped onto 127.0.0.1 in `/etc/hosts`, and the test tooling is installed via the same `composer.json` (see the note above). Both workflows test against the Swoole series the branch belongs to, and so does the `Dockerfile` by default. On branch `6.2.x` that is the `phpswoole/swoole` images of Swoole 6.2 (tag prefix `6.2-`) and branch `6.2` of swoole-src. On branch `master` it is the nightly images (no tag prefix) and the images of Swoole 6.3 (tag prefix `6.3-`), both with branch `master` of swoole-src compiled on top, since swoole-src has no branch for 6.3 yet. The values are the `image-tag-prefix` matrix of `tests.yml`, the `SWOOLE_BRANCH` variable at the top of both workflows, and the `IMAGE_TAG_PREFIX` and `SWOOLE_BRANCH` build arguments of the `Dockerfile`; they differ between the two branches on purpose, so keep each branch's own values when porting a change to these files. With a single tag prefix, as on `6.2.x`, the steps of `tests.yml` carry no condition on it; with several, as on `master`, the checks that run once are tied to the nightly images (`matrix['image-tag-prefix'] == ''`).
- The `Dockerfile` is a multi-stage build: the extensions, the MongoDB driver and Swoole are compiled in three stages that run side by side, and the final image only receives the stripped extensions, the Oracle Instant Client and the shared libraries they load. Swoole is fetched with `ADD` of the git URL, so a rebuild compiles it again exactly when `SWOOLE_BRANCH` has moved. The versions of the Oracle Instant Client (with the checksums of its two archives), `mongodb` and `pdo_oci` are pinned as build arguments and have to be raised by hand. `BUILD_JOBS` caps the compilers of each stage, e.g. `docker compose build --build-arg BUILD_JOBS=2` on a machine short of memory. Remove nothing more from the Oracle Instant Client than the Dockerfile does: it loads libraries such as `legacy.so` by name when it logs in, which neither `ldd` nor `php -m` shows, and fails with `ORA-28041` without them. `swoole.so` is stripped, so build Swoole by hand in the container to debug a crash with symbols.
- `tests.yml` keeps the build of the app image in the GitHub Actions cache, through `docker-compose.ci.yml`, which it puts on top of `docker-compose.yml` for the build: one cache scope per entry of the matrix, build stages included. A job then compiles only what changed: nothing when the base image and swoole-src are the same as in the last run, Swoole alone when swoole-src moved. The nightly images are built without the cache: they change about daily, which makes everything built on top of them new, so that a job found nothing to reuse and spent about a minute on writing a cache (measured: the build step took 305 to 342 seconds with the cache, against 215 to 261 without). The repository has 10 GB of cache, and GitHub drops the entries used least recently beyond that.

## Architecture

### Build manifest: `src/embedded_manifest.php`

This file is the manifest used by swoole-src's `tools/build-library.php` to pack the library into `php_swoole_library.h`. Its `files` list is **sorted by dependency order** — a file must appear after everything it depends on. **Any new source file must be registered here**, in the correct position, or it will not be shipped inside the extension. Keep it consistent with `src/vendor_init.php`, which loads files that PSR-4 cannot autoload (including function files inside the root) for a Composer install, and with the `autoload` section of `composer.json`. Composer-only modules (Grpc, Debugger, Proxy, Kafka and FastCGI) belong in the `ignore` list instead: they are autoloaded and must never be added to `files`.

The generator in `tools/make-library/src/Builder.php` escapes C++14 trigraphs in the generated header, so both `tools/build-library.php` and the standalone generator preserve the original PHP bytes. Do not remove this escaping: C++14 rewrites unescaped trigraphs before parsing string literals, which can corrupt embedded PHP. `php -n tools/make-library/tests/run.php` checks all nine sequences and round-trips the emitted C literals without native compilation. It also checks literal source paths, staged/unstaged/untracked changes, symbol collisions and both entry points; `tests.yml` runs it on PHP 8.2 and 8.5.

### Source layout (`src/`)

- `src/core/` — the main library, PSR-4 autoloaded as the `Swoole\` namespace. Key areas:
  - `Database/` — coroutine-friendly connection pools and proxies for PDO, mysqli, and Redis (`PDOPool`/`PDOProxy`, `MysqliPool`/`MysqliProxy`, `RedisPool`), built on the generic `ConnectionPool`. Statement proxies wrap native statement objects so they can be transparently reconnected/retried; `DetectsLostConnections` holds the lost-connection error heuristics.
  - `Coroutine/` — coroutine helpers (`WaitGroup`, `Barrier`, `functions.php` such as `Swoole\Coroutine\run()`), a coroutine `Server`, and coroutine HTTP helpers. `Coroutine/FastCGI/` belongs to the Composer-only FastCGI component below.
  - `FastCGI/` + `FastCGI.php` + `Coroutine/FastCGI/` — a FastCGI protocol implementation (derived from `lisachenko/protocol-fcgi`) and its coroutine client, used for making FastCGI calls, e.g. proxying to PHP-FPM. Composer-only, listed in the `ignore` list of `src/embedded_manifest.php`, and not packed into the extension; no `Co\FastCGI\*` aliases are provided. All of it, including the root class `Swoole\FastCGI` in `FastCGI.php`, is loaded by the `Swoole\` PSR-4 rule of `composer.json`.
  - `ObjectProxy.php` — base class for the transparent proxy pattern used throughout (database proxies, `Curl`, etc.).
  - `StringObject.php` / `MultibyteStringObject.php` / `ArrayObject.php` — object-oriented wrappers around PHP strings/arrays, constructed via the global helpers `swoole_string()`, `swoole_array()`, etc. in `src/functions.php`.
  - `NameResolver/` — service discovery integrations (Consul, Nacos).
  - `RemoteObject/`, `Server/`, `Process/`, `Http/`, `Curl/`, `Thread/` — remote object RPC, server admin helpers, process manager, HTTP utilities, curl handle proxy, and ZTS thread helpers.
  - `Kafka/` — the Kafka client (`Swoole\Kafka`), previously `longlang/phpkafka`. Composer-only, listed in the `ignore` list of `src/embedded_manifest.php`, and not packed into the extension. Protocol specs live in `resources/message` and are regenerated by `examples/kafka/generate-message.php`.
- `src/ext/` — runtime patches/polyfills for other extensions when running under coroutines (`curl.php`, `sockets.php`, `mongodb.php`, `standard.php`).
- `src/std/exec.php` — coroutine-aware replacements for `exec()`/`shell_exec()`.
- `src/alias.php` — class aliases and `Co\` function aliases, with shorthand aliases controlled by `SWOOLE_USE_SHORTNAME`. New user-facing classes may need aliases here.
- `src/constants.php`, `src/functions.php` — global constants and helper functions loaded unconditionally. `constants.php` also defines `SWOOLE_LIBRARY_REMOTE_OBJECT_CONFIG`, the default `allowed_functions` / `allowed_classes` for remote object servers. Applications override the default daemon's lists through `swoole_library_set_option('default_remote_object_server_options', ...)`.
- `src/vendor_init.php` — the only entry of `autoload.files` in `composer.json`, and not packed into the extension. It returns early when `SWOOLE_LIBRARY` is already defined (the extension loaded its embedded copy with `swoole.enable_library=On`), so the Composer autoloader can coexist with the embedded library and its PSR-4 rules can supply the Composer-only modules. Otherwise it sets `swoole.enable_library=On` and loads every library file PSR-4 cannot autoload (constants, function files including those in `src/core`, `src/std`, `src/ext/*`, aliases) in the order of `src/embedded_manifest.php`, so a Composer install can replace the embedded library.

### Tests

Unit tests live in `tests/unit/`, mirroring the `src/core/` structure. `tests/bootstrap.php` loads the Composer autoloader only when the embedded library is disabled, and defines service connection constants. Every test class extends `Swoole\Tests\TestCase` (`tests/TestCase.php`), which extends counit's test case and carries `coRun()`; `tests/DatabaseTestCase.php` extends it in turn and adds the connection-pool helpers. Shared helpers: `tests/TestCase.php`, `tests/DatabaseTestCase.php`, `tests/HookFlagsTrait.php` — all three are loaded through the `autoload-dev.classmap` of `composer.json`, so a new one has to be added there. The same applies to `examples/grpc/generated` and `examples/grpc/Etcd`, which the gRPC example tests load and which need `google/protobuf`. Composer-only components (FastCGI, Grpc, Kafka, Debugger, Proxy) are not packed into the extension, but the `Swoole\` PSR-4 rule of `composer.json` supplies them from `src/core` in both test modes. `tests/www/` is the document root used by FastCGI/HTTP tests.

### Coding style

PHP-CS-Fixer enforces the style (see `.php-cs-fixer.dist.php`): strict types declaration in every file, the standard Swoole file header comment, aligned `=`/`=>` operators, and PSR-12/Symfony-based rules. Run it before committing:

```bash
docker compose exec app composer cs-fix
```

CI runs that same Composer script with `-- --dry-run --show-progress=none`, so the fixer version is pinned by `composer.json` (`^3.0`) in both places and a local pass means a CI pass. Arguments after `--` are forwarded to `php-cs-fixer`, so `composer cs-fix -- src/functions.php` checks a single path.

## Release notes and CHANGELOG.md

Every library release has a GitHub release message and a matching section in `CHANGELOG.md`; the `swoole-library-release` skill (`.claude/skills/swoole-library-release/SKILL.md`) automates publishing and defines the exact message layout. Content rules shared by both:

- Cover the major changes since the previous release of the same series (for the first release of a series, since the last release of the previous series): new features, behavior changes, bug fixes, deprecations/removals, and large internal efforts (e.g. a refactoring or modernization pass across the codebase). Leave out minor housekeeping — coding-style fixes touching a few files, CI tweaks, documentation typos — unless the change is big enough to be worth recording (e.g. a coding-style update across many files) or it is the only change in the release.
- Group entries under Keep-a-Changelog-style category labels, each a `Label:` paragraph followed by a bullet list: `Backward-incompatible changes:`, `Added:`, `Changed:`, `Deprecated:`, `Removed:`, `Fixed:`, `Security:` — only the categories that have entries, in that order.
- `Backward-incompatible changes:` comes first and holds every change that can break code that worked on the previous release: a different return value or exception, a changed default, a removed symbol, a dependency that is no longer installed. Such a change is listed there only, not a second time under `Changed:` or `Removed:`.
- Keep every bullet short: one sentence, two at most, saying what changed for the user. Leave out the implementation details, the reasoning behind the change, lists of examples and reassurances about what did not change, unless a user has to act on them; that material belongs in the commit message or the PR.
- Write bullets in plain language from a library user's perspective; reference PRs and issues the way existing entries do (`PR swoole/library#177`, `Fix issue swoole/library#164`, `swoole/swoole-src#5595`) or link the commit, and credit external contributors with `(by @username)`.

`CHANGELOG.md` is one file on `master` for all series, laid out like this:

- Releases are grouped by series: each series has a `## X.Y` heading, the newest series first (`## 6.3`, `## 6.2`, `## 6.1`, ...). Within a series, each version has a `### X.Y.Z (...)` section, the highest version first.
- Changes that are merged but not yet part of any release are recorded in a pending section headed `### X.Y.Z (unreleased)` for the next version of the series in development (6.3), kept first in its series. Right after a final release there is none. Never create or draft one until the user explicitly asks for it, even when `master` has commits that no section records. Writing the notes of a release the user asked to publish is not drafting a pending section: when the tag has no section of its own, they are written from its commits, shown to the user for approval, and then go into the release and its dated section. The other series have no pending section: nothing new is developed for them here.
- Each release has a section headed `### X.Y.Z (YYYY-MM-DD)` (version without the `v` prefix; a pre-release keeps its suffix, e.g. `### 6.3.0-rc2 (YYYY-MM-DD)`) that opens with the `Built-in PHP library included in [Swoole vX.Y.Z](...)` line. A new release goes at the top of its series, below the pending section if there is one; the publication dates of other series do not matter. The first release of a new series adds its `## X.Y` heading above the others.
- A release with no library changes replaces the grouped entries with a `This release is the same as Swoole Library [vA.B.C](...)` line, where `vA.B.C` is the release it is compared with (see the `swoole-library-release` skill).
- Publishing a release of another series never touches the pending section. Publishing a pre-release leaves it as it is and adds a dated section of its own. Publishing the final release of the pending version folds the shipped items into the new dated section, merges the sections of its pre-releases into it, and removes them.
- The text of a release has to describe what its tag contains. When the tag is older than the pending section, use the pending section as it stood at the tag (`git show vX.Y.Z:CHANGELOG.md`), not as it is today. A curated section is final text: copy it as it is, and mention a conflict with these rules in the report instead of editing it.
