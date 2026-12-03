# app:dev:setup

Bootstrap the development environment: run migrations, create the access token key, seed OAuth clients, and create dev users. This development-only command runs the other setup commands as isolated subprocesses.

The development lifecycle runs this only when initializing an empty instance.
`make exec` below targets the current worktree's preview. Do not rerun setup with
`--fresh` as a lifecycle or adoption step.

## Development only

The command runs only when the kernel environment is `dev` or `BAANDER_DEVELOPMENT_INSTANCE=1` is set. Otherwise it runs none of its steps, so even `--fresh` drops nothing, and it prints that requirement and exits with code 1. The development lifecycle sets the variable on the persistent development instance and on worktree previews, so the persistent instance initializes although its kernel runs as `prod`. Production images do not set it.

## Quick start

```bash
make exec cmd="php bin/console app:dev:setup"
```

Start from a clean database:

```bash
make exec cmd="php bin/console app:dev:setup --fresh"
```

## Options

| Option | Default | Description |
|--------|---------|-------------|
| `--fresh`, `-f` | off (boolean flag) | Drop all tables and clear cache before setup |
| `--skip-keys`, `-k` | off (boolean flag) | Skip the access token key check and creation |
| `--origin` | `https://baander.test` | Instance origin for a newly created OAuth client |

## Details

The command runs these steps in order, each as a separate `php bin/console` subprocess:

1. If `--fresh`: `doctrine:schema:drop --force --full-database`, then the cache directory is removed.
2. `doctrine:migrations:migrate --no-interaction`
3. Unless `--skip-keys` is given or the key of the configured signing mode exists: `app:oauth:generate-keys --no-interaction`
4. `app:auth:setup-clients --origin=<instance-origin> --no-interaction`
5. `app:dev:create-users --no-interaction`

Unless `--skip-keys` is given, the command checks the access token key of the mode
`OAUTH_ACCESS_TOKEN_SIGNING` selects before the migrations. In the default `hmac`
mode it keeps an existing secret file and creates one when none exists, also beside
an RSA key pair; a secret path that is not a regular file fails setup. In the `rsa`
mode it keeps a valid matching key pair; a partial or mismatched pair fails setup
instead of being replaced. The origin is passed to OAuth client setup
and applies only to a new client; an existing client keeps its identity.

Each subprocess boots a fresh kernel, so it is unaffected by the cache clear of
`--fresh`, which deletes compiled container classes the parent process has already
loaded. A failed subprocess prints its error output, stops setup before later
steps, and returns a failure exit code.

On success the command prints the dev account credentials (`admin@baander.test` / `admin`, `user@baander.test` / `user`).

## Tips

- Use `--fresh` only when you want a completely clean database: it drops every table.
- Pass `--skip-keys` to skip the key check and key creation. Without it, setup keeps the existing key of the configured mode and creates one only when it is missing.
- Production refuses the command because it can drop every table and creates accounts with public passwords.
