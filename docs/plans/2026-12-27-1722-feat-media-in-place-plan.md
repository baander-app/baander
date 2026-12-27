---
title: Media in Place - Plan
type: feat
date: 2026-12-27
topic: media-in-place
artifact_contract: ce-unified-plan/v1
artifact_readiness: implementation-ready
product_contract_source: ce-plan-bootstrap
execution: code
---

# Media in Place - Plan

## Goal Capsule

- **Objective:** An installation plays from the folder where a person keeps their collection, read-only, without a second copy.
- **Authority:** AGENTS.md; `.agents/rules/architecture-rules.md`; the Key Decisions below.
- **Execution:** code, on a short-lived branch, in units that can land one by one. It starts after the website work has landed.
- **Stop conditions:** a step that would write to a media folder, need root on the owner's computer, or touch the persistent instance.

---

## Product Contract

### Summary

The one-command installer and the deployment preset get folders of the host as read-only sources. The copy into the media volume stays as an option.

### Problem Frame

`install.sh --media DIR` copies the folder into the volume `<name>-media`, because the production worker policy admits named volumes only. A collection therefore needs its size twice, and a new file must be copied again before it can be scanned. No commit or document names a threat that the rule answers. Development previews mount a host folder read-only through the same worker recipe.

A folder in place brings a risk that a copy does not have: a drive that is not mounted looks like an empty folder. A scan would then mark every title as unavailable.

### Key Decisions

- (session-settled: user-directed; "yes" to building it right after the website, 2026-12-27) An installation reads an existing folder where it is, read-only. Copying stays as an option.
- (session-settled: user-directed) It lands separately from the website, with tests of its own.
- (agent decision) An installation that has a copy keeps it. Moving a library to another folder is separate work, because a library's path cannot be changed and play history would not follow.
- (agent decision) Bånder never changes a folder's owner, modes, ACL or SELinux label. It prints the command.

### Requirements

- R1. `install.sh --media DIR` uses the folder in place, read-only, and may be given several times, each with a type, a name and a slug. `--copy-media` copies as today.
- R2. A run without `--media` keeps the folders of earlier runs, and every later run keeps each saved value that neither an option nor the environment gives: name, port, origin, size, version and hardware settings. A folder's name is its library's slug: two folders with one slug, and a saved name with another path, are refused with nothing changed. A slug whose library lies in the media volume stays as it is, and its folder is not saved. Every refusal at a start names the entry to remove when a folder is gone for good.
- R3. The preset's configuration accepts folders by name, and mounts each at `/media/<name>` in web and workers. The media volume stays at `/storage/media`.
- R4. A folder is refused with a reason when it is a system directory, a whole home, a hidden folder of a home, a place that holds sockets or secrets, Docker's data root, the installation's own directory, or overlaps another folder. Names with spaces and letters such as ü or å work.
- R5. Before a running server is stopped, a new folder that the application cannot read, or that is empty, is refused with what to do. A saved folder in that state is left out: the server starts with the others, names the folder, and takes it in once it is back. The message gives the missing right, the SELinux command, the drive to mount, or a file such as `empty.txt` to put into a folder that is empty on purpose. A folder that holds any entry counts as present. A hand edit of `.env` followed by `docker compose up -d` stops the server first, and the pages say so.
- R6. No container can write to the folder, also not to a drive mounted inside it, and the check of the running container proves it.
- R7. A scan marks a known title unavailable only when its path is confirmed absent and the closest existing folder above it, within the library, was listed without an error and holds at least one entry. Otherwise the title keeps its state and the scan names the folder; when that folder is the root, the scan fails. A root that shows none of the titles known as available counts as empty, unless it holds `empty.txt`, because a mount point without its drive often holds a leftover file. The import after a scan and disc backups follow the same rule.
- R11. What the server hashes, reads or sends from a library is the file it checked: it opens the file first and judges the open descriptor, so a file swapped for a link brings nothing out and a FIFO holds no worker.
- R8. Existing installations and configurations behave as before.
- R9. The installer no longer offers types that cannot be scanned.
- R10. The website, the migration guides, and the storage, installation, worker and security pages say what is true after the change.

### Acceptance Examples

- AE1. A person runs the installer with `--media "/srv/Müsik & Film"`: the music plays, no second copy exists, and the folder's files, owners, modes and times are unchanged.
- AE2. A drive is not mounted when the computer starts: Bånder says which folder is empty, starts with the other folders, keeps every title of the missing one, and takes the folder in by itself once the drive is there (one-command installation; with the preset the operator runs `deploy.sh start`).
- AE3. A drive disappears while the server runs, and a scan starts: the scan fails with the reason, and every title is still in the catalog. The same holds for a drive mounted below the library's folder.
- AE4. `--media /home/martin` is refused, with the advice to name the folder with the music.
- AE5. Somebody replaces a song by a link to a key file of the server while it is requested: the answer never holds a byte of the key.

