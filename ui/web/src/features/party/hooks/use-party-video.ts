import { useEffect } from 'react'
import {
  useVideoPresentation,
  type PartyVideoPresenter,
} from '@/features/catalog/stores/video-presentation-store'

/**
 * Shows the party's video in the container while it is mounted. The claim is renewed when the
 * party the player presents changes, which runs after a cinema overlay that held the host has
 * returned it, so the overlay's cleanup never leaves the party's video parked.
 */
export function usePartyVideoClaim(presenter: PartyVideoPresenter, container: HTMLElement | null): void {
  const party = useVideoPresentation(state => state.party)

  useEffect(() => {
    if (container === null) {
      return undefined
    }
    return useVideoPresentation.getState().claimPartyVideo(presenter, container)
  }, [presenter, container, party])
}

/** Whether the player's host plays this party's video now. */
export function usePartyVideoPresented(partyId: string | null): boolean {
  return useVideoPresentation(state => partyId !== null && state.party === partyId)
}
