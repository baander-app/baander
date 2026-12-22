export type DownloadReasonCode =
  | 'above_source'
  | 'server_cannot_encode'
  | 'device_cannot_decode'
  | 'quality_policy'
  | 'user_cap'
  | 'disc_title'
  | 'dolby_vision_profile'
  | 'downloads_disabled'
  | 'no_download_slots'
  | 'image_subtitle'
  | 'slot'
  | 'storage'
  | 'live_playback'
  | 'estimate'
  | 'source_unavailable'
  | 'source_changed'
  | 'encoder_unavailable'
  | 'server_storage_full'
  | 'encode_failed'
  | 'run_time_exceeded'
  | 'target_exceeded'
  | 'member'
  | 'permission_revoked'
  | 'access_revoked'
  | 'account_departed'
  | 'admin'
  | 'active_limit'
  | 'name_taken'
  | string

const CODEC_NAMES: Record<string, string> = {
  h264: 'H.264',
  hevc: 'HEVC',
  av1: 'AV1',
  vvc: 'VVC',
}

export function codecLabel(codec: string): string {
  return CODEC_NAMES[codec] ?? codec.toUpperCase()
}

export function choiceReasonText(reason: DownloadReasonCode | null | undefined, codec?: string): string {
  if (!reason) return ''
  if (reason === 'device_cannot_decode') {
    if (codec) return `this device cannot play ${codecLabel(codec)}`
    return 'this device cannot play this choice'
  }
  switch (reason) {
    case 'above_source':
      return 'This option is larger than the source'
    case 'server_cannot_encode':
      return 'This server cannot encode this choice'
    case 'quality_policy':
      return 'The quality policy does not allow this choice'
    case 'user_cap':
      return 'Your download quality limit does not allow this choice'
    case 'disc_title':
      return 'Disc titles are always converted'
    case 'dolby_vision_profile':
      return 'This Dolby Vision title cannot be converted on this server'
    case 'downloads_disabled':
      return 'Downloads are turned off for your account'
    case 'no_download_slots':
      return 'This server does not prepare downloads'
    case 'image_subtitle':
      return 'Image subtitles can only be burned in'
    case 'active_limit':
      return 'You already have as many active downloads as your limit allows'
    case 'name_taken':
      return 'A preset with that name already exists'
    default:
      return reason.replaceAll('_', ' ')
  }
}

export function serverReasonText(reason: DownloadReasonCode | null | undefined): string {
  if (!reason) return ''
  switch (reason) {
    case 'slot':
      return 'Waiting for a slot'
    case 'storage':
      return 'Waiting for storage'
    case 'live_playback':
      return 'Paused for live playback'
    case 'estimate':
      return 'Paused for an estimate'
    case 'source_unavailable':
      return 'Source unavailable'
    case 'source_changed':
      return 'Source changed'
    case 'encoder_unavailable':
      return 'Encoder unavailable'
    case 'server_storage_full':
      return 'Download storage full'
    case 'encode_failed':
      return 'Encoding failed'
    case 'run_time_exceeded':
      return 'Encoding took too long'
    case 'target_exceeded':
      return 'The file exceeded its target size'
    case 'member':
      return 'Cancelled by member'
    case 'permission_revoked':
      return 'Download permission was revoked'
    case 'access_revoked':
      return 'Library access was revoked'
    case 'account_departed':
      return 'Account was removed'
    case 'admin':
      return 'Cancelled by an administrator'
    case 'active_limit':
      return 'You already have as many active downloads as your limit allows'
    default:
      return choiceReasonText(reason)
  }
}

export function stageLabel(stage: string | null | undefined): string {
  switch (stage) {
    case 'sampling':
      return 'Measuring quality'
    case 'audio':
      return 'Encoding audio'
    case 'video':
      return 'Encoding video'
    case 'finishing':
      return 'Finishing the file'
    case 'checksum':
      return 'Verifying the file'
    default:
      return 'Preparing'
  }
}

export function pauseReasonText(reason: 'user' | 'low_space' | 'interrupted' | null): string {
  switch (reason) {
    case 'low_space':
      return 'Paused because the download folder is low on space'
    case 'interrupted':
      return 'Paused after an interruption'
    case 'user':
      return 'Paused'
    default:
      return 'Paused'
  }
}

export function transferFailureText(failure: string | null): string {
  switch (failure) {
    case 'checksum_mismatch':
      return 'Checksum mismatch'
    case 'http_error':
      return 'The server refused the transfer'
    case 'network_error':
      return 'The transfer was interrupted'
    default:
      return failure ?? 'The transfer failed'
  }
}

/** Format bytes per second as a compact bitrate for the rate selector. */
export function formatBitrate(bitsPerSecond: number): string {
  if (!Number.isFinite(bitsPerSecond) || bitsPerSecond <= 0) return '0 Mbps'
  if (bitsPerSecond >= 1_000_000) return `${(bitsPerSecond / 1_000_000).toFixed(1)} Mbps`
  return `${Math.round(bitsPerSecond / 1000)} kbps`
}
