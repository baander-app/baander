# User Management

Use this page to create an account, assign its authority, change its settings or
end its access. [Account recovery](account-recovery.md) covers lost credentials and
email changes; [OAuth clients](oauth-clients.md) covers applications acting for users.
Library membership separately controls which media a user can read; see
[Library management](../media/library-management.md).

Run commands on the installation host, from its checkout, in the shell where the
[`dc` function](../getting-started/installation.md#command-context) is defined. Console access carries full authority;
it does not apply the admin API's role checks. Make commands target development
instances; see the [development environment guide](../../part-2-developer-guide/getting-started/development-environment.md).

## Creating Users

An operator creates accounts with the `app:user:create` command or in the admin panel. An account the operator creates starts verified, so the user can log in right away.

Self-registration through the sign-up page and the public `POST /api/auth/register` endpoint is closed by default. A super administrator opens it with the `auth.registration_open` [server setting](../configuration/server-settings.md#server-settings). A self-registered account starts unverified and can do little more than confirm its address until the user opens the emailed link, so open registration only when the server sends email. See [Registration and address changes](../configuration/account-security.md#registration-and-address-changes).

Create a regular user:

```bash
dc exec web php bin/console app:user:create alice@baander.app Alice
```

Create an admin (the command asks for confirmation before granting admin privileges):

```bash
dc exec web php bin/console app:user:create admin@baander.app Admin --role admin
```

### Arguments and options

| Argument / option | Required | Default | Description |
|-------------------|----------|---------|-------------|
| `email` | Yes | — | User's email address |
| `name` | Yes | — | Display name |
| `--password` | No | — | Read password from stdin instead of prompting interactively |
| `--role` | No | `user` | Role: `user`, `admin` or `super-admin`; repeat the option for several |
| `--force` | No | — | Grant an admin role without the confirmation prompt; required when no terminal is attached |
| `--json` | No | — | Print the created user as JSON, the same data as `POST /api/admin/users` |

For scripted use, provide a protected password file through stdin with `--password`
and disable Compose terminal allocation with `-T`:

```bash
dc exec -T web php bin/console app:user:create alice@baander.app Alice --password < /secure/path/initial-password
```

See the [full command reference](../commands/app-user-create.md) for exit codes and additional details.

### Password requirements

A password must be 8 to 255 characters. There is no formal password policy beyond this — no complexity rules, no expiration, and no history. Passwords are hashed with Argon2id (memory cost: 65536, time cost: 4), a memory-hard hash that makes the hashes in a stolen database expensive to crack. See the [security guide](../maintenance/security.md#password-security) for more on password hashing.

## Roles

Bånder uses three roles:

| Role | Description |
|------|-------------|
| `ROLE_USER` | Standard user — can browse libraries, stream media, create playlists, and manage their own preferences |
| `ROLE_ADMIN` | Administrator — has access to the operational and management API endpoints; some changes there need `ROLE_SUPER_ADMIN` |
| `ROLE_SUPER_ADMIN` | Super administrator — includes `ROLE_ADMIN` and may also make the changes reserved for it, such as creating administrators, changing [server settings](../configuration/server-settings.md#server-settings) and [users' settings](#user-settings), and registering, rotating secrets of, replacing keys of and revoking [OAuth clients](oauth-clients.md#oauth-clients) |

Roles apply in Bånder's own web and desktop apps. A token that another application obtained through [OAuth](oauth-clients.md#oauth-clients) counts the user as `ROLE_USER` alone, whatever roles the account has, so an administrator who connects a third-party app does not hand it administrator access.

Roles are assigned at creation time with the `--role` flag. To change them later, [app:user:roles](../commands/app-user-roles.md) replaces a user's roles with the set you give; a super administrator can do the same in the admin panel or through the admin API (`POST /api/admin/users/{publicId}/roles`):

```bash
dc exec web php bin/console app:user:roles alice@baander.app ROLE_USER ROLE_ADMIN
```

The install keeps at least one enabled super administrator. Demoting, disabling or deleting the only enabled one is refused, in the admin API with `409` and `details.reason` `last_super_admin` and on the console with exit code 1; make another user a super administrator first. A disabled super administrator does not count, and an install that has no enabled super administrator refuses none of these changes. Such changes take turns, so two super administrators who demote each other at the same moment leave one of them a super administrator.

### Who can manage users

Two [server settings](../configuration/server-settings.md#server-settings) decide what an administrator who is not a super administrator may do on the admin **Users** page and the `/api/admin/users` endpoints:

| Setting | Default | While it is on |
|---------|---------|----------------|
| `admin.can_view_users` | `true` | Administrators may list users. While it is off, the list request gets `403` and the page explains why. |
| `admin.can_create_users` | `false` | Administrators may create users, but only with the User role. The setting never lets an administrator create another administrator. While it is off, the page hides **Create User**. |

Bånder reads both settings on every request, so a change applies at once. Super administrators may always list and create users, with any role. Every other change to an account, such as editing it, assigning roles, resetting its password, disabling, enabling or deleting it, needs `ROLE_SUPER_ADMIN`. Administrators who are not super administrators therefore get a single **View** action for each user, which opens the user dialog read-only.

The console commands are not affected by these settings: console access carries full authority.

## Recover access or change sign-in details

Use [Account recovery and sign-in methods](account-recovery.md) for:

- [Passkeys](account-recovery.md#passkeys-webauthn) and [TOTP](account-recovery.md#totp-2fa), including a lost authenticator.
- [Password resets](account-recovery.md#resetting-a-password), with or without working email.
- [Email verification](account-recovery.md#verifying-email-addresses) and [address changes](account-recovery.md#changing-an-email-address).

## User Settings

Each user has settings of their own. One is `language`, the language of the emails Bånder sends the user and of the messages its API returns; emails follow the server default until the user or an administrator chooses a language. [Email language](../configuration/server-settings.md#email-language) explains how Bånder picks the language of each email. [User settings](../configuration/server-settings.md#user-settings) lists the others, among them the video playback choices and the two party settings, `party.count_in_history` and `party.may_host`, which [Watch parties](../media/watch-parties.md#limits-and-the-hosting-permission) describes, and the three download settings, `download.allowed`, `download.max_quality` and `download.max_active`, which [Offline downloads](../media/offline-downloads.md#who-may-download) describes.

Users change their own language in **Settings**. Administrators see a user's language in the admin user dialog; super administrators can change it there, and other administrators see it read-only. Operators use the CLI:

```bash
dc exec web php bin/console app:user:setting get alice@baander.app
dc exec web php bin/console app:user:setting set alice@baander.app language da
dc exec web php bin/console app:user:setting reset alice@baander.app language
```

The command accepts an email address or public ID. `reset` removes the choice, so the user follows the server default again. See [app:user:setting](../commands/app-user-setting.md).

The admin API offers the same operations. Users are addressed by public ID:

| Method | Path | Role | Purpose |
|--------|------|------|---------|
| `GET` | `/api/admin/users/{publicId}/settings` | `ROLE_ADMIN` while `admin.can_view_users` is on | List the user's settings, including a stored value that is no longer allowed, marked `storedValueValid: false` |
| `PUT` | `/api/admin/users/{publicId}/settings/{key}` | `ROLE_SUPER_ADMIN` | Set the user's choice; the body is `{"value": <value>}` |
| `DELETE` | `/api/admin/users/{publicId}/settings/{key}` | `ROLE_SUPER_ADMIN` | Remove the user's choice |

Super administrators can set every user setting, including any that users cannot change themselves. Each change made through the admin API or the CLI leaves a [record](#administrator-actions) of who made it, with the key and the old and new stored values.

## Disabling and Enabling Users

Disable a user account to revoke access without deleting it:

```bash
dc exec web php bin/console app:user:disable alice@baander.app
```

Re-enable a disabled account:

```bash
dc exec web php bin/console app:user:enable alice@baander.app
```

Both commands accept an email address or public ID as the identifier. Disabling saves the
account state and revokes access and refresh tokens in one transaction, then asks
the web server to close open WebSocket connections. Run it in the web container so
it can reach that server. Enabling restores the account, but restores none of its
revoked tokens: the user signs in again. See [app:user:disable](../commands/app-user-disable.md) and [app:user:enable](../commands/app-user-enable.md) for details.

Disabling acts on one account; global credential rotation affects every user and
belongs to [Security](../maintenance/security.md). A disable does not end every media transfer
at once: a response already streaming can finish, and a signed video URL carries no
token, so it serves whoever holds it until it expires or its job's owner loses access;
disabling the owner refuses its next request. Read [Disabled accounts](sessions-and-access.md#disabled-accounts) before treating a disable as the end of every media transfer.

## Deleting Users

[app:user:delete](../commands/app-user-delete.md) deletes an account through the same use case as the admin panel. It asks for confirmation on a terminal and needs `--force` in a script:

```bash
dc exec web php bin/console app:user:delete alice@baander.app
```

Deletion cannot be undone. The podcasts that the user subscribed to stay, because others hear them, and an administrator can [end them](../media/podcasts.md#subscribe-to-a-podcast). Once the deletion is saved, the web server closes the user's open WebSocket connections; run the command in the web container so it can reach that server. To stop someone from signing in while keeping their account, disable it instead.

## Administrator actions

Bånder records six kinds of action when an administrator or a console command takes them:

| Action | The record also names |
|--------|-----------------------|
| End a running party | The party and its host |
| Remove a user from a party | The party, the user, and whether they were a member |
| Delete a party room | The room and its owner |
| Clear one or all rate limiters | The limiters, and those that could not be cleared |
| Change or reset a user's setting | The user, the key, and the old and new stored value |
| Change a person of the catalog | The person and the operation |

A record says when the action was taken and by whom. An action through an administrator's route or a command is recorded also when the party, the room or the account is the administrator's own; what a host, an owner or a user does through their own routes is not. A party's end, a removal, a room's deletion, a setting and a person change only together with their record.

Super administrators read the records on the **Administrator actions** tab of the admin security area, at `GET /api/admin/actions`, or with [app:admin-action:list](../commands/app-admin-action-list.md). Nobody can change or delete one there. Bånder shows a record for one year; a daily job then deletes it.

Deleting an account takes its name out of the records and leaves the rest. An action of a deleted administrator then reads as one of a deleted administrator, not of the console. The records tell honest administrators apart; they prove nothing against one who deletes the account they acted with, or who can change the database.

Other actions, such as disabling an account or changing its roles, are not recorded.

## OAuth Clients

An application acting for a user needs a registered client and the user's approval.
[Manage OAuth clients](oauth-clients.md) covers registration, client keys and secrets,
revocation and the approval pages. Delegated tokens do not carry administrator authority.
