import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { pageOf, renderAt } from '../../../../../tests/pages'
import {
  administeredEpisode,
  administeredShow,
  aFeed,
  anEpisode,
  aShow,
  dayText,
  episodeDetails,
  MINUTE,
  showDetails,
  stoppedAt,
} from '../../__tests__/fixtures'
import type { AdministeredEpisode, AdministeredShow, EpisodeDetail, Show, ShowDetail } from '../../api/types'
import { momentText } from '../../lib/podcast-text'
import { ShowsPage } from '../../pages/ShowsPage'
import { PodcastCorrectionProvider } from '../corrections/PodcastCorrectionProvider'
import { EpisodeDetailsPanel } from '../EpisodeDetailsPanel'
import { ShowDetailsPanel } from '../ShowDetailsPanel'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn(), post: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const patch = vi.mocked(AXIOS_INSTANCE.patch)
const post = vi.mocked(AXIOS_INSTANCE.post)
const initialAuth = useAuthStore.getState()

const server: {
  shows: Show[]
  show: ShowDetail
  administered: AdministeredShow
  episode: EpisodeDetail
  file: AdministeredEpisode
} = {
  shows: [],
  show: showDetails(),
  administered: administeredShow(),
  episode: episodeDetails(anEpisode()),
  file: administeredEpisode(),
}

async function answer(url: string) {
  switch (url) {
    case '/api/podcasts/shows': return pageOf(server.shows)
    case '/api/podcasts/shows/harbour-talk': return { data: server.show }
    case '/api/podcasts/episodes/old-pier': return { data: server.episode }
    case '/api/admin/podcasts/shows/harbour-talk': return { data: server.administered }
    default: return { data: server.file }
  }
}

const PAGES = [{
  path: '/podcasts/shows',
  element: (
    <PodcastCorrectionProvider>
      <main><ShowsPage /></main>
      <aside aria-label="Show"><ShowDetailsPanel showId="harbour-talk" /></aside>
      <aside aria-label="Episode"><EpisodeDetailsPanel episodeId="old-pier" /></aside>
    </PodcastCorrectionProvider>
  ),
}]

function signIn(...roles: string[]) {
  useAuthStore.setState({ user: { publicId: 'listener', roles } as unknown as typeof initialAuth.user })
}

async function renderPanels() {
  const user = userEvent.setup()
  renderAt('/podcasts/shows', PAGES)
  const show = within(screen.getByRole('complementary', { name: 'Show' }))
  const episode = within(screen.getByRole('complementary', { name: 'Episode' }))
  await show.findByRole('heading', { name: 'Harbour Talk' })
  await episode.findByRole('heading', { name: 'The old pier' })

  return { user, show, episode }
}

/** Opens a correction from the details with the keyboard alone. */
async function openCorrection(name: string) {
  const { user } = await renderPanels()
  const opener = screen.getByRole('button', { name })
  opener.focus()
  await user.keyboard('{Enter}')

  return { user, opener, dialog: within(await screen.findByRole('dialog', { name })) }
}

beforeEach(() => {
  Object.assign(server, {
    shows: [aShow()],
    show: showDetails(),
    administered: administeredShow({ folder: 'Podcasts/Harbour Talk' }),
    episode: episodeDetails(anEpisode()),
    file: administeredEpisode(),
  })
  get.mockImplementation(async url => ({ data: await answer(url) }))
  signIn('ROLE_USER', 'ROLE_ADMIN')
})

afterEach(() => {
  cleanup()
  vi.resetAllMocks()
  useAuthStore.setState(initialAuth, true)
})

