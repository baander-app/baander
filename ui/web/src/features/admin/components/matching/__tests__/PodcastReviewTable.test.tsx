import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { administeredEpisode } from '@/features/podcasts/__tests__/fixtures'
import type { EpisodeReview } from '@/features/podcasts/api/types'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { pageOf, refusedWith, renderAt } from '../../../../../../tests/pages'
import { PodcastReviewTable } from '../PodcastReviewTable'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), patch: vi.fn() },
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const patch = vi.mocked(AXIOS_INSTANCE.patch)

const uncertain: EpisodeReview = {
  episode: administeredEpisode({ dateSource: 'file', path: 'Harbour Talk/the old pier.mp3' }),
  reason: 'uncertain_date',
}
const damaged: EpisodeReview = {
  episode: administeredEpisode({ publicId: 'fog', title: 'Fog', path: 'Harbour Talk/fog.mp3', condition: 'damaged' }),
  reason: 'damaged',
}

function serve(reviews: EpisodeReview[]) {
  get.mockImplementation(async url => ({
    data: url === '/api/admin/podcasts/review' ? pageOf(reviews) : { data: uncertain.episode },
  }))
}

function mount() {
  renderAt('/', [{ path: '/', element: <PodcastReviewTable /> }])
  return userEvent.setup()
}

beforeEach(() => serve([uncertain, damaged]))

afterEach(() => {
  cleanup()
  vi.resetAllMocks()
})

describe('the review of podcast libraries', () => {
  it('gives the reason of each episode, and a correction only where one helps', async () => {
    mount()

    const [, first, second] = within(await screen.findByRole('table', { name: 'Podcast reviews' })).getAllByRole('row')
    expect(within(first).getAllByRole('cell').map(cell => cell.textContent))
      .toEqual(['The old pierHarbour TalkHarbour Talk/the old pier.mp3', 'Only the time of the file tells the date', 'Correct'])
    expect(within(second).getAllByRole('cell').map(cell => cell.textContent))
      .toEqual(['FogHarbour TalkHarbour Talk/fog.mp3', 'File is damaged. Replace it and scan again', ''])
  })

  it('takes an episode with a date off the list, and keeps the focus when its row is gone', async () => {
    const user = mount()
    patch.mockImplementation(async () => {
      serve([damaged])
      return { data: null }
    })
    await user.click(await screen.findByRole('button', { name: `Correct ${uncertain.episode.path}` }))
    const dialog = within(await screen.findByRole('dialog', { name: 'Correct episode' }))

    await user.type(await dialog.findByLabelText('Date'), '2026-02-22')
    await user.click(dialog.getByRole('button', { name: 'Save' }))

    await waitFor(() => expect(screen.getByRole('heading', { name: 'Podcast reviews' })).toHaveFocus())
    expect(patch).toHaveBeenCalledWith('/api/admin/podcasts/episodes/old-pier', { date: '2026-02-22' })
    expect(screen.queryByText(uncertain.episode.path)).toBeNull()
  })

  it('says when nothing needs review, and when the list could not be loaded', async () => {
    serve([])
    get.mockRejectedValueOnce(refusedWith(404, 'Not found'))
    const user = mount()
    expect(await screen.findByRole('alert')).toHaveTextContent('Podcast reviews could not be loaded.')

    await user.click(screen.getByRole('button', { name: 'Retry podcast reviews' }))

    expect(await screen.findByText('No podcast episode needs review.')).toBeInTheDocument()
  })
})
