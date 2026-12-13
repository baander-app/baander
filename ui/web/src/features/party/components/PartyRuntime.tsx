import { usePartyRuntime } from '../hooks/use-party'
import { PartyAnnouncer } from './PartyAnnouncer'
import { PartySheet } from './PartySheet'

/**
 * Runs the party socket for the signed-in principal, the party's announcements, and the party
 * sheet that stands in for the context panel on narrow windows.
 */
export function PartyRuntime() {
  usePartyRuntime()
  return (
    <>
      <PartyAnnouncer />
      <PartySheet />
    </>
  )
}
