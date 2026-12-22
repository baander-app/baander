# Download

The Download context is the home of offline downloads, in which a member takes a movie, an episode or a disc title onto a device as one plain media file. So far it holds the download settings and two services: `DownloadEligibility` decides whether a member may download a video, and `DownloadChoices` lists the choices a download of a video to a device offers. It also stores downloads, size estimates and presets, each in its own table behind a repository.

## Settings

`DownloadSettingDefinitions` defines the download settings in the settings group `Downloads`. A super admin edits the user settings through `PUT /api/admin/users/{publicId}/settings/{key}` and `app:user:setting`; members cannot change them for themselves.

| Key | Scope | Default | Read by |
|-----|-------|---------|---------|
| `download.allowed` | User | `true` | `DownloadEligibility::refusal()` (`downloads_disabled`) |
| `download.max_quality` | User | `unlimited`; the other values are the ladder's tier names, from `RequestedQuality::TIERS` | `DownloadChoices` (`user_cap`) |
| `download.max_active` | User | `0`, which sets no limit; at least 0 | Not read yet |
| `download.slots` | System | `1`; at least 0 | `DownloadChoices`; at 0 it offers only the Original (`no_download_slots`) |
| `download.storage_limit_gb` | System | `100`; at least 1 | Not read yet |
| `download.grace_hours` | System | `24`; at least 1 | Not read yet |
| `download.unfetched_days` | System | `30`; at least 1 | Not read yet |

A setting that nothing reads yet is defined with `enforced: false`, and the admin page and the settings commands mark it as not yet enforced.

## Eligibility

`DownloadEligibility::refusal(member, video)` answers `null` when the member may download the video, and otherwise a `DownloadRefusal`: a stable code that a caller can pass on to explain the refusal. The service checks four conditions in this order and names the first one that fails:

| Refusal | Required condition |
|---------|----------------------|
| `account_disabled` | The account exists and is enabled, read through Auth's `CurrentUserAuthorityReader` |
| `guest_account` | The account is not a guest account (`GuestAccountsInterface::isGuest()`); a guest never downloads, whatever its libraries or settings |
| `downloads_disabled` | The member's `download.allowed` setting is true |
| `media_unavailable` | `PlaybackMediaAccessInterface::assertVideoAccess()` passes without a party |

Every input is read afresh, so a change applies from the next question, as with `HostingEligibility` for parties.

The access check names no party, so a party's playback grant never admits a download; a party member whose own libraries hold the video may download it. The check runs the scoped visibility query that playback runs, which counts a disc title only while the latest scan observed its backup. A title whose backup went missing is therefore refused, as Transcode's `AuthorizedPlayback` refuses it for playback.

An administrator's scope is every library, unless the request authenticates them through a token delegated to another client (`LibraryReadScopeProvider::forUser()`). With that scope the check admits every video, disc titles whose backup is missing included, as `AuthorizedPlayback` admits them for playback.

## Choices

`POST /api/downloads/choices` takes a video and a `DownloadDeviceCapabilities` object that describes the device: the fields Media's `DeliveryDestination` reads, the codecs the device decodes at 10 bits and with the PQ and HLG transfer functions, the Dolby Vision profiles it decodes, whether its display shows HDR, and its screen class. A token delegated to another client needs the `library` scope. A guest or disabled account is refused with `403`, and `error.details.reason` carries the refusal's code. A video that the member's own libraries do not hold answers `404`. A member whose `download.allowed` is false still gets the answer, with every option refused as `downloads_disabled`.

`DownloadChoices` gathers the facts, and `DownloadChoiceRules` decides from them alone. The answer lists the options: the Original, the source's own size and every ladder tier, and each of H.264, HEVC, AV1 and VVC with its rate modes and its HDR option. Every option other than the Original is a converted option. An unavailable option carries a `DownloadChoiceReason`:

