import type { PlaybackRecovery } from '../stores/player-types'

/** What a player says in place of the time while it is interrupted. */
export const RECOVERY_TEXT: Record<Exclude<PlaybackRecovery, 'none'>, string> = {
  reconnecting: 'Reconnecting…',
  'tap-to-resume': 'Tap to resume',
}
