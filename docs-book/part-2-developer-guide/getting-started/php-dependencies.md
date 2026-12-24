# PHP dependency maintenance

After changing a Composer manifest, lock, runtime recipe or local dependency fix,
run the dependency checker before deciding that the stack is current. It separates
source and lock consistency from upstream currency and from runtime qualification.
The selected stack is PHP 8.5.14, Swoole 6.2.4 and Composer 2.11.1. Recipes retain
their intended ZTS or NTS mode; matching version declarations alone does not prove
that a rebuilt image has the required native behavior.

## Projects and locks

The [dependency policy](../../../packages/baander-dev-dependencies/resources/php-dependencies.json)
classifies all seven owned Composer projects. Discovery reports newly added source
manifests that have no classification.

| Manifest | Dependency ownership |
| --- | --- |
| `composer.json` | Application lock, including development packages |
| `scripts/composer.json` | Standalone tooling loader lock |
| `relay/composer.json` | Registry qualification loader lock |
| `packages/tsduck-php-ffi/composer.json` | TSDuck package lock and independent tests |
| `packages/baander-*/composer.json` | Local workflow and core packages consumed by root and scripts locks |
| `packages/baander-phpstan-rules/composer.json` | Local package consumed by the root lock |
| `packages/swoole-bundle/composer.json` | Local fork consumed by the root lock |

Consumer locks do not resolve a dependency package's own `require-dev` section.
Inspect the PHPStan rules and Swoole bundle development requirements separately,
using disposable copies for independent Composer resolution and package tests.
Keep those resolutions outside the checkout rather than adding library locks.
The 2026-10-31 constraint audit included every manifest's production and development
requirements: each public direct constraint admitted its latest stable release.
Constraint eligibility alone does not establish a compatible full development set.

`composer.json` and `scripts/composer.json` set `minimum-stability` to `stable`.
Each local path package is required with an explicit `@dev` flag, so only those
packages may resolve to a development version. Composer reads stability flags from
the root manifest alone, so a path package reached only through another path
package fails the stable minimum. `scripts/composer.json` therefore requires
`baander/configuration`, `baander/containers`, `baander/core`,
`baander/filesystem` and `baander/process` directly, although other path packages
already require them. Without those five entries, Composer 2.11.1 stopped on
2026-11-24 with "found baander/configuration[dev-main] but it does not match your
minimum-stability".

## Repeatable checks

Install the [standalone loader](workflow-tooling.md)
and put PHP 8.5 or newer with Swoole and exactly Composer 2.11.1 on `PATH`.
Run these commands from the repository root:

```bash
composer run-script --timeout=720 check:php-dependencies:local
composer run-script --timeout=720 check:php-dependencies
composer run-script --timeout=720 check:php-dependencies:advisories
php scripts/check-php-dependencies.php --local-only --format json
php scripts/check-php-dependencies.php --format json
php scripts/check-php-dependencies.php --advisories-only --format json
php scripts/check-php-dependencies.php --image-drift --format json
```

Local mode validates all classified manifests, reads both package sections of each owned
lock, compares runtime declarations, and checks patch metadata and the fork's
reviewed source hashes. Missing vendor metadata does not remove locked development
packages from the inventory. Local output explicitly excludes online currency,
advisories and registry image metadata.

Local and online mode also check the build inputs: every Dockerfile in the
repository, the image catalog
(`packages/baander-configuration/resources/tooling-defaults.json`) and the source
manifest the FFmpeg image's fetch script reads
(`docker/ffmpeg/build-script/sources.txt`). Each of these is a finding at its file
and line:

- an external image in `FROM`, `COPY --from` or a catalog role without an
  `@sha256:` digest;
- a fetched script piped into a shell, such as `curl … | bash`;
- a `curl` or `wget` download whose `RUN` instruction has no `sha256sum -c` per
  download, or no SHA-256 value written in the file;