| Reason | Options it refuses |
|--------|-------|
| `downloads_disabled` | Every option, while the member's `download.allowed` is false |
| `no_download_slots` | Every converted option, while `download.slots` is 0; the Original stays offered |
| `dolby_vision_profile` | Every converted option of a Dolby Vision profile 5 source, and its Original on a device that does not decode profile 5 |
| `disc_title` | The Original of a disc title, which is only converted |
| `above_source` | A tier that does not fit inside the source's frame, and the HDR option of an SDR source |
| `device_cannot_decode` | A codec the device does not decode; a frame larger than the device's maximum size; an HDR option unless the device decodes the codec at 10 bits with the source's transfer function and its display shows HDR; an Original that Media's compatibility check refuses |
| `server_cannot_encode` | A codec, bit depth or rate mode that no download encoder the media workers qualified covers; H.264 is never HDR |
| `user_cap` | A tier above the member's `download.max_quality`; the source's size and the Original count as the reference tier of the source's frame |
| `quality_policy` | A tier the quality policy does not qualify |

VVC is Main 10: a VVC download is 10 bits in SDR as well as HDR, so `DownloadEncoder::outputBitDepth()` forces its bit depth to 10 and the device must list `vvc` in both `videoCodecs` and `tenBitVideoCodecs` for the SDR option; its HDR option also needs the matching PQ or HLG transfer list and an HDR display. `libvvenc` qualifies and encodes with the `qp` quality control and `vbr` bitrate and size controls, using `vvc1` as the sample entry tag. A device's `videoCodecs` and `tenBitVideoCodecs` are both checked at the output bit depth.

The answer also lists the tracks, which carry what a converted download does with them instead of a reason. An audio track is copied when MP4 carries its codec, the device declares that codec, and the device's channel limit, if it sets one, covers the track; any other audio track is converted. A text subtitle track is carried as a soft track. An image subtitle track is only burned in, and its `reason` is `image_subtitle`.

Media's `OriginalPlayabilityInterface` judges the Original with the compatibility check delivery uses for the original file: the container, the video and the default audio track. The library probe records no Dolby Vision configuration, and the web server runs no media process, so `DownloadChoices` passes the profile as unknown and the profile 5 rule does not yet apply to a real source.

## Persistence

Three tables hold the context's rows. Each row belongs to one member, and deleting the member deletes it.

| Table | Aggregate | Repository | Keys beyond the member |
|-------|-----------|------------|------------------------|
| `offline_downloads` | `OfflineDownload` | `OfflineDownloadRepository` | The device, by `(device_public_id, user_id)`, so the device must be the member's own; forgetting the device deletes its downloads. The source video, set to null when the video is deleted, so a prepared file stays for its owner. One download per member and `request_id`. |
| `download_estimates` | `DownloadEstimate` | `DownloadEstimateRepository` | One estimate per member and `cache_key`. |
| `download_presets` | `DownloadPreset` | `DownloadPresetRepository` | The device, as for a download. A name is unique on its device, and a device has one default preset at most. |

`DownloadForeignKeys` declares the foreign keys into Auth's, Session's and Catalog's tables for schema comparison. A `ForeignKeyDeclaration` describes a single-column key, so `DownloadForeignKeys` adds the two composite device keys in its own `postGenerateSchema` listener.

A download's `state` is one of `queued`, `preparing`, `paused`, `ready`, `fetched`, `expired`, `failed`, `cancelled` and `released`. Its `reason` column holds the code of a queued, paused, failed or cancelled download. The repositories read rows as plain arrays, insert through the unit of work and detach the entity, and make every later change with one DQL update whose predicate is its guard. Those updates take `updated_at` and a lease's expiry from the database clock.

A work child prepares a download under a lease: a holder name, an expiry and the download's `generation`. `claim()` takes a queued or paused download, or a preparing one whose lease has lapsed, and raises its `generation` by one. `renew()` and `recordProgress()` change the row only while it is preparing under the holder's generation, so a holder whose download was claimed again writes nothing. `save()` writes the state, stage and reason only while the row still has the generation the aggregate was read at.

