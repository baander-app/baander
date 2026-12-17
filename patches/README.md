# Dependency patches

## PHP 8.5 ZTS initialization

`swoole-bundle-z-engine-php85-zts-init.patch` initializes nullable typed static
properties and resolves Zend executor/compiler globals through thread-local
storage on ZTS builds. Stable upstream 8.5.2, revision
`5c06419c4a1aaf87fda0d8065dd050c7e3d5380e`, still rejects thread-safe PHP and
does not contain these changes. The patch remains necessary for Baander's ZTS
application image; its hash is recorded in `patches.lock.json`.

Clean patch application proves source compatibility only. Qualification must
initialize z-engine through FFI inside the rebuilt application image and boot the
generated container. Host NTS execution cannot establish that the ZTS globals
and native layouts are correct.

## Review inventory

The tooling [dependency policy](../packages/baander-dev-dependencies/resources/php-dependencies.json)
classifies Composer projects, runtime declarations, patches and forks. Reviewed
upstream references identify comparison points; a changed reference requires a
new review and does not establish that a patch is obsolete.

## Symfony Redis Messenger delayed promotion

`symfony-redis-messenger-recoverable-delays.patch` targets the locked
`symfony/redis-messenger` 8.1.15, revision
`3320a2604aa187ab491525b3c92444185d6fe2fc`. Composer Patches 2.0.0 applies it; the reviewed
SHA-256 is recorded in `patches.lock.json`. Keep that lockfile available before
Composer installation, including in production image builds. The upstream package
retains its MIT license.

The patch file is the one reviewed for 8.1.10; its SHA-256 did not change. On
2026-11-24 Composer Patches applied it to 8.1.11 twice in the application image:
during the update that moved the lock, and during an install of that lock into an
empty `vendor/` directory. GNU patch 2.8 and `git apply --check` both place the
second hunk one line lower than the patch states, at line 480 of
`Transport/Connection.php`. Between 8.1.10 and 8.1.11 upstream changed parameter
attributes, connection error text and DSN parsing in that file. The rewritten
cluster host loop in `Connection::fromDsn()` is one line longer, which accounts for
the offset; none of the changes touches delayed promotion.

On 2026-12-17 the lock moved to 8.1.15. Composer Patches applied the unchanged file
twice in the CI image: when it reinstalled the package into the checkout's
`vendor/` directory, and during an install of that lock into an empty `vendor/`
directory. GNU patch 2.8 and `git apply --check` place the second hunk 12 lines
lower than the patch states, at line 491 of `Transport/Connection.php`. Between
8.1.11 and 8.1.15 upstream changed option and DSN validation, TLS for Sentinel and
Cluster connections, database selection for persistent connections, the keepalive
check and receiver state reset in that file. Those changes add 11 lines above the
hunk; with the one line from 8.1.11, that accounts for the offset. None of them
touches delayed promotion.

Upstream 8.1.15 also changed the default `serializer` option from
`Redis::SERIALIZER_PHP` to `Redis::SERIALIZER_NONE`. The patch encodes the
promoted stream entry with `_serialize()`, and `add()` writes stream entries
through `xadd()`, so both follow the client's configured serializer. The 8.1.15
receiver still reads entries written under the former default, with no class
allowed. On 2026-12-17 `php scripts/test.php run messaging` passed 180 tests with
2593 assertions against the patched 8.1.15.

Upstream 8.1.15, like 8.1.11, leases a due sorted-set member by moving its score
forward before inserting it into the stream. That improves recovery over the
previous removal-first algorithm, but does not provide Baander's bounded promotion
and immediate retry behavior. The retained patch selects a due member without
removing it and runs a Lua script that checks its score, inserts the stream entry,
then removes the exact member. A failed insertion retains the original due member.
The payload uses the native client's serializer, preserving bodies, headers and
existing delayed-member formats. Each poll promotes at most 100 messages.

This is recoverable, at-least-once promotion. Redis executes the script without
interleaving commands, but does not roll back writes after a script error. A failed
removal after insertion can therefore produce duplicate deliveries on retry.
Consumer effects still need their existing stable operation IDs and idempotency.
Malformed queue members are retained and reported, not silently discarded. Poison
members and Redis resource exhaustion can block promotion; quarantine and explicit
admission/backpressure remain separate work. The patch does not prove Redis writes
survive a host crash.

After dependency upgrades, verify applicability against a clean Composer install
and run `php scripts/test.php run messaging`. The delayed-promotion tests
exercise rejected stream writes, interrupted delayed-member removal, future due
times and payload preservation against disposable Redis. Never skip a failed patch
or relax these regressions to complete an upgrade. Remove the patch only after an
upstream release provides the required recovery behavior and the tests pass.