- a `git clone` or `git fetch` whose `RUN` instruction names no 40-character commit;
- a PECL or PIE package fetched by name, and an `ADD` of a URL without `--checksum`;
- a source manifest entry whose pin is neither `sha256:` followed by a SHA-256 nor
  `git:` followed by a 40-character commit.

The check expands `ARG` defaults before it reads an instruction. A `FROM` that names
a build argument passes when the argument defaults to `scratch`, a digest or a project
image named `baander…`, because the build tooling fills it from the catalog. The
`buildInputs` section of the dependency policy names the catalog, the source
manifests and the roles the tooling builds itself (`application`, `postgres` and
`proxy`), which need no digest.

Image-drift mode resolves the tag of every digest pin in the Dockerfiles, the catalog
and the workflow files with `docker buildx imagetools inspect`, and reports a pin
whose tag now names another digest as a finding. It pulls and runs nothing. A pin
without a tag, such as the catalog's FFmpeg image, has nothing to compare and is
reported as evidence. A registry it cannot read is a gap.

Online mode compares independent latest stable releases for every direct requirement
and locked package, including indirect and development dependencies. It also collects
locked Composer audit and outdated evidence, runtime releases, and patch/fork upstream references. It needs
HTTPS-capable curl, upstream access and the configured Docker target with Buildx
registry inspection. A release remains visible when the host platform, declared
constraint or local path repository prevents Composer from selecting it.

Advisories-only mode runs `composer audit --locked` on each owned lock and assesses
nothing else: it skips validation, currency, runtime, patch and fork evidence. It
needs Composer 2.11.1 and HTTPS access to Packagist, but neither curl nor Docker. A
security advisory fails it, and so does a match with one of Composer's policy lists,
such as its malware list. Abandoned packages, advisories that a project's Composer
configuration ignores and releases inside a configured cooldown period appear in the
report without failing it. An outdated package does not fail it either, because the
mode never asks for newer releases.

A lock whose audit did not complete is incomplete evidence, so advisories-only mode
exits `2` when Packagist is unreachable, when Composer cannot run or when it prints
nothing. On 2026-11-24, Composer 2.11.1 without network access exited `100` with
"curl error 6 while downloading https://repo.packagist.org/packages.json" and no
report; the checker reads that as status `2`. The relay lock is the one refusal it
accepts. Composer exits `1` on that lock with "No installed packages found" instead
of a report. The checker then reads the lock itself and accepts the refusal only
when both package lists are empty.

| Status | Meaning |
| --- | --- |
| `0` | Requested checks completed without findings; local exclusions still apply. |
| `1` | Requested checks completed with findings. |
| `2` | Requested evidence is incomplete; earlier findings remain visible. |

