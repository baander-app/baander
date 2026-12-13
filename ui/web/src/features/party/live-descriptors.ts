import { firstKeyMatches, type LiveQueryDescriptor } from '@/shared/live/descriptor-types'

/**
 * Party tables are excluded from live capture, so a party read refreshes only on demand, and the
 * party socket keeps the followed party current. The list of the account's own parties,
 * `/api/party/sessions/`, is the session feature's. A room's link preview is sampled instead: no
 * socket tells a user outside the room's party that a party started in it.
 */
export const partyLiveDescriptors: readonly LiveQueryDescriptor[] = [
  {
    family: 'sessions',
    refreshPolicy: 'demand',
    matches: key => firstKeyMatches(
      key,
      /^\/api\/party\/(?:people|time|sessions\/[^/]+(?:\/(?:preview|recap|members\/|requests\/|invitations\/))?|rooms(?:\/[^/]+\/(?:members|recaps))?)$/,
    ),
  },
  {
    family: 'sessions',
    refreshPolicy: 'sampled',
    sampleIntervalMs: 5000,
    matches: key => firstKeyMatches(key, /^\/api\/party\/rooms\/[^/]+\/preview$/),
  },
]
