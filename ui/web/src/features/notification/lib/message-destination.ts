import { partyRoute, PARTY_INVITATIONS_ROUTE } from '@/features/party/party-route'
import { episodeRoute, showRoute } from '@/features/podcasts/lib/podcast-routes'
import type { NotificationItem } from '../api/notification-api'

type MessageSubject = Pick<NotificationItem, 'eventType' | 'party' | 'podcast'>

/**
 * The page that a message goes on to, or null when its own page is the last one. It is never a page of the
 * administration: that lies outside the shell with the player, and the way there ends the music.
 */
export function messageDestination({ eventType, party, podcast }: MessageSubject): string | null {
  if (party !== null) return partyRoute(party)
  if (podcast) return podcast.episode === null ? showRoute(podcast.show) : episodeRoute(podcast.episode)

  // A message about a party that names none opens the invitations, where each has Join.
  return eventType.startsWith('party.') ? PARTY_INVITATIONS_ROUTE : null
}

/** The start of an event, and the page on which an administrator sees what it is about. */
const ADMINISTRATION: readonly (readonly [event: string, page: string])[] = [
  ['library.', '/admin/library'],
  ['transcode.', '/admin/media?tab=transcode'],
  ['admin.user_registered', '/admin/security?tab=users'],
  ['admin.health_degraded', '/admin?tab=diagnostics'],
]

/**
 * The page of the administration about a message, for a link, or null without one. Events about the member's own
 * account, such as `user.password_changed` or `token.revoked`, have none, whoever the member is.
 */
export function administrationPage({ eventType }: Pick<NotificationItem, 'eventType'>): string | null {
  return ADMINISTRATION.find(([event]) => eventType.startsWith(event))?.[1] ?? null
}
