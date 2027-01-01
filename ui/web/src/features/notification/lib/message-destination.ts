import { partyRoute, PARTY_INVITATIONS_ROUTE } from '@/features/party/party-route'
import { episodeRoute, showRoute } from '@/features/podcasts/lib/podcast-routes'
import type { NotificationItem } from '../api/notification-api'

/** What a message is about, by the start of its event, for the subjects that only the administration has a page for. */
const ADMINISTRATION: readonly (readonly [event: string, page: string])[] = [
  ['security.', '/admin/security?tab=users'],
  ['background_jobs.', '/admin?tab=jobs'],
  ['library.', '/admin/library'],
  ['user.', '/admin'],
  ['admin_operations.', '/admin'],
]

type MessageSubject = Pick<NotificationItem, 'eventType' | 'party' | 'podcast'>

/** The page that a message leads to, or null when its subject has none that this member can open. */
export function messageDestination({ eventType, party, podcast }: MessageSubject, isAdmin: boolean): string | null {
  if (party !== null) return partyRoute(party)
  if (podcast) return podcast.episode === null ? showRoute(podcast.show) : episodeRoute(podcast.episode)
  // A message about a party that names none opens the invitations, where each has Join.
  if (eventType.startsWith('party.')) return PARTY_INVITATIONS_ROUTE
  if (!isAdmin) return null

  return ADMINISTRATION.find(([event]) => eventType.startsWith(event))?.[1] ?? null
}
