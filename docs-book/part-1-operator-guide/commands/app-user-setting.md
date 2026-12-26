# app:user:setting

Show, set or reset one user's settings, such as the language Baander emails them in. It is the command-line counterpart of the settings section in the admin user dialog and of the `/api/admin/users/{publicId}/settings` endpoints, and it runs the same application service, so the same validation and logging apply.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Installation](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

List a user's settings:

```bash
make exec cmd="php bin/console app:user:setting get alice@baander.app"
```

Email the user in Danish:

```bash
make exec cmd="php bin/console app:user:setting set alice@baander.app language da"
```

Let the user follow the server default again:

```bash
make exec cmd="php bin/console app:user:setting reset alice@baander.app language"
```

## Arguments

| Argument | Required | Description |
|----------|----------|-------------|
| `action` | Yes | `get`, `set` or `reset` |
| `identifier` | Yes | The user's email address or public ID |
| `key` | For `set` and `reset` | Setting key, for example `language`. `get` without a key lists every setting |
| `value` | For `set` | New value, for example `da` |

## Options

| Option | Description |
|--------|-------------|
| `--json` | Print only the setting or settings, as the admin API's `data` payload, in JSON |

## Details

**get** without a key prints a table of the user's settings: the key, the value Baander uses now, where that value comes from, and the stored choice. With a key it also shows the value the setting would have after a reset, the allowed values, and whether the user may change the setting themselves.

The source column tells you why the user gets the value they get:

| Source | Meaning |
|--------|---------|
| `user` | The user, or an administrator on their behalf, chose this value |
| `server_default` | No choice is stored, so the setting follows a server setting; `language` follows `i18n.default_language` |
| `default` | No choice is stored, and the setting uses its own default |

The stored column shows `(none)` when no choice is stored. A stored value that is no longer allowed, such as a language Baander stopped offering, is shown with `(invalid)`; the user gets the value after a reset until the setting is changed.

**set** parses the value against the setting's definition the same way as [app:settings:set](app-settings.md) and stores it as the user's choice. It works for every user setting, including any that users cannot change themselves. **reset** deletes the stored choice. Both print the new value and its source.

With `--json`, `get` without a key prints the array `GET /api/admin/users/{publicId}/settings` returns as `data`, and `get` with a key prints that setting's entry of it. `set` and `reset` print the setting as `PUT` and `DELETE` on `/api/admin/users/{publicId}/settings/{key}` return it. Each entry has `key`, `label`, `type`, `options`, `userEditable`, `storedValue`, `storedValueValid`, `value`, `resetValue` and `source`.

Every `set` and `reset` leaves a [record](../administration/user-management.md#administrator-actions) of who changed the setting of whom, with the key and the old and new stored values; a change made here is recorded as one of the console. At the [log level](../operations/health-and-metrics.md#log-level) `info`, the log has the same, with the actor `cli`. Console access carries full authority, so the command asks for no role. In the admin API, an administrator can read a user's settings, and only a super administrator can change them.

Currently `language` is the only user setting. Its values are `en` (English), `da` (Dansk) and `th` (ไทย). See [Email language](../configuration/server-settings.md#email-language) for how Baander picks the language of each email.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | The settings were shown, or the choice was stored or removed |
| 1 | No user has the email address or public ID, the setting key is unknown, or another error occurred; the message says why |
| 2 | The action is unknown, `set` or `reset` lacks a key, `set` lacks a value, or the value is not allowed; nothing was changed |
