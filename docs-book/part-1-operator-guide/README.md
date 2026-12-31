# Operator manual

For a new Bånder instance, follow the reading path below. For an existing
instance, use the task and symptom tables to find the procedure you need.

Commands for an installation use the `dc` function that
[Install](getting-started/installation.md#command-context) defines, and run
on the installation host from its checkout. The deployment preset starts, stops
and reports the installation from the same host. Repository Make targets select
development instances, not an installation; see
[Which installation a command targets](getting-started/understanding-baander.md#which-installation-a-command-targets)
before carrying a command from one environment to another.

## Chapters

| Chapter | Coverage |
| --- | --- |
| [Getting Started](getting-started/README.md) | Component overview, deployment topology, storage requirements, host sizing, and installation through the deployment preset |
| [Configuration](configuration/README.md) | Deployment capability and size, media slots, PgBouncer pooler, environment variables, authentication limits, and live server/user settings |
| [Workers and Background Work](workers/README.md) | Control/execution worker pair, queue and outbox flow, version 9 manifest, credentials, and host lifecycle controller |
| [Media and Playback](media/README.md) | Library management, file watching, external metadata/lyrics APIs, video/audio transcoding, internet radio, Discover, offline downloads, and watch parties |
| [TV Box](tv-box/README.md) | Living-room TV setup, server address and `box.conf`, HDMI-CEC adapter, arrival HDR check, qualification tool, and recovery |
| [Administration](administration/README.md) | User accounts, roles, passkeys, OAuth clients, notifications, and the optional server-discovery registry |
| [Monitoring and Troubleshooting](operations/README.md) | Health probes, Prometheus metrics, Swoole stats, job and transport monitoring, logs, and symptom-led diagnostics |
| [Maintenance and Security](maintenance/README.md) | Backups, isolated restore verification, upgrading, secret rotation, breach recovery, and host hardening |
| [Commands](commands/README.md) | Complete reference for every `app:*` and `debug:*` console command |

## Reading path

1. **Understand what you will run.** Read [Understanding Bånder](getting-started/understanding-baander.md)
   for the path from files to playback, then [Deployment Topology](getting-started/deployment-topology.md)
   for the components and [Storage and Data](getting-started/storage-and-data.md)
   for what must be preserved.
2. **Install it.** Check [What you need](getting-started/system-requirements.md),
   then follow [Install](getting-started/installation.md).
3. **Operate it.** Choose a task below. [Monitoring and Troubleshooting](operations/README.md)
   explains where to look when a step fails.
4. **Prepare for changes.** Read [Backup and Recovery](maintenance/backup-and-recovery.md)
   before upgrading or recovering an instance. The optional
   [Registry](administration/registry.md) has separate storage and recovery requirements.

## Tasks

| I need to… | Start here |
| --- | --- |
| See how the pieces fit together | [Deployment Topology](getting-started/deployment-topology.md) |
| Size a host or choose a deployment capability | [What you need](getting-started/system-requirements.md) and [Deployment Capability, Size and Runtime](configuration/deployment-profiles.md) |
| Install an instance and scan its first library | [Install](getting-started/installation.md) |
| Reach the server from a phone, a tablet or a TV, at home or away | [Connect a phone or TV](getting-started/connecting-a-phone-or-tv.md) |
| Move music and movies from Plex, Jellyfin or Navidrome | [Try it beside your server](getting-started/migrating-to-baander.md) |
| Change an environment variable or server setting | [Environment Variables](configuration/environment-variables.md) and [Server and User Settings](configuration/server-settings.md) |
| Configure OAuth lifetimes, rate limits or passkeys | [Authentication and Rate Limiting](configuration/authentication-and-limits.md) |
| Add media, scan again or inspect file-watcher limits | [Library Management](media/library-management.md) |
| Add magazines and newspapers, or correct their titles and issues | [Reading](media/reading.md) |
| Add EPUB books, or correct their titles, authors and series | [Books](media/books.md) |
| Add audiobooks, correct them or move them out of a music library | [Audiobooks](media/audiobooks.md) |
| Add podcasts that were downloaded, and correct shows and episodes | [Podcasts](media/podcasts.md) |
| Add users or change access, passkeys and OAuth clients | [User Management](administration/user-management.md) |
| Configure metadata, artwork or lyrics enrichment | [External APIs](media/external-apis.md) |
| Understand original playback or converted audio/video | [Transcoding](media/transcoding.md) |
| Allow, limit or troubleshoot offline downloads | [Offline Downloads](media/offline-downloads.md) |
| Listen to internet radio, or find out why a station is silent | [Internet Radio](media/internet-radio.md) |
| Switch recommendations on | [Discover and Recommendations](media/discover.md) |
| Configure email, push or webhooks | [Notifications](administration/notifications.md) |
| Watch a film or listen to music together | [Watch Parties](media/watch-parties.md) |
| Move playback between devices, use Safari AirPlay or connect a Subsonic client | [Playback Destinations](media/playback-destinations.md) |
| Set up a TV box, run the arrival check or qualify its HDR, audio and input hardware | [TV Box](tv-box/README.md) |
| Provision, configure or run the worker pair from a host manifest | [Worker Deployment](workers/worker-deployment.md) |
| Inspect, replace or recover background workers | [Background Work](workers/background-work.md) |
| Preserve data or assess a restore | [Backup and Recovery](maintenance/backup-and-recovery.md) |
| Update code and schema | [Upgrading](maintenance/upgrading.md) |
| Rotate secrets or respond to exposed credentials | [Security](maintenance/security.md) |
| Operate the separate registry | [Registry](administration/registry.md) |

## Symptoms

| What I see | Start here |
| --- | --- |
| Web responds, but queued work does not progress | [Observe background work](workers/background-work.md#observe-background-work), then [Job Monitoring](operations/job-monitoring.md#job-monitoring) |
| Media has not appeared after a scan | [Media not appearing after scan](operations/troubleshooting.md#media-not-appearing-after-scan) |
| Conversion fails or playback cannot obtain output | [Transcoding failures](operations/troubleshooting.md#transcoding-failures) |
| A job failed, or I need its retry/cancellation evidence | [Retry and cancel](operations/job-monitoring.md#retry-and-cancel) and [Failed messages](operations/job-monitoring.md#failed-messages) |
| Redis, database, permissions or login checks fail | [Common Issues](operations/troubleshooting.md#common-issues) |
| Email, push or webhooks do not arrive | [Notifications](administration/notifications.md) |
| A worker operation has an uncertain outcome | [Stop, replace or recover workers](workers/background-work.md#stop-replace-or-recover-workers) |
| The TV shows a desktop, the remote does not work or HDR disappears | [TV box recovery and troubleshooting](tv-box/README.md#recovery-and-troubleshooting) |
| Registry lookup or readiness fails | [Registry readiness and failures](administration/registry.md#readiness-and-failures) |

## Components and reference

[Deployment Topology](getting-started/deployment-topology.md) is the component map.
For command arguments, options and outcomes, use [Commands](commands/README.md).
The chapter indexes above link to each subsystem's operating reference.
