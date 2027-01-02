import type { MediaType } from '@/features/layout/stores/media-mode-store'
import {
  ShortcutCategory,
  type ShortcutEntry,
} from './shortcut-registry'

export interface ShortcutDependencies {
  // Player store
  setIsPlaying: (playing: boolean) => void
  isPlaying: () => boolean
  playNext: () => void
  playPrevious: () => void
  seekTo: (time: number) => void
  getCurrentTime: () => number
  setVolume: (volume: number) => void
  getVolume: () => number
  toggleShuffle: () => void
  toggleRepeat: () => void
  toggleMute: () => void
  clearQueue: () => void
  canUndoClearQueue: () => boolean
  undoClearQueue: () => void
  getCurrentTrack: () => {
    publicId: string
    albumPublicId?: string
    title: string
  } | null

  // Context panel store
  setContextPanelTab: (tab: 'queue' | 'lyrics' | 'details' | 'info') => void

  // Lyrics fullscreen
  toggleLyricsFullscreen: () => void

  // Navigation
  goBack: () => void
  goToPlaying: () => void
  openSettings: () => void

  /** The media types that the member can switch to, which the help lists. All of them by default. */
  offeredMedia?: readonly MediaType[]

  // Callbacks
  onToggleHelp?: () => void
  onFocusSearch?: () => void
}

