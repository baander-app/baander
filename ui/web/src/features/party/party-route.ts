/** The party's page in this web app, which its link opens. */
export function partyRoute(partyId: string): string {
  return `/party/${encodeURIComponent(partyId)}`
}

/** The page where a user who may host keeps their party rooms. */
export const PARTY_ROOMS_ROUTE = '/party/rooms'

/** A party room's page in this web app, which the room's permanent link opens. */
export function partyRoomRoute(roomId: string): string {
  return `${PARTY_ROOMS_ROUTE}/${encodeURIComponent(roomId)}`
}