The checker disables Composer plugins and scripts, isolates Composer settings and
cache, and does not install, update, relock or apply patches. No mode proves
clean patch application, installed extension versions or native runtime behavior.
[Checker environment and budgets](#checker-environment-and-budgets) lists what
each mode needs and how long it may run.

CI runs local mode on every push to `master` and every pull request. The
[Dependency advisories workflow](../contributing/continuous-integration.md#dependency-advisories)
runs advisories-only mode and image-drift mode every day and on manual dispatch. The full online
assessment remains an explicit maintenance action: it reports every package behind
its latest stable release as a finding, so it cannot pass while the blockers listed
[below](#remaining-stable-release-blockers) hold seven root packages back.

Composer's outdated view uses the maintenance host's extensions. A missing extension
can make its candidate older than the locked version: the 2026-10-31 host lacked
Sodium, so Composer reported JWT 4.0.4 against locked 5.6.1. Independent release
metadata confirmed 5.6.1 was current, and platform checks passed in the application
image. Read platform diagnostics alongside the independent comparison; a lower
host-selected candidate is not evidence that the application needs a downgrade.

### Checker environment and budgets

The checker refuses any Composer other than 2.11.1, because its validation and
JSON parsers target that version's interface. Host PHP must load Swoole: the
checker's process engine uses Swoole's signal and timer APIs. Local mode needs
neither curl nor Docker. Online mode needs HTTPS-capable curl, access to the named
upstream sources, and the configured Docker CLI and target with a Buildx plugin
that supports `buildx imagetools inspect --format '{{json .Image}}'`; it reads
the Composer image's registry configuration for every platform and compares its
PHP version with the policy minimum, without building, pulling or running the
image. Image-drift mode needs the same Docker target but not Composer.

Local mode checks each discovered manifest's classification against the
[dependency policy](../../../packages/baander-dev-dependencies/resources/php-dependencies.json).
Validation keeps Composer's `--strict` schema and lock checks; `--no-check-all`
turns off its warnings about overly strict or loose requirements. The exact native
and stub pins and the classified local development constraints are intentional,
and the stable-release and constraint checks assess their currency separately.
The fork check compares every current source file with the reviewed presence and
SHA-256 inventory, so a generated tree needs an explicit policy exclusion and a new
source manifest needs an owner and a classification.

Online mode fetches each package from Packagist once and keeps every project and
lock section that names it as evidence. A direct requirement also keeps its
declared constraint's eligibility; a transitive lock entry has no direct
constraint to assess. An empty owned lock is reported as such, because Composer
can skip its audit and return an empty outdated list.

Every Composer call runs with an explicit project directory, plugins and scripts
disabled, no cache and a private temporary Composer home. The checker removes
ambient manifest, vendor, home and cache overrides. It passes through the path,
home, temporary-directory, locale, TLS certificate and HTTP(S) proxy settings,
and `COMPOSER_AUTH`. Its upstream curl calls ignore curl configuration files and
use bounded HTTPS requests.

The `dependencies` workflow budget defaults to 600 seconds, and each external
operation also runs under the `process` budget, which defaults to 120 seconds.
Override both under `tooling.budgets`, following the
[configuration precedence](workflow-tooling.md#configuration-and-image-roles).
The Composer script examples pass `--timeout=720` so the script runner's default
300-second timeout does not stop the checker first. When one requested source
fails, the JSON and human output still carry the findings already collected.

## Remaining stable-release blockers

The root lock comes from a full update within the existing constraints on
2026-12-24. That day Composer 2.11.1 `outdated --locked`, run in the CI image,
listed 57 root packages behind their latest stable release. `why-not --locked`
named a requirement or conflict that holds 42 of them. The table groups all 57.

| Root locked package | Locked | Latest stable | Blocking requirement |
| --- | --- | --- | --- |
| 54 Symfony components, such as [symfony/framework-bundle](https://repo.packagist.org/p2/symfony/framework-bundle.json) | 8.1.0 to 8.1.15 | 8.2.0 to 8.2.2 | The root manifest requires `~8.1.0` to `~8.1.11` of each component it names, `baander/redis-rate-limiter` requires `~8.1.10` of three components, the 8.2 releases of ten components conflict with the locked 8.1 components, and `extra.symfony.require` is `8.1.*` |
| [jetbrains/phpstorm-stubs](https://repo.packagist.org/p2/jetbrains/phpstorm-stubs.json) | 2026.3 | 2026.3.1 | Deptrac 4.7.3 requires 2024.3, 2025.3, 2026.1, 2026.2 or 2026.3 |
| [swoole-bundle/z-engine](https://repo.packagist.org/p2/swoole-bundle/z-engine.json) | 8.5.2 | 8.5.3 | The root manifest requires exactly 8.5.2, which keeps the PHP 8.5 ZTS initialization patch |
| [swoole/ide-helper](https://repo.packagist.org/p2/swoole/ide-helper.json) | 6.2.4 | 6.3.2 | The root manifest requires exactly 6.2.4, the selected Swoole version |

`why-not --locked` named a holder for 39 of the 54 Symfony components. For the
other 15, all transitive, it reported that no installed package has a requirement
that excludes the latest release, whether Composer plugins were enabled or
disabled. Those 15 are `symfony/clock`, `config`, `dom-crawler`, `error-handler`,
`filesystem`, `finder`, `http-foundation`, `mime`, `options-resolver`, `process`,
`security-core`, `security-csrf`, `string`, `type-info` and `var-exporter`. The
update printed `Restricting packages listed in "symfony/symfony" to "8.1.*"`, so
Symfony Flex probably holds them through `extra.symfony.require`. That cause is
inferred from the update output; no command confirmed it.

Moving to Symfony 8.2 takes a constraint change in three places: the root
manifest, `baander/redis-rate-limiter` and `extra.symfony.require`. Until then, a
full update within the constraints keeps the 8.1 components. Deptrac 4.7.3 is its
latest stable release, so no Deptrac update admits PhpStorm stubs 2026.3.1.
[Local fixes and native pins](#local-fixes-and-native-pins) explains the z-engine
and `swoole/ide-helper` pins.

No other root package is behind its latest stable release. `composer.json` sets
`bump-after-update`, so an update also raises the lower bounds in the manifest; pass
`--bump-after-update=no` to keep them. The scripts and TSDuck
locks also had full updates within their constraints on 2026-12-24, and
`outdated --locked` then reported both up to date. The relay lock holds no
packages.

On 2026-11-24 the exact requirements in
[reli-prof 0.12.0's manifest](https://github.com/reliforp/reli-prof/blob/22ef419d0670cd257fdf7970efafbe0fa09464ae/composer.json)
held `monolog/monolog`, `webmozart/assert`, `amphp/amp`, `amphp/parallel` and
`symfony/monolog-bundle` behind latest. The two amphp packages left the lock with
the profiler on 2026-12-07, and the 2026-12-12 update moved the other three to
their latest releases.

This dated currency assessment does not establish that every rebuilt image or
application qualification gate has passed. Acceptance evidence belongs in the
commit messages that land it, and open acceptance work in
[ROADMAP.md](../../../ROADMAP.md#dependencies).

## Local fixes and native pins

The Swoole bundle remains a path fork, reviewed against upstream v0.35.6 at
`81f35b1fac4f7df2a173b6ae83a194e2ad6d8047`. Its local source inventory and
decisions are recorded in the [bundle audit](../../../packages/swoole-bundle/upstream-review.json)
and [maintenance notes](../../../packages/swoole-bundle/README.md#baander-fork-maintenance).
A changed upstream reference requests another review; matching metadata does not
prove that the local behavior is unnecessary.

The exact z-engine 8.5.2 selection retains the PHP 8.5 ZTS initialization patch.
Swoole runtime declarations, platform metadata and stubs agree on 6.2.4; their
agreement does not establish the installed extension version. The Redis Messenger
patch retains bounded, recoverable delayed promotion on Symfony 8.1.15. See the
[patch guide](../../../patches/README.md) for upstream references, native limits and
the owning regressions. Preserve those proofs when changing a pin or removing a
patch.

The unused reflection fork was removed after tracing callers and registration:
no external consumers or autoload registration side effects required it. It is
not an active fork exception. Clean autoload and generated-container qualification
remain separate checks from that source trace.

## TSDuck qualification blocker

The package's independent PHPUnit configuration requires a real FFI library and
fails if native prerequisites are missing. Run it inside the selected CI runtime,
after installing the package's own locked development dependencies:

```bash
TSDUCK=/usr/lib php -d ffi.enable=true packages/tsduck-php-ffi/vendor/bin/phpunit \
  --configuration packages/tsduck-php-ffi/phpunit.xml.dist
```

The 2026-10-31 run fails during bootstrap: the bindings declare `tspyphp*` polling
functions that the upstream TSDuck v3.43-4549 library does not export. Neither the
Docker build inputs nor repository history contain the C++ bridge implementation.
The Composer update does not repair that gap. Native TSDuck qualification and its
automatic CI gate remain blocked pending a separately scoped bridge implementation;
missing functions must not be hidden by skipping tests or invoking PHP callbacks
from native background threads.
