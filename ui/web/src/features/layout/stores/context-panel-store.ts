import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withStoreDebug } from '@/shared/stores/debug'
import { create } from 'zustand'
import { persist } from 'zustand/middleware'

export type ContextPanelMode = 'compact' | 'expanded'
/** The tabs the layout preference saves. The party tab is not one of them; see `showsParty`. */
export type ContextPanelTab = 'queue' | 'lyrics' | 'details' | 'info'
export type SelectedItemType =
  | 'album'
  | 'artist'
  | 'song'
  | 'genre'
  | 'movie'
  | 'playlist'
  | 'issue'
  | 'audiobook'
  | 'book'
  | 'podcast-show'
  | 'podcast-episode'
  | null

type SelectedItem = NonNullable<ContextPanelState['selectedItem']>

const EDITABLE = ['song', 'album', 'artist'] as const

/** Whether the panel has an editor for the item. */
export function isEditable(
  item: SelectedItem | null,
): item is SelectedItem & { type: (typeof EDITABLE)[number] } {
  return item !== null && (EDITABLE as readonly SelectedItemType[]).includes(item.type)
}

/** Below this width the context panel stays closed unless opened, and the party opens as a sheet. */
export const NARROW_LAYOUT_QUERY = '(max-width: 1023px)'

export interface PanelOpenOptions {
  /** False for an open the user did not ask for, such as the playing track's: it raises no focus request. */
  focus?: boolean
}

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
  /**
   * Raised by every open except one called with `{ focus: false }`, also when the open changes
   * nothing else. A narrow screen's panel moves focus in once per new value. Never persisted.
   */
  focusRequest: number
  /**
   * Whether the open page needs the room of the panel and of the player bar, as the reader does. The
   * bar is away then, and an open of the panel that the user did not ask for selects its item and
   * leaves the panel closed. Never persisted.
   */
  yieldsRoom: boolean
  /** Whether the open page covers the whole window, so that nothing behind it takes the focus. Never persisted. */
  isCovered: boolean

  setMode: (mode: ContextPanelMode) => void
  toggleMode: () => void
  setActiveTab: (tab: ContextPanelTab) => void
  setSelectedItem: (item: { type: SelectedItemType; publicId: string } | null, options?: PanelOpenOptions) => void
  /** Selects an item and opens the panel on whichever tab it shows. */
  selectItemKeepingTab: (item: { type: SelectedItemType; publicId: string }, options?: PanelOpenOptions) => void
  /** Whether this session's first read of the saved layout has finished, whatever it found. */
  layoutPreferencesRead: boolean
  setOpen: (open: boolean) => void
  /** Opens the panel on the party tab; the saved tab stays behind it. */
  openParty: () => void
  /** Shows the saved tab again in place of the party tab. */
  closeParty: () => void
  setYieldsRoom: (yieldsRoom: boolean) => void
  setIsCovered: (isCovered: boolean) => void
  setWidth: (width: number) => void
  setLayoutPreferencesRead: (read: boolean) => void
  restorePreferences: (preferences: Pick<ContextPanelState, 'mode' | 'activeTab'>) => void
}

function requestedFocus(state: ContextPanelState, options?: PanelOpenOptions): Pick<ContextPanelState, 'focusRequest'> {
  return { focusRequest: options?.focus === false ? state.focusRequest : state.focusRequest + 1 }
}

function opens(state: ContextPanelState, options?: PanelOpenOptions): boolean {
  return state.isOpen || options?.focus !== false || !state.yieldsRoom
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
      focusRequest: 0,
      yieldsRoom: false,
      isCovered: false,
      layoutPreferencesRead: false,

      setMode: (mode) => set({ mode }),
      toggleMode: () =>
        set((s) => ({
          mode: s.mode === 'compact' ? 'expanded' : 'compact',
        })),
      setActiveTab: (tab) => set((state) => ({ activeTab: tab, isOpen: true, showsParty: false, ...requestedFocus(state) })),
      setSelectedItem: (item, options) => set((state) => {
        const shown = state.selectedItem?.type === item?.type && state.selectedItem?.publicId === item?.publicId
          && state.activeTab === 'details' && state.isOpen && !state.showsParty
        const focus = requestedFocus(state, options)
        return shown ? focus : { selectedItem: item, activeTab: 'details', isOpen: opens(state, options), showsParty: false, ...focus }
      }),
      selectItemKeepingTab: (item, options) => set((state) => {
        const shown = state.selectedItem?.type === item.type && state.selectedItem?.publicId === item.publicId && state.isOpen
        const focus = requestedFocus(state, options)
        return shown ? focus : { selectedItem: item, isOpen: opens(state, options), ...focus }
      }),
      setOpen: (open) => set((state) => (open ? { isOpen: true, ...requestedFocus(state) } : { isOpen: false })),
      openParty: () => set((state) => ({ isOpen: true, showsParty: true, ...requestedFocus(state) })),
      closeParty: () => set({ showsParty: false }),
      setYieldsRoom: (yieldsRoom) => set({ yieldsRoom }),
      setIsCovered: (isCovered) => set({ isCovered }),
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
