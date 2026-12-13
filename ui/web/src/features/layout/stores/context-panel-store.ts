import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withStoreDebug } from '@/shared/stores/debug'
import { create } from 'zustand'
import { persist } from 'zustand/middleware'

export type ContextPanelMode = 'compact' | 'expanded'
/** The tabs the layout preference saves. The party tab is not one of them; see `showsParty`. */
export type ContextPanelTab = 'queue' | 'lyrics' | 'details' | 'info'
export type SelectedItemType = 'album' | 'artist' | 'song' | 'genre' | 'movie' | 'playlist' | null

/** Below this width the context panel stays closed unless opened, and the party opens as a sheet. */
export const NARROW_LAYOUT_QUERY = '(max-width: 1023px)'

export interface ContextPanelState {
  mode: ContextPanelMode
  activeTab: ContextPanelTab
  selectedItem: {
    type: SelectedItemType
    publicId: string
  } | null
  isOpen: boolean
  width: number
  /**
   * Whether the panel shows the party tab in front of `activeTab`. It is kept apart from the
   * saved tab and never persisted: a party tab restored after the party ended would be empty.
   */
  showsParty: boolean

  setMode: (mode: ContextPanelMode) => void
  toggleMode: () => void
  setActiveTab: (tab: ContextPanelTab) => void
  setSelectedItem: (item: { type: SelectedItemType; publicId: string } | null) => void
  /** Selects an item and opens the panel on whichever tab it shows. */
  selectItemKeepingTab: (item: { type: SelectedItemType; publicId: string }) => void
  /** Whether this session's first read of the saved layout has finished, whatever it found. */
  layoutPreferencesRead: boolean
  setOpen: (open: boolean) => void
  /** Opens the panel on the party tab; the saved tab stays behind it. */
  openParty: () => void
  /** Shows the saved tab again in place of the party tab. */
  closeParty: () => void
  setWidth: (width: number) => void
  setLayoutPreferencesRead: (read: boolean) => void
  restorePreferences: (preferences: Pick<ContextPanelState, 'mode' | 'activeTab'>) => void
}

export const useContextPanelStore = create<ContextPanelState>()(
  withStoreDebug('layout.context-panel', persist(
    withNoopGuard((set) => ({
      mode: 'expanded',
      activeTab: 'queue',
      selectedItem: null,
      isOpen: true,
      width: 360,
      showsParty: false,
      layoutPreferencesRead: false,

      setMode: (mode) => set({ mode }),
      toggleMode: () =>
        set((s) => ({
          mode: s.mode === 'compact' ? 'expanded' : 'compact',
        })),
      setActiveTab: (tab) => set({ activeTab: tab, isOpen: true, showsParty: false }),
      setSelectedItem: (item) => set((state) => state.selectedItem?.type === item?.type && state.selectedItem?.publicId === item?.publicId && state.activeTab === 'details' && state.isOpen && !state.showsParty ? state : { selectedItem: item, activeTab: 'details', isOpen: true, showsParty: false }),
      selectItemKeepingTab: (item) => set((state) => state.selectedItem?.type === item.type && state.selectedItem?.publicId === item.publicId && state.isOpen ? state : { selectedItem: item, isOpen: true }),
      setOpen: (open) => set({ isOpen: open }),
      openParty: () => set({ isOpen: true, showsParty: true }),
      closeParty: () => set({ showsParty: false }),
      setWidth: (width) => set({ width }),
      setLayoutPreferencesRead: (read) => set({ layoutPreferencesRead: read }),
      restorePreferences: ({ mode, activeTab }) => set({ mode, activeTab }),
    })),
    {
      name: 'baander-context-panel',
      storage: createSelectiveJSONStorage(),
      version: 1,
      partialize: (state) => ({
        mode: state.mode,
        width: state.width,
      }),
    },
  )),
)
