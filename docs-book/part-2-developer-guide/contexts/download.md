# Download

The Download context is the home of offline downloads, in which a member takes a movie, an episode or a disc title onto a device as one plain media file. So far it holds the download settings and `DownloadEligibility`, which decides whether a member may download a video.

## Settings

`DownloadSettingDefinitions` defines the download settings in the settings group `Downloads`. A super admin edits the user settings through `PUT /api/admin/users/{publicId}/settings/{key}` and `app:user:setting`; members cannot change them for themselves.

| Key | Scope | Default | Read by |
|-----|-------|---------|---------|
| `download.allowed` | User | `true` | `DownloadEligibility::refusal()` (`downloads_disabled`) |
| `download.max_quality` | User | `unlimited`; the other values are the ladder's tier names, from `RequestedQuality::TIERS` | Not read yet |
| `download.max_active` | User | `0`, which sets no limit; at least 0 | Not read yet |
| `download.slots` | System | `1`; at least 0 | Not read yet |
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

## Cross-Context Dependencies

| Direction | Context | Relationship |
|-----------|---------|-------------|
| Depends on | Auth | `DownloadEligibility` reads whether the account is enabled through `CurrentUserAuthorityReader` and whether it is a guest account through `GuestAccountsInterface` |
| Depends on | Media | `DownloadEligibility` checks the member's own access to the video through `PlaybackMediaAccessInterface` |
| Depends on | UserPreference | `DownloadEligibility` reads `download.allowed` through `UserSettingsContractInterface` |
| Depends on | Transcode | `DownloadSettingDefinitions` takes the ladder's tier names for `download.max_quality` from `RequestedQuality::TIERS` |
| Depends on | Shared | `DownloadSettingDefinitions` implements `SettingDefinitionProviderInterface` |

`deptrac.yaml` also lets Download Application use Session's `DeviceOwnershipInterface`, and it gives `DownloadWorkSourceInterface`, the contract through which the media worker will take download work, a layer of its own.
