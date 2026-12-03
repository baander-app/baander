# app:oauth:generate-keys

Create the key that the configured access token signing mode reads, when it does not exist yet. In the default `hmac` mode that is a secret of 256 bits; in the `rsa` mode it is an RSA key pair of 2048 bits. Each file is created with mode `0600`.

## Quick start

```bash
make exec cmd="php bin/console app:oauth:generate-keys"
```

## Details

The command has no arguments or options. `OAUTH_ACCESS_TOKEN_SIGNING` (`auth.access_token.signing`) selects what it creates:

| Mode | Creates | Path from |
|------|---------|-----------|
| `hmac` (the default) | The access token secret: 64 hexadecimal characters and a line ending | `OAUTH_ACCESS_TOKEN_SECRET_PATH` (`auth.access_token.secret_path`) |
| `rsa` | The private and the public key, in PEM | `OAUTH_PRIVATE_KEY_PATH` and `OAUTH_PUBLIC_KEY_PATH` (`auth.private_key_path`, `auth.public_key_path`) |

Any other value of `OAUTH_ACCESS_TOKEN_SIGNING` makes the command fail without creating a file. The command creates only the files of the selected mode and leaves the other mode's files as they are. Missing parent directories are created.

The command refuses an existing target, including a symlink, and does not prompt or overwrite in interactive or non-interactive mode. In the `rsa` mode it also refuses identical private and public paths. To replace a secret or a key pair, use the [staged rotation procedure](app-auth-rotate-secrets.md). Pass `--skip-keys` to `app:dev:setup` when reusing initialized keys.

The key material is generated, and a key pair is checked, before any file is written. Each target is created exclusively with mode `0600`. If a write fails, the command removes only files it can identify as created by that invocation; inspect the paths before retrying. The command prints the paths it created, never the secret or the private key.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The secret or the key pair was created |
| 1 | Unknown signing mode, existing or unsafe target, key generation or validation failure, or file write failure |

## Tips

- Run this once during initial setup; a preset installation's `start` and `app:dev:setup` run it when the configured mode's key is missing. The web server reads the files at every start.
- Never commit the generated secret or private key to version control.
- Re-running this command fails without changing existing files. Use `app:auth:rotate-secrets` for replacement.
