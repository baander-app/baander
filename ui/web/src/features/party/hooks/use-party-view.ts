import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { NARROW_LAYOUT_QUERY, useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { usePartyStore } from '../stores/party-store'
import { usePartyViewStore } from '../stores/party-view-store'

/** Whether the window is narrower than the context panel needs, re-rendering as that changes. */
export function useNarrowLayout(): boolean {
  return useMediaQuery(NARROW_LAYOUT_QUERY)
}

/** Whether there is a party to show: the one this account takes part in, or an ended party's recap. */
export function usePartyViewAvailable(): boolean {
  const following = usePartyStore(state => state.sessionId !== null)
  const recap = usePartyViewStore(state => state.recap !== null)
  return following || recap
}

/** Whether the party shows now: the sheet below the panel's width, the panel's party tab above it. */
export function usePartyViewOpen(): boolean {
  const narrow = useNarrowLayout()
  const sheetOpen = usePartyViewStore(state => state.sheetOpen)
  const panelShowsParty = useContextPanelStore(state => state.isOpen && state.showsParty)
  const available = usePartyViewAvailable()
  return available && (narrow ? sheetOpen : panelShowsParty)
}