export function createShortcutDefinitions(deps: ShortcutDependencies): ShortcutEntry[] {
  return [
    // ── Transport ──
    {
      id: 'transport.play-pause',
      category: ShortcutCategory.Transport,
      keys: { mac: 'Space', default: 'Space' },
      description: 'Play / Pause',
      restsInReader: true,
      matches: (e) => e.key === ' ' && !e.metaKey && !e.ctrlKey && !e.shiftKey && !e.altKey,
      action: () => deps.setIsPlaying(!deps.isPlaying()),
    },
    {
      id: 'transport.next',
      category: ShortcutCategory.Transport,
      keys: { mac: 'Cmd+ArrowRight', default: 'Ctrl+ArrowRight' },
      description: 'Next track',
      matches: (e) => e.key === 'ArrowRight' && (e.metaKey || e.ctrlKey) && !e.shiftKey,
      action: () => deps.playNext(),
    },
    {
      id: 'transport.previous',
      category: ShortcutCategory.Transport,
      keys: { mac: 'Cmd+ArrowLeft', default: 'Ctrl+ArrowLeft' },
      description: 'Previous track',
      matches: (e) => e.key === 'ArrowLeft' && (e.metaKey || e.ctrlKey) && !e.shiftKey,
      action: () => deps.playPrevious(),
    },
    {
      id: 'transport.seek-forward',
      category: ShortcutCategory.Transport,
      keys: { mac: 'Shift+ArrowRight', default: 'Shift+ArrowRight' },
      description: 'Seek forward 10 seconds',
      restsInReader: true,
      matches: (e) => e.key === 'ArrowRight' && e.shiftKey && !e.metaKey && !e.ctrlKey,
      action: () => deps.seekTo(deps.getCurrentTime() + 10),
    },
    {
      id: 'transport.seek-backward',
      category: ShortcutCategory.Transport,
      keys: { mac: 'Shift+ArrowLeft', default: 'Shift+ArrowLeft' },
      description: 'Seek backward 10 seconds',
      restsInReader: true,
      matches: (e) => e.key === 'ArrowLeft' && e.shiftKey && !e.metaKey && !e.ctrlKey,
      action: () => deps.seekTo(Math.max(0, deps.getCurrentTime() - 10)),
    },
    {
      id: 'transport.shuffle',
      category: ShortcutCategory.Transport,
      keys: { mac: 'S', default: 'S' },
      description: 'Toggle shuffle',
      matches: (e) => e.key === 's' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.toggleShuffle(),
    },
    {
      id: 'transport.repeat',
      category: ShortcutCategory.Transport,
      keys: { mac: 'R', default: 'R' },
      description: 'Cycle repeat mode',
      matches: (e) => e.key === 'r' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.toggleRepeat(),
    },
    {
      id: 'transport.mute',
      category: ShortcutCategory.Transport,
      keys: { mac: 'M', default: 'M' },
      description: 'Toggle mute',
      matches: (e) => e.key === 'm' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.toggleMute(),
    },

    // ── Volume ──
    {
      id: 'volume.up',
      category: ShortcutCategory.Volume,
      keys: { mac: 'ArrowUp', default: 'ArrowUp' },
      description: 'Volume up',
      restsInReader: true,
      matches: (e) => e.key === 'ArrowUp' && !e.shiftKey && !e.metaKey && !e.ctrlKey,
      action: () => deps.setVolume(Math.min(100, deps.getVolume() + 5)),
    },
    {
      id: 'volume.down',
      category: ShortcutCategory.Volume,
      keys: { mac: 'ArrowDown', default: 'ArrowDown' },
      description: 'Volume down',
      restsInReader: true,
      matches: (e) => e.key === 'ArrowDown' && !e.shiftKey && !e.metaKey && !e.ctrlKey,
      action: () => deps.setVolume(Math.max(0, deps.getVolume() - 5)),
    },
    {
      id: 'volume.up-large',
      category: ShortcutCategory.Volume,
      keys: { mac: 'Shift+ArrowUp', default: 'Shift+ArrowUp' },
      description: 'Volume up (large)',
      restsInReader: true,
      matches: (e) => e.key === 'ArrowUp' && e.shiftKey && !e.metaKey && !e.ctrlKey,
      action: () => deps.setVolume(Math.min(100, deps.getVolume() + 10)),
    },
    {
      id: 'volume.down-large',
      category: ShortcutCategory.Volume,
      keys: { mac: 'Shift+ArrowDown', default: 'Shift+ArrowDown' },
      description: 'Volume down (large)',
      restsInReader: true,
      matches: (e) => e.key === 'ArrowDown' && e.shiftKey && !e.metaKey && !e.ctrlKey,
      action: () => deps.setVolume(Math.max(0, deps.getVolume() - 10)),
    },

    // ── Navigation ──
    {
      id: 'navigation.go-back',
      category: ShortcutCategory.Navigation,
      keys: { mac: 'Backspace', default: 'Backspace' },
      description: 'Go back',
      restsInReader: true,
      matches: (e) => e.key === 'Backspace' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.goBack(),
    },
    {
      id: 'navigation.go-to-playing',
      category: ShortcutCategory.Navigation,
      keys: { mac: 'G', default: 'G' },
      description: 'Go to playing track',
      matches: (e) => e.key === 'g' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.goToPlaying(),
      enabled: () => deps.getCurrentTrack() !== null,
    },
    {
      id: 'navigation.settings',
      category: ShortcutCategory.Navigation,
      keys: { mac: 'Cmd+,', default: 'Ctrl+,' },
      description: 'Open settings',
      matches: (e) => e.key === ',' && (e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey,
      action: (e) => {
        if (!e.repeat) deps.openSettings()
      },
      // Leaving the page would take a film's player away and leave its sound.
      enabled: () => document.querySelector('[role="dialog"], [role="alertdialog"]') === null,
    },

    // ── Search ──
    {
      id: 'search.focus',
      category: ShortcutCategory.Search,
      keys: { mac: '/', default: '/' },
      description: 'Focus search',
      restsInReader: true,
      matches: (e) => e.key === '/' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.onFocusSearch?.(),
    },
    {
      id: 'search.spotlight',
      category: ShortcutCategory.Search,
      keys: { mac: 'Cmd+K', default: 'Ctrl+K' },
      description: 'Open spotlight',
      // Display-only: SpotlightOverlay owns the keydown listener
      matches: () => false,
      action: undefined,
    },
    {
      id: 'search.help',
      category: ShortcutCategory.Search,
      keys: { mac: '?', default: '?' },
      description: 'Keyboard shortcuts',
      hidden: true,
      matches: (e) => e.key === '?' && e.shiftKey,
      action: () => deps.onToggleHelp?.(),
    },

    // ── Media Type (Cmd+1-7) — display-only ──
    ...createMediaTypeEntries(deps.offeredMedia),

    // ── View Mode (1-6) — display-only ──
    ...createViewModeEntries(),

    // ── Queue & Panel ──
    {
      id: 'panel.queue',
      category: ShortcutCategory.Queue,
      keys: { mac: 'Q', default: 'Q' },
      description: 'Queue panel',
      matches: (e) => e.key === 'q' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.setContextPanelTab('queue'),
    },
    {
      id: 'panel.lyrics',
      category: ShortcutCategory.Queue,
      keys: { mac: 'L', default: 'L' },
      description: 'Lyrics panel',
      matches: (e) => e.key === 'l' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.setContextPanelTab('lyrics'),
    },
    {
      id: 'panel.info',
      category: ShortcutCategory.Queue,
      keys: { mac: 'I', default: 'I' },
      description: 'Info panel',
      matches: (e) => e.key === 'i' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.setContextPanelTab('info'),
    },
    {
      id: 'panel.clear-queue',
      category: ShortcutCategory.Queue,
      keys: { mac: 'Cmd+Backspace', default: 'Ctrl+Backspace' },
      description: 'Clear queue',
      matches: (e) => e.key === 'Backspace' && (e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey && !e.repeat,
      action: () => deps.clearQueue(),
    },
    {
      id: 'panel.undo-clear-queue',
      category: ShortcutCategory.Queue,
      keys: { mac: 'Cmd+Z', default: 'Ctrl+Z' },
      description: 'Undo clearing the queue',
      matches: (e) => e.key.toLowerCase() === 'z' && (e.metaKey || e.ctrlKey) && !e.shiftKey && !e.altKey,
      action: () => deps.undoClearQueue(),
      enabled: () => deps.canUndoClearQueue(),
    },

    // ── Open issue — display-only ──
    ...createReaderEntries(deps.offeredMedia),

    // ── General ──
    {
      id: 'general.escape',
      category: ShortcutCategory.General,
      keys: { mac: 'Esc', default: 'Esc' },
      description: 'Close overlay / panel / dialog',
      restsInReader: true,
      // Display-only: Escape is handled natively by Dialog components
      matches: () => false,
    },
    {
      id: 'general.fullscreen-lyrics',
      category: ShortcutCategory.General,
      keys: { mac: 'F', default: 'F' },
      description: 'Fullscreen lyrics',
      restsInReader: true,
      matches: (e) => e.key === 'f' && !e.metaKey && !e.ctrlKey && !e.altKey,
      action: () => deps.toggleLyricsFullscreen(),
      enabled: () => deps.getCurrentTrack() !== null,
    },

    // ── List Navigation — display-only ──
    {
      id: 'listnav.down',
      category: ShortcutCategory.ListNav,
      keys: { mac: 'J', default: 'J' },
      description: 'Move down in list',
      restsInReader: true,
      // TODO: Implement when list keyboard navigation is added
      matches: () => false,
    },
    {
      id: 'listnav.up',
      category: ShortcutCategory.ListNav,
      keys: { mac: 'K', default: 'K' },
      description: 'Move up in list',
      restsInReader: true,
      // TODO: Implement when list keyboard navigation is added
      matches: () => false,
    },
    {
      id: 'listnav.open',
      category: ShortcutCategory.ListNav,
      keys: { mac: 'Enter', default: 'Enter' },
      description: 'Open / Play selected item',
      restsInReader: true,
      // TODO: Implement when list keyboard navigation is added
      matches: () => false,
    },
    {
      id: 'listnav.append-queue',
      category: ShortcutCategory.ListNav,
      keys: { mac: 'Shift+Enter', default: 'Shift+Enter' },
      description: 'Append to queue',
      restsInReader: true,
      // TODO: Implement when list keyboard navigation is added
      matches: () => false,
    },
  ]
}

// ── Media type entries (Cmd+1-7, display-only) ──

/** A media type keeps its number when another one comes, so the numbers do not follow the switcher. */
export const MEDIA_SHORTCUTS: readonly { type: MediaType; label: string; num: number }[] = [
  { type: 'music', label: 'Music', num: 1 },
  { type: 'movies', label: 'Movies', num: 2 },
  { type: 'tv', label: 'TV Shows', num: 3 },
  { type: 'podcasts', label: 'Podcasts', num: 4 },
  { type: 'concerts', label: 'Concerts', num: 5 },
  { type: 'ebooks', label: 'Reading', num: 6 },
  { type: 'audiobooks', label: 'Audiobooks', num: 7 },
]

function createMediaTypeEntries(offered?: readonly MediaType[]): ShortcutEntry[] {
  return MEDIA_SHORTCUTS.map(({ type, label, num }) => ({
    id: `media.${type}`,
    category: ShortcutCategory.MediaType,
    keys: { mac: `Cmd+${num}`, default: `Ctrl+${num}` },
    description: label,
    hidden: offered?.includes(type) === false,
    // Display-only: useMediaShortcuts owns the keydown listener
    matches: () => false,
  }))
}

// ── Entries of the open issue or book (display-only) ──

const READER_SHORTCUTS: readonly (Pick<ShortcutEntry, 'id' | 'description' | 'needsWords'> & { keys: string })[] = [
  { id: 'reader.turn', keys: 'ArrowLeft or ArrowRight', description: 'Turn the page, or move on an enlarged one' },
  { id: 'reader.move', keys: 'ArrowUp or ArrowDown', description: 'Go back or on, in small steps on an enlarged page or in scrolling text' },
  { id: 'reader.onward', keys: 'Space', description: 'Go on to the next page' },
  { id: 'reader.pages', keys: 'Page Up or Page Down', description: 'Go back or on by a page' },
  { id: 'reader.ends', keys: 'Home or End', description: 'First or last page' },
  { id: 'reader.leave', keys: 'Esc', description: 'Close what is open, then leave the issue or book' },
  { id: 'reader.bookmark', keys: 'B', description: 'Bookmark the page, or remove its bookmark' },
  { id: 'reader.save-note', keys: 'Ctrl+Enter', description: 'Save the note that you write' },
  { id: 'reader.lists', keys: 'O', description: 'Pages or contents, and bookmarks' },
  { id: 'reader.full-screen', keys: 'F', description: 'Full screen' },
  { id: 'reader.words', needsWords: true, keys: 'Enter', description: 'Select words on the page' },
  { id: 'reader.more-words', needsWords: true, keys: 'Shift+ArrowLeft or Shift+ArrowRight', description: 'Select more words, after Enter' },
  { id: 'reader.go-back', keys: 'Backspace', description: 'Back to the page before a jump' },
  { id: 'reader.search', needsWords: true, keys: 'Ctrl+F', description: 'Search the words of the issue or book' },
  { id: 'reader.next-find', needsWords: true, keys: 'F3', description: 'Next find' },
  { id: 'reader.previous-find', needsWords: true, keys: 'Shift+F3', description: 'Previous find' },
  { id: 'reader.larger', keys: 'Plus', description: 'Larger text in a book, or zoom in on a page' },
  { id: 'reader.smaller', keys: 'Minus', description: 'Smaller text in a book, or zoom out' },
  { id: 'reader.ordinary', keys: '0', description: 'Text or page at 100\u00a0%' },
]

function createReaderEntries(offered?: readonly MediaType[]): ShortcutEntry[] {
  return READER_SHORTCUTS.map(({ id, keys, description, needsWords }) => ({
    id,
    needsWords,
    category: ShortcutCategory.Reading,
    keys: { mac: keys.replace('Ctrl', 'Cmd'), default: keys },
    description,
    hidden: offered?.includes('ebooks') === false,
    // Display-only: the open reader owns the keydown listener
    matches: () => false,
  }))
}

// ── View mode entries (1-6, display-only) ──

const VIEW_MODE_LABELS = [
  { id: 'viewmode.grid', label: 'Grid view', num: 1 },
  { id: 'viewmode.list', label: 'List view', num: 2 },
  { id: 'viewmode.columns', label: 'Column browser', num: 3 },
  { id: 'viewmode.timeline', label: 'Timeline view', num: 4 },
  { id: 'viewmode.activity', label: 'Activity feed', num: 5 },
  { id: 'viewmode.discover', label: 'Discover view', num: 6 },
]

function createViewModeEntries(): ShortcutEntry[] {
  return VIEW_MODE_LABELS.map(({ id, label, num }) => ({
    id,
    category: ShortcutCategory.ViewMode,
    keys: { mac: `${num}`, default: `${num}` },
    description: label,
    restsInReader: true,
    // Display-only: ViewModeSwitcher owns the keydown listener
    matches: () => false,
  }))
}