### Scope Boundaries

- Out: moving an existing library to another path, faster scans over a network, following a drive that is mounted after the start, writing NFO or lyrics files beside media, Windows and macOS hosts.
- Deletion of files stays refused on a read-only mount, as today.

---

## Planning Contract

### Key Technical Decisions

- KTD1. **The scan guards the catalog before folders come in place.** `DirectoryScannerPortInterface` returns the files and the folders that could not be judged: missing, unreadable, empty, or with an entry whose status cannot be read. The scanners reconcile only what R7 confirms. Deletion has a guard of its own already (`LibraryRootUnavailableException`).
- KTD2. **One path rule in `packages/baander-core` judges a new configuration, once, before the stop.** It admits UTF-8 names and refuses control characters, `,`, `:`, a double quotation mark, a backslash and dot segments; `/`, `/home`, `/var/home`, a direct child of either and its hidden folders, `/root`, `/boot`, `/etc`, `/dev`, `/proc`, `/sys`, `/usr`, `/bin`, `/sbin`, `/lib*`, `/tmp`, `/operator`, `/var` except `/var/home/<user>/…` and `/var/mnt/…`, and `/run` except `/run/media/<user>/<drive>`. Saved configurations, the recipe and retirement check only that a path is canonical, valid and retirable, so that a list which grows never blocks a stop or a removal.
- KTD3. **The policy `production` admits read-only `source` binds.** The manifest version and the fields of the fingerprint stay, because removal runs a new operator on an old manifest. `Lifecycle::sourceMountArguments` drops its `is_dir` and `realpath` test for `production` only: that process runs in a container which does not see the host. Containment also checks that the read-only rule is recursive. Web's bind has `read_only`, `create_host_path: false`, `rprivate` and `recursive: readonly`, and the start fails when an inspection of the running web container shows less.
- KTD4. **One probe script in the application image, with two callers.** It runs as the image's normal user, without network and capabilities, with the default SELinux label, the final mount and a time limit. It refuses a folder that it cannot list or that is empty; a mount whose source in `/proc/self/mountinfo` is itself a refused place or lies in a hidden folder (another name alone is no reason: bind mounts, subfolders of a share and Btrfs subvolumes have one); and a new folder that holds, at its top or one level down, a socket, `.ssh`, `.gnupg`, `etc/passwd` or Docker's `overlay2` and `volumes`. Docker's data root, the state directory and the installation directory come to it as arguments. `install.sh` runs it before it writes the Compose file or `.env`; `Preset::start` runs it before `stop`. For a saved folder the search for keys and sockets warns. A saved folder that is refused is left out of the start, because the scan guard keeps its titles; the refusals that protect the host stay refusals. `Controller::serve` probes the folders left out every 30 seconds in the same process, without pulling, and starts once more when one passes, because a drive mounted later stays invisible to a running container.
- KTD5. **Folders persist in `.env` as `BAANDER_MEDIA_FOLDERS='music=/srv/music:films=/mnt/nas/films'`.** The turnkey configuration turns it into the preset's `mediaFolders`. Options after a `--media` apply to it, and options before the first apply to the first.
- KTD6. **One helper opens library files.** It opens without blocking, requires a regular file, and finds the real place of the open descriptor, which must lie inside the library's real root. Hashing, reading and sending use that descriptor. The old order, judge the name and open it later, was harmless while only the operator could write into a library; a shared folder ends that.

Rejected: a local volume with `o=bind`, which hides the host path and is refused by containment; reusing `local-development`, which checks no source; a new manifest version; mounting folders into the controller, whose Compose file is static; replacing the media volume, which breaks existing libraries; relabelling by the installer or `label=disable`; `rslave`, which containment refuses.

Residual risk: somebody who can replace a parent directory between the probe and the creation of the containers can redirect the mount, limited to what the UID 1000 may read. A hard NFS mount whose server is dead can block the probe; the refusal must then still name the folder.

### Assumptions

- The image's user has the UID 1000. On a computer with one user that is the owner, so private folders work; elsewhere the installer explains which right is missing.
- A drive mounted after the container started stays invisible until the next start. The pages say so.

### Sequencing

U1 and U2 can run in parallel. U3 follows U2. U4 follows U1 and U3, so no folder comes in place before the scan guards the catalog. U5 follows U4. U6 is the trial of a real installation, and U7 closes with the documents.

---

## Implementation Units

### U1. A scan never empties a catalog

