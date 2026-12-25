import { firstKeyMatches, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

/**
 * Party tables are excluded from live capture, so a party read refreshes only on demand, and the
 * party socket keeps the followed party current. The list of the account's own parties,
 * `/api/party/sessions/`, is the session feature's. Two reads are sampled instead, because no socket
 * tells of their changes: a room's link preview, for a party that starts in the room, and the
 * host's list of invitations, for an invitee who declines.
 */
export const partyLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    family: 'sessions',
    refreshPolicy: 'demand',
    matches: key => firstKeyMatches(
      key,
      /^\/api\/party\/(?:people|time|sessions\/[^/]+(?:\/(?:preview|recap|members\/|requests\/))?|rooms(?:\/[^/]+\/(?:members|recaps))?)$/,
    ),
  },
  {
    family: 'sessions',
    refreshPolicy: 'sampled',
    sampleIntervalMs: 5000,
    matches: key => firstKeyMatches(
      key,
      /^\/api\/party\/(?:rooms\/[^/]+\/preview|sessions\/[^/]+\/invitations\/)$/,
    ),
  },
]
