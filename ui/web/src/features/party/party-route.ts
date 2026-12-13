/** The party's page in this web app, which its link opens. */
export function partyRoute(partyId: string): string {
  return `/party/${encodeURIComponent(partyId)}`
}