- **Requirements:** R7.
- **Files:** `src/Library/Infrastructure/Scanner/DirectoryScanner.php`, `src/Library/Application/{MusicScanner,MovieScanner,TvScanner,LibraryProvisioner}.php`, `src/Library/Application/Port/DirectoryScannerPortInterface.php`, `src/Library/Infrastructure/Doctrine/Repository/DiscBackupObservation.php`, `src/Library/Infrastructure/Filesystem/LibraryMediaFiles.php`, `src/Catalog/Application/CommandHandler/FilesDiscoveredHandler.php`, and their tests.
- **Test Scenarios:** root missing, unreadable, empty, each with and without known files; an empty mount point below the root; a folder with read but no search permission; an entry whose status fails; `lost+found`; an emptied folder with `empty.txt`, at the root and below; a library of disc backups; a file that vanishes between scan and import; a new library.
- **Verification:** the focused unit and functional tests, PHPStan, Deptrac.

### U8. Library files are opened once

- **Requirements:** R11, R7; KTD6.
- **Files:** `src/Library/Infrastructure/Filesystem/**`, `packages/swoole-bundle/src/Bridge/Symfony/HttpFoundation/**`, the controllers and services that send or read library files, both scanners, `FilesDiscoveredHandler.php`, `MovieFileIngest.php`, with tests.
- **Test Scenarios:** the file is swapped for a link between check and use, for each place that returns bytes; a FIFO in place of a song; ranges, HEAD, conditional requests, an aborted client and a very large file as before; a title whose import was given up on is scanned again.

### U2. The path rule

- **Requirements:** R4; KTD2.
- **Files:** a new class and test in `packages/baander-core`.
- **Test Scenarios:** every refused place with its reason; spaces, umlauts and each refused character; overlap in both directions; the allowed places below `/run`, `/var/home` and `/var/mnt`; every admitted path yields retirement mounts.

### U3. Workers admit a folder of the host

- **Requirements:** R3, R6; KTD3.
- **Dependencies:** U2.
- **Files:** `src/Shared/Infrastructure/Worker/{DeploymentContainerRecipe,DeploymentOperatorManifest,DockerWorkerContainment}.php`, `packages/baander-deployment/src/Workers/{Configuration,Lifecycle}.php`, the development double and the anchored exceptions, with tests.
- **Test Scenarios:** admitted, refused by the rule, writable, wrong propagation, lost recursion, an old manifest that is retired, a saved folder that the rule refuses today is still stopped and removed, identity unchanged without folders.

### U4. The preset and the turnkey configuration

- **Requirements:** R3, R5, R8; KTD4, KTD5.
- **Dependencies:** U1, U3.
- **Files:** `packages/baander-deployment/src/Presets/{Configuration,Renderer}.php`, `src/Preset.php`, `src/Turnkey/{ConfigurationFile,Controller}.php`, `deploy/compose/docker-compose.yml`, the probe script in the application image, with tests.
- **Test Scenarios:** the probe runs before the stop; folders change between starts; a configuration without folders renders byte for byte as before; an unreadable or empty new folder leaves the running server alone; a saved one is left out, its titles stay, and the controller takes it in when it is back; web's mount is writable or not recursive; each refusal of the probe.

### U5. The installer

- **Requirements:** R1, R2, R5, R9.
- **Dependencies:** U4.
- **Files:** `deploy/compose/install.sh`, `packages/baander-deployment/tests/TurnkeyInstallScriptTest.php`.
- **Test Scenarios:** several folders with types and names in both orders; quoting; a rerun that keeps and one that adds a folder; one slug twice; a saved name with another path; `--copy-media`; an existing library in the volume; an image without the probe script; a refused folder leaves `.env`, the Compose file and the running controller unchanged.

### U6. A real installation on this computer

- **Requirements:** AE1 to AE4.
- **Dependencies:** U5.
- **Approach:** local images, a disposable name and port, folders made for the trial. Steps that need root, such as mounting a drive, wait for the owner. Checksums, owners, modes and times are compared before and after.

### U7. Documents, website, close

- **Requirements:** R10.
- **Dependencies:** U6.
- **Files:** `docs-book/part-1-operator-guide/**` (getting started, workers, maintenance, media, troubleshooting), `docs-book/part-2-developer-guide/{architecture/application-threat-model,getting-started/compose-stack}.md`, `deploy/preset/README.md`, `ui/site/templates/{home,invitation}.php`, `ui/site/features/{index,libraries,movies}.php`, `ROADMAP.md`; this plan is removed.

---

## Verification Contract

| Gate | Command or evidence | Applies to |
|---|---|---|
| Deployment tooling | PHPUnit with `phpunit-tooling.xml.dist`, PHPStan with `phpstan-tooling.neon` | U2 to U5 |
| Application | focused unit and functional tests, `make phpstan`, Deptrac, then one complete backend run | U1, U3 |
| Real containers | the worker containment integration tests on the host | U3, U4 |
| Trial | U6 with its record in the commit message | U6 |
| Security review | an independent review of U2 to U5 for escapes from the folder | before landing |

## Definition of Done

- Each requirement has a test or a recorded trial.
- An installation without folders renders and starts as before.
- The website and the manuals no longer say that Bånder works on a copy.
