# PhpStorm and Xdebug

You edit Baander in PhpStorm and run it in a worktree preview, set up as the
[Quick Start](quick-start.md) describes. This page connects the two: the plugins,
a PHP interpreter and path mappings, step debugging with Xdebug inside the preview,
scopes and live templates for the bounded-context layout, and the IDE side of the
quality gates. The project's PHPStan rules mirror the pipe-operator inspection of
PhpStorm 2026.3 ([Coding Conventions](../development/coding-conventions.md#pipe-operator)),
so use that version or a later one to see the same findings in the editor.

## Plugins

### Essential

| Plugin | Why |
|--------|-----|
| **Symfony Support** (Daniel Espendiller) | Service container, routing, Messenger, Doctrine, Twig and forms. The tracked `.idea/symfony2.xml` enables it for this project. |
| **.env files support** | Highlighting and completion for `.env.example`, `.env.dev`, `.env.test` and your local `.env`. |
| **.ignore** | Completion in `.gitignore` and `.dockerignore`. |
| **Makefile Language** | The `Makefile` is the entry point for the preview workflow and the gates (`make preview-up`, `make exec`, `make phpstan`). |

PhpStorm resolves PHP attributes such as `#[Route]`, `#[AsMessageHandler]` and
`#[OA\Schema]` itself. The PHP Annotations plugin targets docblock annotations,
and `src/` has none, so it adds nothing here.

### Recommended

| Plugin | Why |
|--------|-----|
| **Rainbow Brackets** | Nested arrays and constructor calls in value objects and OpenAPI schemas get deep. Colored brackets help. |
| **String Manipulation** | Switches between camelCase, snake_case and PascalCase, for example between a property and its column or payload key. |
| **Key Promoter X** | Shows the keyboard shortcut for each action you take with the mouse. |
| **GitToolBox** | Inline blame, extra Git actions, auto-fetch. |

Skip Laravel Idea: Baander is a Symfony application, and Symfony Support covers the
framework.

## Project setup

### PHP interpreter

The application's PHP lives in images built from the root `Dockerfile`. A preview
runs its `app` service on the `dev-runtime` target, which adds the source and
Composer dependencies to the `dev` target. The persistent instance runs
`production` and the workers run `worker`. Every `make preview-up` build tags the
preview's image anew, so an IDE interpreter pointed at it goes stale. Build a `dev`
image for the IDE instead:

```bash
php scripts/build-application.php --target dev --tag baander:local
```

1. `Settings → PHP`: add a CLI interpreter from **Docker**, image `baander:local`.
2. Set the PHP executable to `/usr/local/bin/php`. The interpreter reports PHP 8.5.13.
3. Map the project root to `/var/www/html`, the application root that
   [`application-layout.json`](../../../packages/baander-configuration/resources/application-layout.json)
   gives the image, so paths match the preview's.

The root `docker-compose.yml` also has an `app` service on the `dev` target, which
a Compose-based interpreter could name. Compose stops on that file until the log
collector settings are supplied
([known gap](compose-stack.md#known-gap-log-collector-settings)), so the image is
the shorter route.

The `dev` image's entrypoint, [`docker/dev/entrypoint.sh`](../../../docker/dev/entrypoint.sh),
unloads Xdebug at every container start unless the container starts with
`XDEBUG_MODE=coverage`. Give runs that collect coverage that variable; other runs
go without Xdebug, which is also faster.

### Dependencies in the checkout

PhpStorm resolves Symfony, Doctrine and library classes from the checkout's
`vendor/`, and the interpreter's container reads the same directory through the
project mount. A preview does not fill it: its `app` container mounts a Docker
volume over `/var/www/html/vendor`, so a checkout that never ran Composer has only
the empty `vendor/` directory the mount needs. Install the application's
dependencies in the checkout with Composer on a PHP that has the extensions
`composer.json` requires. The `dev` image has them, and
[Development Compose Stack](compose-stack.md#4-install-php-dependencies) runs that
install in a one-off container. `make phpstan` also copies the checkout's installed
`vendor/` ([Backend Runners and Coverage](../testing/backend-runners.md#static-analysis)).

### Composer

`Settings → PHP → Composer`: `composer.json` at the project root, with Composer
taken from the interpreter.

### Server and path mappings

`Settings → PHP → Servers`:

- **Name:** `baander`. A command-line debug session selects this entry through
  `PHP_IDE_CONFIG`, as [Debug a console command or a test](#debug-a-console-command-or-a-test) shows.
- **Host and port:** the host name in the URL that `make preview-url` prints, port `443`.
- **Path mappings:** on, with the project root mapped to `/var/www/html`.

A preview bind-mounts the worktree at `/var/www/html`, so this one mapping covers
source and tests. It covers `vendor/` too while the checkout's dependencies and the
preview's volume come from the same `composer.lock`.

### PHPUnit

`Settings → PHP → Test Frameworks`: add **PHPUnit by Remote Interpreter** on the
Docker interpreter, load PHPUnit from the Composer autoloader, and set the default
configuration file to `phpunit.xml.dist`.

`phpunit.xml.dist` defines four suites: `Unit`, `StaticAnalysisRules`, `Functional`
and `Integration`. The standalone tooling suite has its own file,
`phpunit-tooling.xml.dist`. The tracked `.idea/phpunit.xml` registers `tests/` and
`packages/tsduck-php-ffi/tests/` as test directories. The test bootstrap loads the
checkout's `.env`, which the Quick Start copies from `.env.example`.

`Unit` and `StaticAnalysisRules` run in the interpreter's container. `Functional`
and `Integration` connect to PostgreSQL and Redis at the hosts `database` and
`redis` that `phpunit.xml.dist` names, and that container has neither. Run those
suites with the disposable runners in [Testing](../testing/README.md#quick-start).

## Debugging with Xdebug

### How the image loads Xdebug

Xdebug 3.5.0 is built into the `dev` target, and with it into the preview's
`dev-runtime` image and CI's `ci` image. The `production` and `worker` images do not
have it, so the persistent instance and the background workers cannot be debugged
this way. The [`Dockerfile`](../../../Dockerfile) copies
[`docker/dev/xdebug-main.ini`](../../../docker/dev/xdebug-main.ini) to
`/usr/local/etc/php/conf.d/xdebug.ini`:

| Setting | Value |
|---------|-------|
| `xdebug.mode` | `debug,develop` |
| `xdebug.client_host` | `host.docker.internal` |
| `xdebug.client_port` | `9003` |
| `xdebug.start_with_request` | `trigger` |
| `xdebug.discover_client_host` | `0` |

The file sets no `xdebug.idekey`. `docker/dev/xdebug-osx.ini` sits beside it, with
port `10000` and `xdebug.start_with_request = no`, but no build copies it.

Those settings take effect only after Xdebug is switched on. The container's
entrypoint runs before the web server. Unless the container starts with
`XDEBUG_MODE=coverage`, it comments out the `zend_extension` line in
`docker-php-ext-xdebug.ini` and sets `xdebug.mode = off`; its comment gives the
reason as a conflict with Swoole coroutines. Two shell aliases in `www-data`'s
`~/.bashrc` switch it for the running container: `debug-on` restores the
`zend_extension` line and sets `xdebug.mode = debug,develop`, and `debug-off`
undoes both. Either change reaches only PHP processes started after it. CI's
Xdebug runtime contract step runs
[`scripts/test-dev-xdebug-container.sh`](../../../scripts/test-dev-xdebug-container.sh),
which checks the pinned version, that a new container has Xdebug unloaded, that
`XDEBUG_MODE=coverage` collects coverage, and that the aliases load and unload it.

Two consequences follow. The preview's web server always runs without Xdebug: it
started PHP before any alias could run, and every container start, including
`make restart-app`, runs the entrypoint again. And Swoole coroutines and an active
Xdebug do not mix well even outside the web server. After its Swoole coroutines had
run, the registry harness crashed with exit 139 at request shutdown in each Xdebug
mode tried: `develop`, `debug`, `debug,develop` and `coverage`
([the learning](../../../docs/solutions/runtime-errors/registry-harness-exits-139-at-request-shutdown-under-an-active-xdebug.md)).
Step debugging is therefore for command-line processes in the preview's `app`
container: console commands and PHPUnit runs that do not start coroutines.

### Debug a console command or a test

1. In `Settings → PHP → Debug`, keep `9003` among the Xdebug debug ports. Set a
   breakpoint and choose `Run → Start Listening for PHP Debug Connections`.
2. Open a shell in the preview's `app` container and switch Xdebug on:

   ```bash
   make ssh
   debug-on
   ```

3. In that shell, name the server entry and start the process, such as a console
   command or a unit test. On Docker Engine for Linux, also set `XDEBUG_CONFIG` as
   [Reach PhpStorm from the container](#reach-phpstorm-from-the-container) shows.

   ```bash
   export PHP_IDE_CONFIG="serverName=baander"
   php bin/console about
   ./vendor/bin/phpunit -c phpunit.xml.dist tests/Unit/Catalog/Domain/Model/AlbumTest.php
   ```

4. Run `debug-off` when you are done.

`PHP_IDE_CONFIG` tells PhpStorm which server entry's path mappings apply to a
connection. The trigger is already in place. The `dev` target sets the environment
variable `XDEBUG_CONFIG=main`, and Xdebug's documentation treats any value of
`XDEBUG_CONFIG` as a legacy step-debugging trigger. Going by that documentation,
every PHP process in the container starts a session while Xdebug is on, `make exec`
commands included, without `XDEBUG_SESSION` or `XDEBUG_TRIGGER`. That is one more
reason to run `debug-off` afterwards.

### Reach PhpStorm from the container

`xdebug.client_host` names `host.docker.internal`. Docker Desktop resolves that name
to the host. Docker Engine on Linux resolves it only in containers that have a
`host-gateway` mapping. The root `docker-compose.yml` declares one, but the
preview's `app` service does not. On Linux, point Xdebug at the gateway of the
preview's private network instead. `make preview-status` prints the preview's `id`,
and the workflow labels the preview's private network with that `id` as its owner:

```bash
make preview-status
docker network ls --filter label=app.baander.development.owner=<id> --format '{{.Name}}'
docker network inspect --format '{{(index .IPAM.Config 0).Gateway}}' <network>
```

Pass the gateway in the `make ssh` shell before starting the process:

```bash
export XDEBUG_CONFIG="client_host=<gateway>"
```

`XDEBUG_CONFIG` carries Xdebug settings for that process and, as above, also
triggers the session. A host firewall that filters Docker bridges must admit TCP
port `9003` from that network.

### Change the settings

The image carries `docker/dev/xdebug-main.ini`, so an edit to it reaches a preview
through a rebuild: run `make preview-up` afterwards. For a single process, set
values through `XDEBUG_CONFIG` as above, or with `php -d`, for example
`php -dxdebug.client_host=<gateway> bin/console about`.

## Custom scopes

The `documentation-maintainer` skill generates this section, up to the usage note
after the tables, from the repository tree; regenerate it with the skill's PhpStorm
mode rather than editing the tables by hand. The rest of the page is written by hand.

Scopes limit searches, inspections and refactorings to part of the codebase. Create
them in `Settings → Appearance & Behavior → Scopes`. The patterns use PhpStorm's
scope language: `file:<directory>//*` matches a directory and its subdirectories,
and `&&` and `!` combine patterns. The tables were generated from the repository
tree on 2026-12-10. The wildcard in a middle path segment, as in
`file:src/*/Domain//*`, has not been checked in the IDE: the examples in JetBrains'
[scope language reference](https://www.jetbrains.com/help/phpstorm/scope-language-syntax-reference.html)
put wildcards only in file names and at the end of a path.

### Per-context scopes

One scope per directory under `src/`. Pattern: `file:src/<Context>//*`. Each glob
matches every file below its directory. The counts are PHP files; the globs also
match the `README.md` that 16 contexts have and one stylesheet in `Command`.
`src/Kernel.php` belongs to no context.

| Scope Name | Pattern | PHP files |
|------------|---------|-----------|
| `Context:Activity` | `file:src/Activity//*` | 81 |
| `Context:Auth` | `file:src/Auth//*` | 461 |
| `Context:Catalog` | `file:src/Catalog//*` | 627 |
| `Context:Command` | `file:src/Command//*` | 12 |
| `Context:Discovery` | `file:src/Discovery//*` | 34 |
| `Context:Favorites` | `file:src/Favorites//*` | 22 |
| `Context:Filesystem` | `file:src/Filesystem//*` | 11 |
| `Context:Library` | `file:src/Library//*` | 155 |
| `Context:Lyrics` | `file:src/Lyrics//*` | 60 |
| `Context:Media` | `file:src/Media//*` | 54 |
| `Context:Metadata` | `file:src/Metadata//*` | 123 |
| `Context:Notification` | `file:src/Notification//*` | 86 |
| `Context:Party` | `file:src/Party//*` | 80 |
| `Context:Playlist` | `file:src/Playlist//*` | 49 |
| `Context:QoL` | `file:src/QoL//*` | 38 |
| `Context:Radio` | `file:src/Radio//*` | 77 |
| `Context:Recommendation` | `file:src/Recommendation//*` | 76 |
| `Context:Scheduler` | `file:src/Scheduler//*` | 73 |
| `Context:Session` | `file:src/Session//*` | 65 |
| `Context:Shared` | `file:src/Shared//*` | 507 |
| `Context:Transcode` | `file:src/Transcode//*` | 298 |
| `Context:UserPreference` | `file:src/UserPreference//*` | 106 |

### Per-layer scopes

Twenty contexts have all four layers. `Command` has none of them, and `Filesystem`
has only `Application` and `Infrastructure`, with the rest of its code in
`Command/`, `Mime/` and `Watcher/`; the layer scopes miss those files.

| Scope Name | Pattern | PHP files |
|------------|---------|-----------|
| `Layer:Domain` | `file:src/*/Domain//*` | 377 |
| `Layer:Application` | `file:src/*/Application//*` | 1216 |
| `Layer:Infrastructure` | `file:src/*/Infrastructure//*` | 905 |
| `Layer:Interface` | `file:src/*/Interface//*` | 581 |

### Per-pattern scopes

`src/` holds no tests, so the patterns need no test exclusions. The counts are the
files each glob matches, and the last column says what those files are.

| Scope Name | Pattern | Files | What the glob matches |
|------------|---------|-------|-----------------------|
| `Pattern:Repositories` | `file:src/*/Domain/Repository//*` | 58 | Repository interfaces only, feature subfolders included |
| `Pattern:Handlers` | `file:src/*/Application//*Handler.php` | 197 | Files named `*Handler.php` in `CommandHandler/`, `QueryHandler/`, `Handler/` and other folders; 195 carry `#[AsMessageHandler]` |
| `Pattern:Ports` | `file:src/*/Application/Port//*` | 303 | 268 port interfaces and 35 other classes kept beside them; QoL's `Domain/Port/` is outside |
| `Pattern:Controllers` | `file:src/*/Interface/Controller//*` | 117 | 112 `*Controller.php` files, four traits and one other class |
| `Pattern:StateObjects` | `file:src/*/Domain/Model//*State.php` | 52 | 48 aggregate state objects, plus `VideoMatchState` and three enums |
| `Pattern:DomainModels` | `file:src/*/Domain/Model//*&&!file:*State.php` | 108 | Everything else in `Domain/Model/` |
| `Pattern:DoctrineEntities` | `file:src/*/Infrastructure/Doctrine/Entity//*` | 113 | Doctrine entities only |
| `Pattern:Resources` | `file:src/*/Interface/Resource//*` | 126 | API resources, Shared's `AbstractResource` included |
| `Pattern:DomainEvents` | `file:src/*/Domain/Event//*` | 45 | 36 domain events, plus Shared's base class, interface and outbox classes |
| `Pattern:Migrations` | `file:migrations//*` | 85 | Doctrine migrations |

**Usage:** In **Find in Files** (`Ctrl+Shift+F`) or **Inspect Code**, pick a scope
from the dropdown to limit the search. **Refactor → Rename** accepts a scope too,
to rename only within a context or layer.

## Bookmarks

The **Bookmarks** tool window (`Alt+2`) holds named bookmark lists, which replaced
the older Favorites lists. One list per context you are working in keeps its key
files one click away:

```
Bookmarks
├── Auth
│   ├── User.php                    (aggregate root)
│   ├── UserState.php               (state object)
│   ├── UserRepositoryInterface.php (repository contract)
│   ├── UserPortInterface.php       (application port)
│   └── UserEntity.php              (Doctrine entity)
├── Catalog
│   ├── Album.php
│   ├── AlbumState.php
│   └── ...
└── Transcode
    ├── TranscodeSession.php
    └── ...
```

### Numbered bookmarks

`Ctrl+Shift+<number>` sets a numbered bookmark (0–9, 10 in all), and
`Ctrl+<number>` jumps to it. One assignment for active work:

| Bookmark | File | Reason |
|----------|------|--------|
| `0` | Current context's aggregate root | The heart of the domain |
| `1` | Current context's repository interface | Where you add new queries |
| `2` | Current context's port interface | Where you add use-case methods |
| `3` | `config/services.yaml` | Aliases for new ports and repository interfaces |
| `4` | Current test file | Keep test and implementation side by side |
| `5` | Current handler | For navigating the command flow |

## Navigation tips

### Follow the request flow

Go to Declaration (`Ctrl+B`) and, at an interface, Go to Implementation
(`Ctrl+Alt+B`) walk down the layers:

```
Controller (Interface/)
  → dispatches Command
    → Handler (Application/CommandHandler/)
      → calls Port or Repository interface
        → Implementation (Infrastructure/)
          → Domain Model (Domain/Model/)
```

### Key navigation patterns

**Find the implementation of a port or repository interface:** Go to Implementation
(`Ctrl+Alt+B`) on the interface, for example `UserPortInterface` or
`UserRepositoryInterface`, jumps to the concrete class in Infrastructure.

**Aggregate, state and Doctrine entity:**

1. In `User.php`, `Ctrl+B` on `UserState` in the constructor opens `UserState.php`.
2. In `UserRepositoryInterface.php`, `Ctrl+Alt+B` on the interface opens
   `src/Auth/Infrastructure/Doctrine/UserRepository.php`. Start from the interface:
   `User.php` does not reference its repository.
3. In `UserRepository.php`, `Ctrl+B` on the `UserEntity` import opens the Doctrine
   entity.

**Find all handlers of a context:** `Ctrl+N` (Go to Class), type `*Handler`, and
filter by the context's folder, or use the `Pattern:Handlers` scope.

**Find all controllers:** `Ctrl+N` and `*Controller`, or `Ctrl+Shift+N` (Go to
File) and `*Controller.php`.

**Type hierarchy:** `Ctrl+H` on `AbstractResource` lists every API resource; on
`AbstractDomainEvent`, every domain event.

**File structure:** `Ctrl+F12` lists the members of the current file.

### Search Everywhere patterns

Search Everywhere (`Shift+Shift`) accepts wildcards. A name suffix finds most of a
kind, but not always only that kind:

| Search | Finds |
|--------|-------|
| `*State.php` | Aggregate state objects, plus value classes and enums whose names end in `State` |
| `*RepositoryInterface` | Repository contracts, nearly all in `Domain/Repository/`; a few sit in `Application/Port/` |
| `*PortInterface` | Ports with that suffix; many ports use another name, such as `TotpVerifierInterface` |
| `*Handler.php` | Message handlers, nearly all under `Application/` |
| `*Entity.php` | Doctrine entities |
| `*Resource.php` | API resources |
| `*Command.php` | Application commands in `Application/Command/` and console commands in `Interface/Console/` |
| `*Request.php` | Request DTOs, nearly all in `Interface/Request/` |

Domain events are named for what happened, such as `AlbumCreated`, so `*Event.php`
misses them. Use the `Pattern:DomainEvents` scope or `Ctrl+H` on
`AbstractDomainEvent`.

### Recent files

`Ctrl+E` (Recent Files) lists recently visited files and `Ctrl+Shift+E` recently
edited ones. When you work across layers, this is faster than the project tree.

### Between a test and its class

`Ctrl+Shift+T` (Go to Test) jumps between a class and its test. Tests are named
`<Class>Test` and mirror the `src/` layout under `tests/Unit/`, `tests/Functional/`
and `tests/Integration/`, as `tests/Unit/Catalog/Domain/Model/AlbumTest.php` does
for `Album`.

## Live templates

Live templates expand an abbreviation into the boilerplate that
[Coding Conventions](../development/coding-conventions.md) describes. Create them
in `Settings → Editor → Live Templates → + → Live Template` with the context set to
**PHP**, or write a template set file as shown at the end of this section. `$END$`
marks where the cursor lands after expansion.

The templates use these variables:

- `$CONTEXT$`: the bounded context, such as `Auth` or `Catalog`.
- `$ENTITY$`: the model or class name, such as `User` or `Album`. In `ddd-event` it
  is the event's class name, such as `AlbumCreated`.
- `$EVENT_NAME$` (`ddd-event` only): the stored event name, lower case, such as
  `album.created` or `user.password_changed`.
- `$NAME$` (`ddd-port` only): the port's name without the `Interface` suffix.

### ddd-command

**Abbreviation:** `ddd-command`
**Context:** PHP

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Application\Command;

final readonly class Create$ENTITY$Command
{
    public function __construct(
        $END$
    ) {
    }
}
```

### ddd-handler

**Abbreviation:** `ddd-handler`
**Context:** PHP

The attribute sits on `__invoke`. Return the model, a scalar or nothing, as the use
case needs.

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Application\CommandHandler;

use App\$CONTEXT$\Application\Command\Create$ENTITY$Command;
use App\$CONTEXT$\Domain\Model\$ENTITY$;
use App\$CONTEXT$\Domain\Repository\$ENTITY$RepositoryInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

final class Create$ENTITY$Handler
{
    public function __construct(
        private readonly $ENTITY$RepositoryInterface $repository,
    ) {
    }

    #[AsMessageHandler]
    public function __invoke(Create$ENTITY$Command $command): $ENTITY$
    {
        $END$
    }
}
```

### ddd-value-object

**Abbreviation:** `ddd-value-object`
**Context:** PHP

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Domain\Model;

final readonly class $ENTITY$ implements \Stringable, \JsonSerializable
{
    private function __construct(
        private string $value,
    ) {
    }

    public static function fromString(string $value): self
    {
        return new self($value);
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }

    public function jsonSerialize(): string
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
```

### ddd-state

**Abbreviation:** `ddd-state`
**Context:** PHP

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final class $ENTITY$State
{
    public function __construct(
        public readonly Uuid $id,
        public readonly PublicId $publicId,
        $END$
        public readonly DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
```

### ddd-aggregate

**Abbreviation:** `ddd-aggregate`
**Context:** PHP

Rename `create()` to the domain's verb where it has one, such as `register()` or
`issue()`.

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Domain\Model;

use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;
use DateTimeImmutable;

final class $ENTITY$
{
    private function __construct(
        private $ENTITY$State $state,
    ) {
    }

    public static function create(
        $END$
    ): self {
        return new self(new $ENTITY$State(
            id: new Uuid(),
            publicId: new PublicId(),
            createdAt: new DateTimeImmutable(),
            updatedAt: new DateTimeImmutable(),
        ));
    }

    public static function reconstitute($ENTITY$State $state): self
    {
        return new self($state);
    }

    public function getId(): Uuid
    {
        return $this->state->id;
    }

    public function getPublicId(): PublicId
    {
        return $this->state->publicId;
    }

    public function getState(): $ENTITY$State
    {
        return $this->state;
    }
}
```

### ddd-event

**Abbreviation:** `ddd-event`
**Context:** PHP

The outbox stores an event through `toPayload()` and rebuilds it with the static
`fromPayload()`. `OutboxSubscriber` skips an event that has no `toPayload()`, so
add each field to both methods.

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Domain\Event;

use App\Shared\Domain\Event\AbstractDomainEvent;
use DateTimeImmutable;

final readonly class $ENTITY$ extends AbstractDomainEvent
{
    public function __construct(
        $END$
        ?DateTimeImmutable $occurredAt = null,
    ) {
        parent::__construct($occurredAt);
    }

    public function eventName(): string
    {
        return '$EVENT_NAME$';
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromPayload(array $payload): static
    {
        return new self(
            occurredAt: new DateTimeImmutable($payload['occurred_at']),
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toPayload(): array
    {
        return [
            'occurred_at' => $this->occurredAt->format(DateTimeImmutable::ATOM),
        ];
    }
}
```

### ddd-repository

**Abbreviation:** `ddd-repository`
**Context:** PHP

Give the interface an explicit alias to its implementation in
`config/services.yaml`. Extend `Searchable` only when the repository implements
full-text search.

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Domain\Repository;

use App\$CONTEXT$\Domain\Model\$ENTITY$;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Domain\Model\Uuid;

interface $ENTITY$RepositoryInterface
{
    public function save($ENTITY$ $model): void;

    public function findByUuid(Uuid $uuid): ?$ENTITY$;

    public function findByPublicId(PublicId $publicId): ?$ENTITY$;

    public function delete($ENTITY$ $model): void;
    $END$
}
```

### ddd-port

**Abbreviation:** `ddd-port`
**Context:** PHP

A port is a use-case or outbound contract that a controller, handler or console
command depends on; persistence belongs to the repository interface. Name it for
its use case: the `PortInterface` suffix is optional. Alias it to its
implementation in `config/services.yaml`.

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Application\Port;

interface $NAME$Interface
{
    $END$
}
```

### ddd-resource

**Abbreviation:** `ddd-resource`
**Context:** PHP

Public payloads identify a model by its `PublicId`. Never return the state object or
a Doctrine entity as a response.

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Interface\Resource;

use App\$CONTEXT$\Domain\Model\$ENTITY$;
use App\Shared\Domain\Model\PublicId;
use App\Shared\Interface\Resource\AbstractResource;
use OpenApi\Spec as OA;

#[OA\Schema(
    type: 'object',
    properties: [
        'publicId' => new OA\Schema(
            description: 'Public identifier',
            type: 'string',
            minLength: PublicId::LENGTH,
            maxLength: PublicId::LENGTH,
            pattern: PublicId::SCHEMA_PATTERN,
        ),
    ],
    required: ['publicId'],
    component: '$ENTITY$Resource',
)]
final class $ENTITY$Resource extends AbstractResource
{
    public static function from(mixed $source): array
    {
        assert($source instanceof $ENTITY$);

        return [
            'publicId' => $source->getPublicId()->toString(),
            $END$
        ];
    }
}
```

### ddd-request

**Abbreviation:** `ddd-request`
**Context:** PHP

`#[MapRequestPayload]` takes this class. Its validation does not replace the
domain's invariant checks.

```php
<?php

declare(strict_types=1);

namespace App\$CONTEXT$\Interface\Request;

use OpenApi\Spec as OA;
use Symfony\Component\Validator\Constraints as Assert;

#[OA\Schema(
    type: 'object',
    properties: [
        'name' => new OA\Schema(type: 'string', default: ''),
    ],
    required: ['name'],
    component: 'Create$ENTITY$Request',
)]
final readonly class Create$ENTITY$Request
{
    public function __construct(
        #[Assert\NotBlank(message: '$ENTITY$ name is required.')]
        public string $name = '',
        $END$
    ) {
    }
}
```

### Template set file

PhpStorm also reads template sets as XML files from
`~/.config/JetBrains/PhpStorm<version>/templates/`. This file holds `ddd-command`;
add the other templates as further `<template>` elements in the same form, or create
them in the settings dialog:

```xml
<templateSet group="BaanderDDD">
  <template name="ddd-command" value="&lt;?php&#10;&#10;declare(strict_types=1);&#10;&#10;namespace App\$CONTEXT$\Application\Command;&#10;&#10;final readonly class Create$ENTITY$Command&#10;{&#10;    public function __construct(&#10;        $END$&#10;    ) {&#10;    }&#10;}" description="DDD CQRS Command" toReformat="true" toShortenFQNames="true">
    <variable name="CONTEXT" expression="" defaultValue="" alwaysStopAt="true" />
    <variable name="ENTITY" expression="" defaultValue="" alwaysStopAt="true" />
    <context><option name="PHP" value="true" /></context>
  </template>
</templateSet>
```

## Symfony plugin

The tracked `.idea/symfony2.xml` enables the plugin for this project and sets the
translation path to `translations`. The plugin indexes what the codebase declares:

- **Routing:** `#[Route]` attributes on controllers under
  `src/*/Interface/Controller/`, loaded by `config/routes.yaml` as attribute routes.
  Framework and bundle routes come from `config/routes/`.
- **Services:** `config/services.yaml`, with `config/services_packages.yaml` and
  `config/services_baander_navigator.yaml`. Each port and repository interface gets
  an explicit `alias:` to its implementation.
- **Messenger:** handlers carry `#[AsMessageHandler]` on `__invoke`.
- **Doctrine:** entities under `src/*/Infrastructure/Doctrine/Entity/` map with
  `#[ORM\…]` attributes.

Symfony writes an XML dump of the compiled container in debug mode,
`var/cache/dev/App_KernelDevDebugContainer.xml` for this kernel, and the plugin's
container-aware features read that dump. A preview keeps `var/` in a Docker volume,
so the dump exists only inside the `app` container, at
`/var/www/html/var/cache/dev/App_KernelDevDebugContainer.xml`, and the checkout's
`var/` holds no copy. Copy the file into the checkout's `var/cache/dev/` if you want
those features, and copy it again after changing services.

## Code quality tools

`make ci` and CI run the checks named below. The IDE integrations show their
findings while you edit.

### PHP CS Fixer

The repository has two PHP CS Fixer configurations and no general
`.php-cs-fixer.dist.php`:

- [`.php-cs-fixer.imports.php`](../../../.php-cs-fixer.imports.php) applies one rule,
  `fully_qualified_strict_types` with `import_symbols`: namespaced names are
  imported, never written inline. It covers `src/`, `tests/`, `packages/`,
  `scripts/` and the other PHP directories. `composer check:imports` is a `make ci`
  gate, and `composer format:imports` applies the rule.
- [`.php-cs-fixer.tooling.php`](../../../.php-cs-fixer.tooling.php) applies PER-CS 3.0
  and a few more rules to the workflow packages, `scripts/`, the tooling tests, the
  relay's tests and tools, and a few fixture scripts. `composer check:tooling-format`
  checks it, and
  `composer format:tooling` applies it.

In `Settings → PHP → Quality Tools → PHP CS Fixer`, use `vendor/bin/php-cs-fixer`
(from `php-cs-fixer/shim`) with `.php-cs-fixer.imports.php`. Its finder leaves out
`packages/swoole-bundle/`, a fork compared with upstream by file hash, and
`config/bundles.php`, which Symfony Flex rewrites, so keep IDE fixes away from them.
Run the tooling configuration from the command line on the files it covers.

### PHPStan

`Settings → PHP → Quality Tools → PHPStan`: `vendor/bin/phpstan` with the
configuration file `phpstan.dist.neon` and a memory limit of `1G`, as the Make
target passes. The gate itself is
`make phpstan PHPSTAN_OPTIONS='--no-progress <paths>'`, which runs in a disposable
CI container ([Backend Runners and Coverage](../testing/backend-runners.md#static-analysis)).
The tooling code has its own configuration, `phpstan-tooling.neon`, which
`composer analyse:tooling` runs.

### Inspections

The tracked profile, `.idea/inspectionProfiles/Project_Default.xml`, changes two
inspections. It enables ESLint, and it disables `PhpClassCanBeReadonlyInspection`,
because aggregate roots stay non-readonly `final class`es that hold a mutable state
object ([Coding Conventions](../development/coding-conventions.md#key-rules)).

PhpStorm's pipe-operator inspection reports the chains the project's PHPStan rules
fail on. Fix them in the order
[Coding Conventions](../development/coding-conventions.md#pipe-operator) gives:
PhpStorm's quick fix mishandles chains with multi-argument steps.

### EditorConfig

[`.editorconfig`](../../../.editorconfig) sets UTF-8, LF line endings, four-space
indentation, a final newline and trimmed trailing whitespace. `compose.yaml`,
`compose.*.yaml`, `*.yml`, `*.neon`, `*.json` and the JavaScript and TypeScript
extensions use two spaces; other YAML, such as `config/services.yaml`, keeps four.
Markdown keeps trailing whitespace. PhpStorm reads the file without a plugin.

## Shared IDE settings

Part of `.idea/` is tracked: `git ls-files .idea` lists 17 files. These change the
IDE's behavior:

| File | Effect |
|------|--------|
| `.idea/symfony2.xml` | Enables the Symfony plugin; translation path `translations` |
| `.idea/inspectionProfiles/Project_Default.xml` | The project inspection profile described above |
| `.idea/codeStyles/codeStyleConfig.xml` | Selects the IDE-level `Default` code style scheme; EditorConfig and PHP CS Fixer carry the project's formatting rules |
| `.idea/phpunit.xml` | Test directories `tests/` and `packages/tsduck-php-ffi/tests/` |
| `.idea/runConfigurations/Dev_Server.xml` | A **Dev Server** run configuration that runs `docker compose exec baander-app /var/www/html/bin/dev-server`. `baander-app` is the root Compose file's container name, not a service, and a preview does not use that file. Start the preview with `make preview-up` instead. |

`.gitignore` keeps per-user files out, among them `.idea/**/workspace.xml` and
`.idea/**/php.xml`. Configure the interpreter, the server entry, the PHPUnit and
quality-tool settings, bookmarks, color scheme and personal plugins on your own
machine; no code style export, inspection export or template set is tracked beyond
the files above.

## Keyboard shortcuts

These are the default Windows and Linux keymap shortcuts for the navigation above.
The default macOS keymap differs for several actions (Go to Class is `⌘O` there), so
look an action up in the keymap settings.

| Action | Shortcut | Use Case |
|--------|----------|----------|
| Go to Class | `Ctrl+N` | Jump to any domain model, handler or entity |
| Go to File | `Ctrl+Shift+N` | Jump by file name (e.g., `*State.php`) |
| Go to Declaration | `Ctrl+B` | Follow a symbol or import to its declaration |
| Go to Implementation | `Ctrl+Alt+B` | Port or repository interface → concrete class in Infrastructure |
| Go to Type Declaration | `Ctrl+Shift+B` | Jump to the type of a variable (e.g., the state object class) |
| Find Usages | `Alt+F7` | Who calls this method? Who constructs this command? |
| Recent Files | `Ctrl+E` | Return to files you visited recently |
| Recent Edited Files | `Ctrl+Shift+E` | Same, but only files you changed |
| Switcher | `Ctrl+Tab` | Quick-switch between open tabs |
| Go to Test | `Ctrl+Shift+T` | Jump between a class and its test |
| Type Hierarchy | `Ctrl+H` | All subclasses of `AbstractResource`, `AbstractDomainEvent` |
| File Structure | `Ctrl+F12` | Members of the current file |
| Search Everywhere | `Shift+Shift` | Wildcard search: `*Handler`, `*PortInterface` |
| Find in Files | `Ctrl+Shift+F` | Global text search; pick a scope to limit it to a context or layer |
| Rename | `Shift+F6` | Rename across the codebase; pick a scope first to limit its reach |
| Navigate Back | `Ctrl+Alt+←` | Return after jumping to an implementation |
| Navigate Forward | `Ctrl+Alt+→` | Undo the navigate-back |
| Toggle Bookmark | `F11` | Set an anonymous bookmark |
| Toggle Numbered Bookmark | `Ctrl+Shift+0-9` | Set a numbered bookmark |
| Go to Numbered Bookmark | `Ctrl+0-9` | Jump to a numbered bookmark |

## See also

- [Quick Start](quick-start.md) and [Development Environment](development-environment.md):
  the preview workflow this page assumes
- [Development Compose Stack](compose-stack.md): the root `docker-compose.yml`
- [Testing](../testing/README.md) and
  [Backend Runners and Coverage](../testing/backend-runners.md): suites, runners,
  coverage and static analysis
- [Coding Conventions](../development/coding-conventions.md): the patterns the live
  templates produce
- [Bounded Contexts](../contexts/README.md): what each scope's context does
- [Debugging a PHP CLI script](https://www.jetbrains.com/help/phpstorm/debugging-a-php-cli-script.html)
  (JetBrains) and [Step debugging](https://xdebug.org/docs/step_debug) (Xdebug)
- [Debugging PHP with Xdebug, Docker, and PhpStorm](https://thecodingmachine.io/configuring-xdebug-phpstorm-docker)
- [Xdebug documentation](https://xdebug.org/docs/)