describe('the details of a show and of an episode', () => {
  it('say what the episode belongs to, when it came out, and how far the member is', async () => {
    server.episode = episodeDetails(anEpisode({ season: 2, number: 7, listening: stoppedAt(18 * MINUTE) }), {
      description: 'Letters: https://baander.app/letters',
    })
    const { episode } = await renderPanels()

    expect(episode.getByRole('link', { name: 'Harbour Talk' })).toHaveAttribute('href', '/podcasts/shows/harbour-talk')
    expect(episode.getByText(`${dayText('2026-03-01', 'long')} · Season 2, episode 7 · 58 min · 40 min left`)).toBeInTheDocument()
    expect(episode.getByRole('link', { name: 'https://baander.app/letters' })).toHaveAttribute('rel', 'noopener noreferrer')
    expect(episode.getByRole('button', { name: 'Continue' })).toBeInTheDocument()
  })

  it('show an administrator the folder and the file, and that a date is uncertain', async () => {
    server.episode = episodeDetails(anEpisode({ publishedOn: null, year: 2026 }))
    server.file = administeredEpisode({ dateSource: 'file', publishedOn: '2026-12-01' })
    const { show, episode } = await renderPanels()

    expect(await show.findByText('Podcasts/Harbour Talk')).toBeInTheDocument()
    expect(await episode.findByText('Harbour Talk/2026-03-01 - The old pier.mp3')).toBeInTheDocument()
    expect(episode.getByText(/^Uncertain date/)).toBeInTheDocument()
    expect(episode.getByText('2026 · 58 min')).toBeInTheDocument()
  })

  it('show an administrator the address of the feed, its readings and what went wrong', async () => {
    const feed = aFeed({ failingSince: '2026-12-24T05:00:00Z', failure: 'refused' })
    server.show = showDetails({ feed: { isOwn: false, unansweredSince: '2026-12-24T05:00:00Z' } })
    server.administered = administeredShow({ folder: null, feed })
    const { show } = await renderPanels()

    const administration = within(show.getByRole('region', { name: 'Feed and corrections' }))
    expect(await administration.findByText(feed.address)).toBeInTheDocument()
    expect(administration.getByText(`Read last on ${momentText(feed.readAt!)}.`)).toBeInTheDocument()
    expect(administration.getByText(`Read next on ${momentText(feed.nextReadAt!)}.`)).toBeInTheDocument()
    expect(administration.getByText(`Fails since ${momentText(feed.failingSince!)}.`)).toBeInTheDocument()
    expect(administration.getByText(/^The publisher refused\./)).toBeInTheDocument()
  })

  it('tell an administrator that the file of an episode is not on the server', async () => {
    server.episode = episodeDetails(anEpisode({ durationMs: null, hasFile: false }))
    server.file = administeredEpisode({ condition: 'awaited', path: '', size: 0 })
    const { episode } = await renderPanels()

    expect(await episode.findByText(/^The file is not on the server/)).toBeInTheDocument()
    expect(episode.queryByText(/^0/)).toBeNull()
    expect(episode.getByText(dayText('2026-03-01', 'long'))).toBeInTheDocument()
  })

  it('show a member neither files nor corrections, and ask for none', async () => {
    signIn('ROLE_USER')
    const { user } = await renderPanels()

    expect(screen.queryByRole('button', { name: /^Correct/ })).toBeNull()
    expect(get.mock.calls.filter(([url]) => url.startsWith('/api/admin/'))).toEqual([])
    await user.pointer({ keys: '[MouseRight]', target: await screen.findByRole('article', { name: /^Harbour Talk/ }) })
    expect((await screen.findAllByRole('menuitem')).map(item => item.textContent)).toEqual(['Open'])
  })
})

describe('correcting podcasts', () => {
  it('sends the changed fields of a show, and gives the focus back', async () => {
    const { user, opener, dialog } = await openCorrection('Correct details')
    patch.mockResolvedValue({ data: null })

    await user.clear(await dialog.findByRole('textbox', { name: 'Author' }))
    await user.type(dialog.getByRole('textbox', { name: 'Title' }), ' Weekly{Enter}')

    await waitFor(() => expect(opener).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/podcasts/shows/harbour-talk', { title: 'Harbour Talk Weekly', author: null })
  })

  it('takes a date for an episode that has only the time of its file', async () => {
    server.file = administeredEpisode({ dateSource: 'file', publishedOn: '2026-12-01' })
    const { user, opener, dialog } = await openCorrection('Correct episode')
    patch.mockResolvedValue({ data: null })
    const date = await dialog.findByLabelText('Date')
    expect(date).toHaveValue('')
    expect(dialog.getByText(/^Uncertain date/)).toBeInTheDocument()

    await user.type(date, '2026-02-22')
    await user.type(dialog.getByRole('textbox', { name: 'Number' }), '7{Enter}')

    await waitFor(() => expect(opener).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/podcasts/episodes/old-pier', { date: '2026-02-22', number: 7 })
  })

  it('explains beside the field what it cannot send', async () => {
    const { user, dialog } = await openCorrection('Correct episode')
    const season = await dialog.findByRole('textbox', { name: 'Season' })

    await user.type(season, 'two')

    expect(season).toHaveAccessibleDescription('Write it in digits.')
    expect(dialog.getByRole('button', { name: 'Save' })).toBeDisabled()
  })

  it('sends the cover of a show as the picture that was chosen', async () => {
    URL.createObjectURL = vi.fn(() => 'blob:cover')
    URL.revokeObjectURL = vi.fn()
    const { user, dialog } = await openCorrection('Choose cover')
    post.mockResolvedValue({ data: null })
    const picture = new File(['picture'], 'cover.png', { type: 'image/png' })

    await user.upload(dialog.getByLabelText('Picture'), picture)
    await user.click(dialog.getByRole('button', { name: 'Save cover' }))

    await waitFor(() => expect(post).toHaveBeenCalledWith('/api/admin/podcasts/shows/harbour-talk/cover', expect.any(FormData)))
    expect((post.mock.calls[0][1] as FormData).get('cover')).toEqual(picture)
  })
})
