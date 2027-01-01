import { act, cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { playSpokenItem, spokenControls } from '@/features/player/services/spoken-controls'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { registerPlaybackIntentHandler } from '@/features/session/services/playback-execution'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { pageOf, refusedWith, renderAt } from '../../../../../tests/pages'
import {
  anEpisode,
  aShow,
  chaptersOf,
  dayText,
  episodeDetails,
  FINISHED,
  MINUTE,
  showDetails,
  stoppedAt,
  subscriptionsOf,
} from '../../__tests__/fixtures'
import type { ContinuedEpisode, Episode, EpisodeDetail, Show, ShowDetail } from '../../api/types'
import { EpisodePage } from '../EpisodePage'
import { PodcastsHomePage } from '../PodcastsHomePage'
import { ShowPage } from '../ShowPage'
import { ShowsPage } from '../ShowsPage'

const { settings } = vi.hoisted(() => ({ settings: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn() },
  customInstance: settings,
}))
vi.mock('@/features/player/services/spoken-controls', () => ({
  playSpokenItem: vi.fn(async () => undefined),
  spokenControls: { setPlaying: vi.fn(async () => undefined), endStart: vi.fn(async () => undefined) },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)
const play = vi.mocked(playSpokenItem)

const server: {
  continued: ContinuedEpisode[]
  episodes: Episode[]
  shows: Show[]
  show: ShowDetail | null
  episode: EpisodeDetail | null
} = { continued: [], episodes: [], shows: [], show: null, episode: null }

const PAGES = [
  { path: '/podcasts', element: <PodcastsHomePage /> },
  { path: '/podcasts/shows', element: <ShowsPage /> },
  { path: '/podcasts/shows/:showId', element: <ShowPage /> },
  { path: '/podcasts/episodes/:episodeId', element: <EpisodePage /> },
]

async function answer(url: string) {
  if (url === '/api/user/continue-listening/episodes') return pageOf(server.continued)
  if (url === '/api/podcasts/subscriptions') return { data: subscriptionsOf({ maySubscribe: false, libraries: [] }) }
  if (url === '/api/podcasts/shows') return pageOf(server.shows)
  if (url.endsWith('/episodes')) return pageOf(server.episodes)
  const found = url.startsWith('/api/podcasts/shows/') ? server.show : server.episode
  if (found) return { data: found }
  throw refusedWith(404, 'Not found')
}

/** The menu of the element, as the right mouse button opens it. */
async function openMenu(user: ReturnType<typeof userEvent.setup>, element: HTMLElement) {
  await user.pointer({ keys: '[MouseRight]', target: element })
  return within(await screen.findByRole('menu'))
}

/** The episode as the player has it open: one file with the ID of the episode. */
const openInPlayer = (publicId: string): SpokenItemResource => ({
  publicId,
  title: publicId,
  byline: 'Harbour Talk',
  coverUrl: null,
  duration: 3_480,
  files: [{ publicId, start: 0, duration: 3_480 }],
  chapters: [],
})

beforeEach(() => {
  Object.assign(server, {
    continued: [],
    episodes: [anEpisode()],
    shows: [aShow()],
    show: showDetails(),
    episode: episodeDetails(anEpisode()),
  })
  get.mockImplementation(async url => ({ data: await answer(url) }))
  settings.mockResolvedValue({ data: [{ key: 'spoken_audio.speed_percent', value: 110, choice: 110 }] })
  useSelectionStore.getState().clear()
  useSpokenStore.getState().close()
  useSpokenStore.getState().markStarting(null)
  useContextPanelStore.setState({ isOpen: false, selectedItem: null })
  vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(480)
})

afterEach(() => {
  cleanup()
  vi.restoreAllMocks()
  vi.clearAllMocks()
})

describe('the home of Podcasts', () => {
  it('goes on with a started episode, and offers the next one of a show in order', async () => {
    const user = userEvent.setup()
    server.continued = [
      { ...anEpisode({ listening: stoppedAt(18 * MINUTE) }), isNext: false },
      { ...anEpisode({ publicId: 'ropes', title: 'Ropes' }), isNext: true },
    ]
    renderAt('/podcasts', PAGES)
    const shelf = within(await screen.findByRole('region', { name: 'Continue Listening' }))

    await user.click(await shelf.findByRole('button', { name: 'Continue The old pier, Harbour Talk' }))
    expect(play).toHaveBeenLastCalledWith('old-pier', undefined, 'episode')
    expect(shelf.getByText('40 min left')).toBeInTheDocument()

    const next = within(shelf.getByRole('article', { name: 'Ropes, Harbour Talk' }))
    expect(next.getByText('Up next, 58 min')).toBeInTheDocument()
    await user.click(next.getByRole('button', { name: 'Play Ropes, Harbour Talk' }))
    expect(play).toHaveBeenLastCalledWith('ropes', undefined, 'episode')
  })

  it('takes an episode that was marked as finished off the shelf before the server lists them again', async () => {
    const user = userEvent.setup()
    const episode = anEpisode({ listening: stoppedAt(18 * MINUTE) })
    Object.assign(server, { continued: [{ ...episode, isNext: false }], episodes: [episode] })
    put.mockResolvedValue({ data: { data: FINISHED } })
    renderAt('/podcasts', PAGES)
    const shelf = within(await screen.findByRole('region', { name: 'Continue Listening' }))
    const card = await shelf.findByRole('article', { name: 'The old pier, Harbour Talk' })
    const newest = within(screen.getByRole('region', { name: 'Newest episodes' }))
    expect(await newest.findByText('40 min left')).toBeInTheDocument()
    get.mockReturnValue(new Promise(() => undefined))

    const menu = await openMenu(user, card)
    expect(menu.getAllByRole('menuitem').map(item => item.textContent))
      .toEqual(['Continue', 'Open', 'Open show', 'Mark as finished', 'Mark as not started'])
    await user.click(menu.getByRole('menuitem', { name: 'Mark as finished' }))

    expect(await shelf.findByText('Nothing to continue yet.')).toBeInTheDocument()
    expect(newest.getByText('Finished')).toBeInTheDocument()
    expect(put).toHaveBeenCalledWith('/api/podcasts/episodes/old-pier/finished', { finished: true })
  })

  it('tells no length of an episode that has none, whether it is next, started or new', async () => {
    server.continued = [
      { ...anEpisode({ publicId: 'ropes', title: 'Ropes', durationMs: null }), isNext: true },
      { ...anEpisode({ durationMs: null, listening: stoppedAt(18 * MINUTE) }), isNext: false },
    ]
    server.episodes = [anEpisode({ durationMs: null, hasFile: false })]
    renderAt('/podcasts', PAGES)

    expect(await screen.findByText('Up next')).toBeInTheDocument()
    expect(await screen.findByRole('listitem')).toHaveTextContent(new RegExp(`^The old pierHarbour Talk${dayText('2026-03-01')}$`))
    expect(screen.getByRole('article', { name: 'The old pier, Harbour Talk' })).toHaveTextContent(/^The old pierHarbour Talk$/)
    expect(screen.queryByText(/\bmin\b/)).toBeNull()
  })
})

describe('an episode among others', () => {
  it('is previewed by a click beside its name, played by its button and opened by its name', async () => {
    const user = userEvent.setup()
    const { router } = renderAt('/podcasts/shows/harbour-talk', PAGES)
    const row = await screen.findByRole('listitem', { name: 'The old pier, Harbour Talk' })

    await user.click(within(row).getByRole('button', { name: 'Play The old pier' }))
    expect(play).toHaveBeenCalledWith('old-pier', undefined, 'episode')
    expect(useSelectionStore.getState().selectedId).toBeNull()

    await user.click(within(row).getByText('58 min'))
    expect(useSelectionStore.getState()).toMatchObject({ selectedType: 'podcast-episode', selectedId: 'old-pier' })

    await user.click(within(row).getByRole('link', { name: 'The old pier' }))
    expect(router.state.location.pathname).toBe('/podcasts/episodes/old-pier')
  })

  it('shows the year where the day is not known, and Pause while the player plays it', async () => {
    const user = userEvent.setup()
    server.episodes = [anEpisode({ publishedOn: null, year: 2019 })]
    useSpokenStore.getState().show(openInPlayer('old-pier'))
    useSpokenStore.getState().observe({ isPlaying: true })
    renderAt('/podcasts/shows/harbour-talk', PAGES)

    const row = within(await screen.findByRole('listitem', { name: 'The old pier, Harbour Talk' }))
    expect(row.getByText('2019')).toBeInTheDocument()
    await user.click(row.getByRole('button', { name: 'Pause The old pier' }))
    expect(spokenControls.setPlaying).toHaveBeenCalledWith(false)
  })
})

describe('an episode on its way to be played', () => {
  it('shows it on the button, whose second press ends it', async () => {
    const user = userEvent.setup()
    server.continued = [{ ...anEpisode({ listening: stoppedAt(18 * MINUTE) }), isNext: false }]
    useSpokenStore.getState().markStarting('old-pier')
    renderAt('/podcasts', PAGES)

    const shelf = within(await screen.findByRole('region', { name: 'Continue Listening' }))
    const newest = within(screen.getByRole('region', { name: 'Newest episodes' }))
    expect(await shelf.findByRole('button', { name: 'Pause The old pier, Harbour Talk' })).toHaveAttribute('aria-busy', 'true')
    await user.click(await newest.findByRole('button', { name: 'Pause The old pier' }))

    expect(spokenControls.endStart).toHaveBeenCalledOnce()
    expect(play).not.toHaveBeenCalled()
    act(() => useSpokenStore.getState().markStarting(null))
    expect(newest.getByRole('button', { name: 'Play The old pier' })).toHaveAttribute('aria-busy', 'false')
  })
})

describe('all shows', () => {
  it('asks the server for the words and the order', async () => {
    const user = userEvent.setup()
    renderAt('/podcasts/shows?sort=latest_desc', PAGES)
    expect(await screen.findByText('312 episodes')).toBeInTheDocument()
    server.shows = []

    await user.type(screen.getByRole('textbox', { name: 'Search shows' }), 'coast{Enter}')

    expect(await screen.findByText(/^No show has these words/)).toBeInTheDocument()
    expect(get).toHaveBeenLastCalledWith('/api/podcasts/shows', expect.objectContaining({
      params: { page: 1, limit: 50, sort: 'latest_desc', q: 'coast' },
    }))
  })
})

describe('the page of a show', () => {
  it('lists its episodes under their seasons, a page at a time', async () => {
    const user = userEvent.setup()
    server.episodes = [
      anEpisode({ publicId: 'a', title: 'A ferry', season: 2, number: 1 }),
      anEpisode({ publicId: 'b', title: 'Trailer' }),
      anEpisode({ publicId: 'c', title: 'Fog', season: 1, number: 9 }),
    ]
    get.mockImplementation(async (url, config) => {
      if (!url.endsWith('/episodes')) return { data: await answer(url) }
      const { page } = config?.params as { page: number }
      return { data: pageOf(server.episodes, { current_page: page, last_page: 61 }) }
    })
    renderAt('/podcasts/shows/harbour-talk', PAGES)

    const second = within(await screen.findByRole('region', { name: 'Season 2' }))
    expect(second.getAllByRole('listitem')).toHaveLength(2)
    expect(second.getByText('Episode 1')).toBeInTheDocument()
    expect(within(screen.getByRole('region', { name: 'Season 1' })).getByRole('link', { name: 'Fog' })).toBeInTheDocument()
    await user.click(screen.getByRole('button', { name: 'Next' }))

    await waitFor(() => expect(get).toHaveBeenLastCalledWith('/api/podcasts/shows/harbour-talk/episodes', expect.objectContaining({
      params: { page: 2, limit: 50 },
    })))
  })

  it('searches the titles of the show', async () => {
    const user = userEvent.setup()
    const { router } = renderAt('/podcasts/shows/harbour-talk?page=1', PAGES)
    await screen.findByRole('listitem')
    server.episodes = []

    await user.type(screen.getByRole('textbox', { name: 'Words of a title' }), 'crane{Enter}')

    expect(await screen.findByText(/^No episode of this show has these words/)).toBeInTheDocument()
    expect(router.state.location.search).toBe('?q=crane')
    expect(get).toHaveBeenLastCalledWith('/api/podcasts/shows/harbour-talk/episodes', expect.objectContaining({
      params: { page: 1, limit: 50, q: 'crane' },
    }))
  })

  it('is turned to the oldest first, from its first page on', async () => {
    const user = userEvent.setup()
    get.mockImplementation(async (url, config) => {
      if (!url.endsWith('/episodes')) return { data: await answer(url) }
      const { page } = config?.params as { page: number }
      return { data: pageOf(server.episodes, { current_page: page, last_page: 3 }) }
    })
    put.mockImplementation(async () => {
      server.show = showDetails({ choice: { oldestFirst: true, speed: null } })
      server.episodes = [anEpisode({ publicId: 'first', title: 'The first one' })]
      return { data: { data: server.show.choice } }
    })
    const { router } = renderAt('/podcasts/shows/harbour-talk?page=3', PAGES)
    await screen.findByRole('link', { name: 'The old pier' })

    await user.click(screen.getByRole('button', { name: 'Newest first' }))
    await user.click(await screen.findByRole('menuitemradio', { name: 'Oldest first' }))

    await waitFor(() => expect(get).toHaveBeenLastCalledWith('/api/podcasts/shows/harbour-talk/episodes', expect.objectContaining({
      params: { page: 1, limit: 50 },
    })))
    expect(await screen.findByRole('link', { name: 'The first one' })).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Oldest first' })).toBeInTheDocument()
    expect(router.state.location.search).toBe('')
    expect(put).toHaveBeenCalledWith('/api/podcasts/shows/harbour-talk/order', { oldestFirst: true })
  })

  it('has a speed of its own, which an episode in the player takes at once, and can follow the default again', async () => {
    const user = userEvent.setup()
    const asked: unknown[] = []
    const stop = registerPlaybackIntentHandler(async (intent) => { asked.push(intent) })
    useSpokenStore.getState().show(openInPlayer('old-pier'))
    put.mockImplementation(async (_, body) => {
      server.show = showDetails({ choice: { oldestFirst: false, speed: (body as { speed: number | null }).speed } })
      return { data: { data: server.show.choice } }
    })
    renderAt('/podcasts/shows/harbour-talk', PAGES)

    await user.click(await screen.findByRole('button', { name: 'Speed: 1.1×' }))
    await user.click(await screen.findByRole('button', { name: '1.5×' }))
    expect(put).toHaveBeenLastCalledWith('/api/podcasts/shows/harbour-talk/speed', { speed: 1.5 })
    await waitFor(() => expect(asked).toEqual([{ action: 'rate', rate: 1.5 }]))

    await user.click(await screen.findByRole('button', { name: /^Use the default speed/ }))
    expect(put).toHaveBeenLastCalledWith('/api/podcasts/shows/harbour-talk/speed', { speed: null })
    await waitFor(() => expect(asked).toHaveLength(2))
    expect(asked[1]).toEqual({ action: 'rate', rate: 1.1 })
    stop()
  })

  it('saves one speed after the other', async () => {
    const user = userEvent.setup()
    const saves: (() => void)[] = []
    put.mockImplementation((_, body) => new Promise((resolve) => {
      saves.push(() => resolve({ data: { data: { oldestFirst: false, speed: (body as { speed: number }).speed } } }))
    }))
    renderAt('/podcasts/shows/harbour-talk', PAGES)
    await user.click(await screen.findByRole('button', { name: /^Speed/ }))
    await user.click(await screen.findByRole('button', { name: '1.5×' }))
    await user.click(await screen.findByRole('button', { name: '2×' }))
    expect(put).toHaveBeenCalledOnce()

    saves[0]()
    await waitFor(() => expect(put).toHaveBeenCalledTimes(2))
    expect(put).toHaveBeenLastCalledWith('/api/podcasts/shows/harbour-talk/speed', { speed: 2 })
    saves[1]()
  })

  it('leaves an episode of another show in the player at its speed', async () => {
    const user = userEvent.setup()
    const asked = vi.fn(async () => undefined)
    const stop = registerPlaybackIntentHandler(asked)
    server.episode = episodeDetails(anEpisode({ show: { publicId: 'other', title: 'Other' } }))
    useSpokenStore.getState().show(openInPlayer('old-pier'))
    put.mockResolvedValue({ data: { data: { oldestFirst: false, speed: 2 } } })
    renderAt('/podcasts/shows/harbour-talk', PAGES)

    await user.click(await screen.findByRole('button', { name: /^Speed/ }))
    await user.click(await screen.findByRole('button', { name: '2×' }))

    await waitFor(() => expect(get).toHaveBeenCalledWith('/api/podcasts/episodes/old-pier', expect.anything()))
    expect(asked).not.toHaveBeenCalled()
    stop()
  })

  it('says so when it is gone', async () => {
    server.show = null
    renderAt('/podcasts/shows/harbour-talk', PAGES)

    expect(await screen.findByRole('alert')).toHaveTextContent('This show is no longer in your libraries.')
  })
})

describe('the page of an episode', () => {
  it('shows its notes as text, with web addresses as links that tell the other side nothing', async () => {
    server.episode = episodeDetails(anEpisode(), {
      description: 'A map: https://baander.app/map.\n<img src="x" onerror="alert(1)">',
    })
    renderAt('/podcasts/episodes/old-pier', PAGES)

    const notes = await screen.findByRole('region', { name: 'Notes' })
    const link = within(notes).getByRole('link', { name: 'https://baander.app/map' })
    expect(link).toHaveAttribute('href', 'https://baander.app/map')
    expect(link).toHaveAttribute('rel', 'noopener noreferrer')
    expect(notes).toHaveTextContent('<img src="x" onerror="alert(1)">')
    expect(notes.querySelector('img')).toBeNull()
    expect(screen.queryByRole('region', { name: 'Chapters' })).toBeNull()
    expect(screen.getByText(dayText('2026-03-01', 'long'))).toBeInTheDocument()
  })

  it('plays from a chapter, and marks the one where the member stopped', async () => {
    const user = userEvent.setup()
    server.episode = episodeDetails(anEpisode({ listening: stoppedAt(12 * MINUTE) }), { chapters: chaptersOf(3) })
    renderAt('/podcasts/episodes/old-pier', PAGES)

    const chapters = within(await screen.findByRole('region', { name: 'Chapters' }))
    expect(chapters.getByRole('button', { name: /^Part 2/ })).toHaveAttribute('aria-current', 'true')
    await user.click(chapters.getByRole('button', { name: /^Part 3/ }))
    expect(play).toHaveBeenLastCalledWith('old-pier', 1_200, 'episode')

    await user.click(screen.getByRole('button', { name: 'Continue' }))
    expect(play).toHaveBeenLastCalledWith('old-pier', undefined, 'episode')
  })

  it('tells no length where nobody knows one', async () => {
    server.episode = episodeDetails(anEpisode({ durationMs: null, hasFile: false }))
    renderAt('/podcasts/episodes/old-pier', PAGES)

    expect(await screen.findByText(dayText('2026-03-01', 'long'))).toBeInTheDocument()
    expect(screen.queryByText(/\bmin\b/)).toBeNull()
  })

  it('leads to its show', async () => {
    renderAt('/podcasts/episodes/old-pier', PAGES)

    expect(await screen.findByRole('link', { name: 'Harbour Talk' })).toHaveAttribute('href', '/podcasts/shows/harbour-talk')
    expect(screen.getByText('This episode has no notes.')).toBeInTheDocument()
  })
})
