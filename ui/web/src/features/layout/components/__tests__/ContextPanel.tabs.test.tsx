import { act, cleanup, screen } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { renderAt } from '../../../../../tests/pages'
import { useContextPanelStore, type SelectedItemType } from '../../stores/context-panel-store'
import { ContextPanel } from '../ContextPanel'

vi.mock('../QueueTab', () => ({ QueueTab: () => <p>Play queue</p> }))
vi.mock('../LyricsTab', () => ({ LyricsTab: () => <p>Song lyrics</p> }))
vi.mock('../DetailsTab', () => ({ DetailsTab: () => <p>Details</p> }))
vi.mock('../PlayerBar', () => ({ PlayerBar: () => null }))

const tabs = () => screen.getAllByRole('tab').map(({ textContent }) => textContent)
const select = (type: SelectedItemType) => act(() => {
  useContextPanelStore.getState().selectItemKeepingTab({ type, publicId: 'one' })
})

afterEach(() => {
  cleanup()
  useContextPanelStore.setState(useContextPanelStore.getInitialState(), true)
})

describe('the tab Edit of the context panel', () => {
  it('is there for a song, an album and an artist alone', () => {
    renderAt('/', [{ path: '/', element: <ContextPanel /> }])
    expect(tabs()).toEqual(['Queue', 'Lyrics', 'Details'])

    for (const type of ['song', 'album', 'artist'] as const) {
      select(type)
      expect(tabs()).toEqual(['Queue', 'Lyrics', 'Details', 'Edit'])
    }
    for (const type of ['book', 'issue', 'movie', 'audiobook', 'podcast-show', 'podcast-episode'] as const) {
      select(type)
      expect(tabs()).toEqual(['Queue', 'Lyrics', 'Details'])
    }
  })

  it('gives its place to Details for an item that cannot be edited, and is open again for the next that can', () => {
    renderAt('/', [{ path: '/', element: <ContextPanel /> }])
    select('song')
    act(() => useContextPanelStore.getState().setActiveTab('info'))
    expect(screen.getByRole('tab', { name: 'Edit' })).toHaveAttribute('aria-selected', 'true')

    select('book')
    expect(screen.getByRole('tab', { name: 'Details' })).toHaveAttribute('aria-selected', 'true')
    expect(useContextPanelStore.getState().activeTab).toBe('info')

    select('album')
    expect(screen.getByRole('tab', { name: 'Edit' })).toHaveAttribute('aria-selected', 'true')
  })
})
