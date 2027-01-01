# app:generate-vapid-keys

Generate a VAPID key pair for push notifications to browsers, for an installation that should not use the pair Bånder makes itself.

## Quick start

The Make examples below target the checkout's development preview. For an
installation, use the `dc` function from
[Install](../getting-started/installation.md#command-context) and replace
`make exec cmd="php bin/console …"` with `dc exec web php bin/console …`.

```bash
make exec cmd="php bin/console app:generate-vapid-keys"
```

Output:

```
VAPID Keys Generated
====================

 Add these to your .env file:

 VAPID_PUBLIC_KEY=BIj3...
 VAPID_PRIVATE_KEY=MIGT...

 [WARNING] Rotating keys will invalidate all existing push subscriptions.
```

## Details

VAPID (Voluntary Application Server Identification) keys let your server authenticate itself with push services. Push works without this command: Bånder [makes a pair of its own](../administration/notifications.md#keys-of-your-own-vapid) when none is configured.

Provision both keys through the instance's private environment configuration.
The public key can be shared with the frontend; keep the private key secret.
Follow [Notifications](../administration/notifications.md) when applying the
configuration to web and workers. The command only prints a pair; it changes no
active configuration or subscription.

## Important

Replacing the pair in use prevents delivery to subscriptions tied to the old
public key. Each browser subscribes again when it opens Bånder the next time.
Running this command does not install the pair.

## Exit codes

| Code | Meaning |
|------|---------|
| 0 | Keys generated successfully |

## Tips

- Keep the private key secret, and never commit it to version control.
- Store both keys alongside your other environment secrets.
