# app:user:deletion:finish

Go on with the deletion of accounts that broke off, for example because the server was stopped. A scheduled job runs the same check every minute; run the command to apply it at once.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Install](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:user:deletion:finish"
```

## Details

[app:user:delete](app-user-delete.md) and the admin panel delete an account in several steps. The first one ends the account: nobody can sign in with it any more. The others remove what it has. When the work stops in between, the account is still in the list of users, as a disabled one, and nobody can enable or change it. This command removes the rest. Deleting the account again does the same.

The command leaves a deletion alone that somebody worked on within the last two minutes, so it does not get in the way of one that still runs. When an account cannot be removed, the command logs the reason and goes on to the others, then exits with an error that names the accounts that are left. The scheduled job tries them again after two minutes.

The scheduled job is installed with the database schema as **Finish account deletions**; pause or change it in the admin panel's scheduler. While it is paused, a deletion that broke off stays as it is.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Nothing is left of the accounts whose deletion had broken off; the message says how many there were |
| 1 | An error occurred, or one or more accounts could not be removed; the message says how many are gone and names the public IDs of the others |
