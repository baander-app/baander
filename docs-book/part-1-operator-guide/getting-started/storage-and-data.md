# Storage and Data

A database backup cannot recover a missing music file, and a copy of converted
video cannot recover accounts or library membership: Bånder keeps those things
in different places. Before maintenance, identify each store and the processes
that can still write to it.

This chapter describes the data to account for. Use [Backup and Recovery](../maintenance/backup-and-recovery.md)
for capture and recovery prerequisites, and [Install](installation.md)
for the installation's volume layout.

## What must be preserved

**Authoritative data** records choices or state that another store cannot simply
recreate. **Derived data** can be produced again only while its required sources,
configuration and execution path remain available. **Transient state** describes
current activity or short-lived credentials; losing it can still interrupt work
or change security behavior.

| Store | Writers and contents | Preservation meaning |
|---|---|---|
| Main PostgreSQL database, selected by `DATABASE_URL` | Web, console commands and background processes write accounts, credentials/token records, libraries, memberships, catalog, settings and job history. Background processes also write scheduling, outbox, failed-message and execution/ownership records. | Authoritative application and coordination state. Restoring catalog records alone does not restore the instance. |
| Redis | Web and background processes write caches, PHP sessions, authentication replay/nonce state, rate limits and queued deliveries. Consumers update stream delivery state. | Mixed derived, transient and pending-work state. A flush can lose queued work and security/session state. It is not a general cache repair. |
| Source media | The operator supplies originals, in [media folders](#media-folders) or in the media volume. An installation mounts both read-only. Authorized media-file deletion can remove files only where the application has writable access. Scanners, ingestion and encoders read them. | Authoritative bytes. Catalog entries and converted output are not backups of originals. |
| Application `storage/` | Media services store uploaded or extracted images and generated image derivatives; web and background tasks use this storage. Its `podcasts` directory holds the files of the [libraries that Bånder keeps itself](../commands/app-library-create.md#libraries-that-bånder-keeps-itself). | Mixed stored assets and derived output. Preserve assets whose original upload or provider content may no longer be available. Do not discard the whole directory as a cache. |
| `CONVERT_STORAGE_PATH` | Worker-owned media execution produces video output and audio renditions; web reads delivery files. Quality learning and encoder-capability data also use this root. [Offline downloads](../media/offline-downloads.md#storage) keep the files they prepare in its `downloads` directory. Its `page-pictures` directory holds the pages of magazines that somebody opened, and `prepared-books` the books. | Mostly derived output, with learning/configuration observations worth retaining. Regeneration needs source media and working execution. A prepared download that is lost can be started again; files already on a device are not affected. A page is drawn and a book is prepared again when somebody opens it. |
| Application `var/transcode_state/` | A shared path required by the worker media topology. | File state does not grant execution authority. PostgreSQL runtime records govern ownership; copying these files cannot resume an old encoder. |
| Configuration, keys and deployment records | Operators keep the private preset configuration, which holds the provider credentials and the secrets they supply. The preset keeps its state directory, which holds the worker manifest, credentials and the secrets it generated, and writes the OAuth keys to the secrets volume. | Preserve privately with the versions and identities needed to interpret the data. Key rotation has separate effects described in [Security](../maintenance/security.md). |
| Worker private IPC volume | The admitted control and execution units exchange their private runtime communication here. | Live pair state. Keep it private to that pair; do not restore it as permission to start replacement execution. |
| Optional registry datastore and secrets | The separate registry writes registration/discovery state through rqlite; its deployment also has independent certificates and backup encryption keys. | Separate authoritative service data. Main PostgreSQL backups do not cover it; see [Registry](../administration/registry.md). |

Job monitor history and the `failed_messages` failure transport live in
PostgreSQL; pending asynchronous stream deliveries live in Redis. A job-monitor
row describes processing; it is not a replacement copy of every message waiting
in the stream. Keep the two apart when investigating missing work or planning a
recovery.

The outbox, scheduler and worker ownership tables are also operational data.
Restoring them can bring back old descriptions of work or ownership, and restored
records alone cannot establish which processes are still running. Recovery needs
the old deployment's state resolved before replacement work is admitted; see
[Background Work](../workers/background-work.md).

## Shared media paths

The deployment preset names each volume after the configuration's `name` and the
volume's role, unless the configuration's `volumes` object names it. The table
uses the name `baander` from [Install](installation.md); check the
configuration's `volumes` object when identifying your data.

| Volume | Application path | Purpose |
|---|---|---|
| `baander-postgres` | `/var/lib/postgresql` in `postgres` | Main database files |
| `baander-redis` | `/data` in `redis` | Redis's append-only file |
| `baander-media` | `/storage/media`, selected by `MEDIA_STORAGE_PATH`; read-only | Library files that were [copied in](#keep-a-copy-in-docker-instead); empty when every library reads a media folder |
| `baander-storage` | `/var/www/html/storage` | Application media assets and derivatives |
| `baander-conversions` | `/storage/conversions`, selected by `CONVERT_STORAGE_PATH` | Converted media, prepared downloads, pages of magazines and quality-learning state |
| `baander-transcode-state` | `/var/www/html/var/transcode_state` | Shared media file state |
| `baander-secrets` | `/var/www/html/config/secrets`, read-only in `web` | The access token secret, or the RSA key pair when `OAUTH_ACCESS_TOKEN_SIGNING` is `rsa` |

Web, scanners, catalog ingestion and encoders need consistent absolute paths.
Seeing a source file inside `web` does not prove that a worker can read it.
[Media folders](#media-folders) of the host are at `/media/<name>` in both. The
admitted worker topology uses them and shared named volumes, with source media
read-only. The preset also mounts source media read-only into web, so deleting
source files requires separately authorized writable access there. Derived storage
needs write permission for the image's runtime UID and GID.

The worker manifest calls writable media mounts `derived`. That admission role
sets access and topology; it does not mean that every file beneath the mount is
disposable. Application storage can hold the only retained copy of an upload,
and the conversion root also holds learned quality state.

The pages of magazines take at most 5 GiB. The server setting
[`reading.page_cache_gib`](../configuration/server-settings.md#settings-reference) changes
the limit, and beyond it the pages unread for longest go.
Books that somebody opened take at most another 5 GiB, which
[`reading.book_cache_gib`](../configuration/server-settings.md#settings-reference) changes.
[`app:reading:page-cache`](../commands/app-reading-page-cache.md) shows how much both take
and deletes them. The daily sweep of converted media neither counts nor deletes them.

The preset keeps Redis's append-only file on its own volume, `baander-redis`.
Redis data is not part of the PostgreSQL volume, and a database backup does not
hold queued deliveries. A plan to preserve the queue must account for the Redis
deployment actually in use; see [Backup and Recovery](../maintenance/backup-and-recovery.md).

## Media folders

An installation reads the folders you give it where they are, so your collection needs
no second copy. Every container mounts them read-only, together with any drive mounted
inside them, so Bånder cannot change, rename or delete a file there. Deleting a song with
its file is refused. This way of mounting needs Docker 25 and Linux 5.12 or newer.

Each folder has a name, which is also the slug of its library. A folder with the name
`music` is at `/media/music` in web and workers. The installer keeps the folders in
`.env`; a deployment preset names them under
[`mediaFolders`](../../../deploy/preset/README.md#media-folders):

```bash
BAANDER_MEDIA_FOLDERS='music=/srv/music:films=/mnt/films'
```

Network shares over SMB or NFS, drives formatted with exFAT or NTFS, and servers in LXC
guests have not been tried yet. [The record of the trial](installation.md#media-folders-in-place-2026-12-27)
says what has.

### Which folders it takes

- The containers read as the user with the number 1000, so the folder must be open to that
  user. On a computer with one user, that is usually you. Where SELinux protects the
  computer, the folder also needs the label `container_file_t`.
- It must hold something. An empty folder looks like a drive that is not mounted. If a
  folder is empty on purpose, put a file named `empty.txt` into it.
- It must be a folder for media. Bånder refuses system folders, a whole home, a hidden
  folder in one, `/tmp`, Docker's own data and the installation's directory. It also
  refuses a new folder that holds private keys or a socket, at its top or one level
  below. Name `/home/anna/Music`, not `/home/anna`.
- It may not lie inside another media folder. Its path may hold spaces and letters such
  as å and ü, but no comma, colon, double quotation mark or backslash.

The installer checks all of this before it changes anything, and prints what to do.
[A media folder is refused or missing](../operations/troubleshooting.md#a-media-folder-is-refused-or-missing)
explains the answers.

### Add or remove a folder

With the one-command installation, run the installer again with the new folder. It keeps
the folders and settings it has, and leaves the server running until the folder has
passed the check. Then it starts the server again, creates the library and scans it:

```bash
curl -fsSL https://baander.app/install.sh | bash -s -- --media /path/to/films --media-type movie
```

If you installed with `--dir`, give the same directory again. On the default version
`latest`, this start also fetches newer images when there are any.

To remove a folder, delete its entry from `BAANDER_MEDIA_FOLDERS` in `.env`, then run this
in the same directory:

```bash
docker compose up -d --wait
```

The library and its titles stay in the catalog until you delete the library. Add folders
with the installer rather than by hand in `.env`: Compose stops the server before anything
checks the folders, and the server stays down until a new one can be read.

With a deployment preset, change `mediaFolders` and run `deploy.sh start`. It refuses a new
folder that it cannot read before it stops the running server.

### When a folder is missing

A drive can be off, or a network share not mounted yet, when the server starts. Bånder
leaves out a folder that is missing, empty or closed to it and starts with the others.
The library of the missing folder keeps its titles, although they do not play. A scan of
it fails and says why.

- **One-command installation:** Bånder looks for the folder every 30 seconds and takes it
  in by itself. For that the server starts again, which interrupted playback for about a
  minute and a half in the trial of 27 December 2026.
- **Deployment preset:** run `deploy.sh start` again once the folder is back.

Containers that already run do not see a drive that is mounted after their start. When a
drive comes back while the server runs, start the server again: with
`docker compose down` and then `docker compose up -d --wait` in the installation's
directory, or with `deploy.sh start`.

### Keep a copy in Docker instead

`--copy-media` makes the installer copy the folders of that run into the `baander-media`
volume, at `/storage/media/<name>`, and leave the originals alone. The copy takes the size
of the folders once more on the disk that holds Docker's volumes. The two live apart after
that: a file you add to your own folder later does not reach the copy.

With a deployment preset, make the copy after the first start. A disposable container of
the application image copies the files and gives them to the image's runtime user;
`label=disable` lets this one container read the folder where SELinux protects the
computer:

```bash
docker run --rm --network none --user 0:0 --security-opt label=disable --entrypoint sh \
    --mount type=volume,src=baander-media,dst=/storage/media \
    --mount type=bind,src=/path/to/music,dst=/import,readonly \
    baander-app:local \
    -ec 'mkdir -p /storage/media/music && cp -R /import/. /storage/media/music/ && chown -R www-data:www-data /storage/media/music'
```

An installation from before media folders goes on playing from the copy it has. A library
cannot move to another folder, so `--media` for a library with a copy leaves it as it is.

## Before changing storage

Record the database and Redis endpoints, volume identities, mount targets,
source paths and deployed code/image versions. Keep secrets out of shared
reports. Include the web processes, console jobs and worker pair when identifying
writers; stopping web alone does not stop background writes.

A consistent restore must reconcile database state, queued work, files and
credentials; copying each live store on its own does not produce such a
checkpoint. Converted output may be regenerated while its inputs remain
available, but that does not guarantee that every pending task can be replayed
or that an old execution can be resumed.

Follow [Backup and Recovery](../maintenance/backup-and-recovery.md) before replacing a store,
and [Upgrading](../maintenance/upgrading.md) before changing its schema or deployed code.
Registry capture and restore have their own credentials, destinations and
qualification limits; keep those procedures separate from application recovery.
