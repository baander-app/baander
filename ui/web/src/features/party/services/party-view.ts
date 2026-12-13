import { NARROW_LAYOUT_QUERY, useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { usePartyViewStore } from '../stores/party-view-store'

/** Whether the window is narrower than the context panel needs; the party then opens as a sheet. */
export function isNarrowLayout(): boolean {
  return window.matchMedia(NARROW_LAYOUT_QUERY).matches
}

/** Opens the party: in the context panel's party tab, or as a sheet below the panel's width. */
export function openPartyView(): void {
  if (isNarrowLayout()) {
    usePartyViewStore.getState().openSheet()
    return
  }
  useContextPanelStore.getState().openParty()
}

/** Closes the party sheet and puts the panel's saved tab in front of the party tab. */
export function closePartyView(): void {
  usePartyViewStore.getState().closeSheet()
  useContextPanelStore.getState().closeParty()
}
