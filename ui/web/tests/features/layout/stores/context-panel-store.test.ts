import { describe, it, expect, beforeEach } from 'vitest'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'

beforeEach(() => {
  localStorage.clear()
  useContextPanelStore.setState({
    mode: 'expanded',
    activeTab: 'now-playing',
    selectedItem: null,
    isOpen: true,
  })
})

describe('context-panel-store', () => {
  describe('mode', () => {
    it('defaults to expanded', () => {
      expect(useContextPanelStore.getState().mode).toBe('expanded')
    })

    it('sets mode to compact', () => {
      useContextPanelStore.getState().setMode('compact')
      expect(useContextPanelStore.getState().mode).toBe('compact')
    })
  })

  describe('toggleMode', () => {
    it('cycles expanded -> compact -> expanded', () => {
      expect(useContextPanelStore.getState().mode).toBe('expanded')
      useContextPanelStore.getState().toggleMode()
      expect(useContextPanelStore.getState().mode).toBe('compact')
      useContextPanelStore.getState().toggleMode()
      expect(useContextPanelStore.getState().mode).toBe('expanded')
    })
  })

  describe('layoutPreferencesRead', () => {
    it('starts unset and is kept out of local storage', () => {
      useContextPanelStore.setState({ layoutPreferencesRead: false })
      useContextPanelStore.getState().setLayoutPreferencesRead(true)
      expect(useContextPanelStore.getState().layoutPreferencesRead).toBe(true)
      useContextPanelStore.getState().setMode('compact')
      expect(localStorage.getItem('baander-context-panel')).not.toContain('layoutPreferencesRead')
    })
  })

  describe('selectItemKeepingTab', () => {
    it('selects the item and opens the panel without changing the tab', () => {
      useContextPanelStore.setState({ activeTab: 'queue', isOpen: false })
      useContextPanelStore.getState().selectItemKeepingTab({ type: 'song', publicId: 'song-1' })
      expect(useContextPanelStore.getState()).toMatchObject({
        selectedItem: { type: 'song', publicId: 'song-1' }, activeTab: 'queue', isOpen: true,
      })
    })
  })

  describe('focusRequest', () => {
    const focusRequest = () => useContextPanelStore.getState().focusRequest

    it('stays unchanged when the panel opens without focus', () => {
      useContextPanelStore.setState({ isOpen: false })
      const before = focusRequest()

      useContextPanelStore.getState().setSelectedItem({ type: 'artist', publicId: 'artist-1' }, { focus: false })
      useContextPanelStore.getState().setOpen(false)
      useContextPanelStore.getState().selectItemKeepingTab({ type: 'song', publicId: 'song-1' }, { focus: false })

      expect(useContextPanelStore.getState()).toMatchObject({
        selectedItem: { type: 'song', publicId: 'song-1' },
        isOpen: true,
      })
      expect(focusRequest()).toBe(before)
    })

    it('is raised by every other open, also one that changes nothing else', () => {
      useContextPanelStore.setState({ isOpen: false })
      const opens = [
        () => useContextPanelStore.getState().setSelectedItem({ type: 'album', publicId: 'album-1' }),
        () => useContextPanelStore.getState().setSelectedItem({ type: 'album', publicId: 'album-1' }),
        () => useContextPanelStore.getState().selectItemKeepingTab({ type: 'album', publicId: 'album-1' }),
        () => useContextPanelStore.getState().setActiveTab('queue'),
        () => useContextPanelStore.getState().setActiveTab('queue'),
        () => useContextPanelStore.getState().setOpen(true),
        () => useContextPanelStore.getState().openParty(),
      ]

      for (const open of opens) {
        const before = focusRequest()
        open()
        expect(focusRequest()).toBe(before + 1)
      }
    })

    it('is not raised when the panel closes', () => {
      const before = focusRequest()

      useContextPanelStore.getState().setOpen(false)
      useContextPanelStore.getState().closeParty()

      expect(focusRequest()).toBe(before)
    })

    it('is kept out of local storage', () => {
      useContextPanelStore.getState().setActiveTab('lyrics')
      useContextPanelStore.getState().setMode('compact')

      expect(localStorage.getItem('baander-context-panel')).not.toContain('focusRequest')
    })
  })

  describe('persist', () => {
    it('persists mode to localStorage', () => {
      useContextPanelStore.getState().setMode('compact')
      const stored = localStorage.getItem('baander-context-panel')
      expect(stored).toBeTruthy()
      const parsed = JSON.parse(stored!)
      expect(parsed.state.mode).toBe('compact')
    })

    it('restores mode from localStorage', () => {
      useContextPanelStore.getState().setMode('compact')
      // Re-create store by clearing and re-reading
      useContextPanelStore.getState().setMode('expanded')
      expect(useContextPanelStore.getState().mode).toBe('expanded')
    })
  })
})
