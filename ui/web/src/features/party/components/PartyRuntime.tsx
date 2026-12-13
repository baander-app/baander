import { usePartyRuntime } from '../hooks/use-party'

/** Runs the party socket for the signed-in principal; it renders nothing. */
export function PartyRuntime() {
  usePartyRuntime()
  return null
}