## Account Departure

`DownloadAccountDeparture` takes part in a member's deletion and disable as an `AccountDepartureParticipantInterface`. It runs after Auth has locked the user's row `FOR NO KEY UPDATE`. It locks the member's downloads, then their estimates, `FOR UPDATE` in ID order. On a disable it cancels the downloads and estimates still in work with the reason `account_departed`, and releases ready and fetched downloads. On a deletion it writes nothing and leaves the rows to the foreign key cascade.

The locks come before the `DELETE` of the user row, because the cascade deletes that row before the rows that refer to it. A writer can hold a download row and then need `FOR KEY SHARE` on the user's row in two ways: it inserts a row that refers to the member, or it updates the download row a second time in its transaction, and PostgreSQL checks the foreign keys of a row that its own transaction changed even when the key columns stay the same. Without the early locks, the deletion would wait on the writer's download row while the writer waited on the deleted user row: a deadlock. With them, the deletion waits for the writer while it holds the user's row only `FOR NO KEY UPDATE`, which `FOR KEY SHARE` does not conflict with. A writer that holds both a download and an estimate locks the download first. Presets have no work writer, so the cascade deletes them without locks of their own. `DownloadAccountDeletionLockTest` runs a deletion and a work child in both orders.

Forgetting a device cascades into its downloads with no early locks. A writer that updates a download row a second time in one transaction takes `FOR KEY SHARE` on the device row, which the device's `DELETE` holds while its cascade waits on the download row. Download writers therefore update a download row at most once per transaction.

## Live Updates

The `downloads` family captures the member-scoped rows of `offline_downloads` on `state`, `stage`, `reason`, `progress_percent` and `file_bytes`, and of `download_estimates` on `state`, `reason` and `progress_percent`. A lease renewal or another excluded column writes no hint, and the desktop downloads view refreshes from the family. `download_presets` stays excluded: only the member's own requests change it, and the download dialog reads the presets when it opens.

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Auth | `DownloadEligibility` reads whether the account is enabled through `CurrentUserAuthorityReader` and whether it is a guest account through `GuestAccountsInterface` |
| Depends on | Media | `DownloadEligibility` checks the member's own access to the video through `PlaybackMediaAccessInterface`; `DownloadChoices` reads the member's library scope through `MediaReadScopeProviderInterface` and judges the Original through `OriginalPlayabilityInterface` |
| Depends on | Catalog | `DownloadChoices` reads the stored probe through `VideoPortInterface::getSourceMetadata()` and the subtitle tracks through `VideoSubtitleInventoryPort` |
| Depends on | QoL | `DownloadChoices` reads the qualified tiers through `AllowedQualityTiersPortInterface` |
| Depends on | UserPreference | `DownloadEligibility` reads `download.allowed` and `DownloadChoices` reads `download.max_quality`, both through `UserSettingsContractInterface` |
| Depends on | Transcode | `DownloadSettingDefinitions` takes the ladder's tier names for `download.max_quality` from `RequestedQuality::TIERS`; `DownloadChoices` reads the media workers' download encoders through `OfflineEncodeInterface` |
| Depends on | Shared | `DownloadSettingDefinitions` implements `SettingDefinitionProviderInterface`; `DownloadChoices` reads `download.slots` through `SystemSettingsPortInterface`; `DownloadAccountDeparture` implements `AccountDepartureParticipantInterface`, which Auth's delete and disable handlers call |
| References | Auth, Session, Catalog | Foreign keys from the download tables to `users`, `devices` and `videos` |

`deptrac.yaml` also lets Download Application use Session's `DeviceOwnershipInterface`, and it gives `DownloadWorkSourceInterface`, the contract through which the media worker will take download work, a layer of its own.
