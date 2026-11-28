import { cleanup, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../../tests/test-utils'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { IntroAnalysisPanel } from '../IntroAnalysisPanel'
import type { IntroPlacement } from '../../../api/intro-admin-api'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn(), post: vi.fn() },
}))
const access = vi.hoisted(() => ({ admin: true }))
vi.mock('@/features/auth/hooks/use-admin-check', () => ({
  useIsAdmin: () => access.admin,
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)
const post = vi.mocked(AXIOS_INSTANCE.post)
const prefix = '/api/admin/library/library-1'
const settings = { enabled: false, seasons: [{ seasonId: 'ssssssssssssssssssss1', seasonNumber: 1, seriesTitle: 'Series' }] }
let episodes: IntroPlacement[]
let failSave: boolean

function mount(type: 'tv_show' | 'movie' = 'tv_show') {
  const client = new QueryClient({
    defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
  })
  return render(
    <QueryClientProvider client={client}>
      <IntroAnalysisPanel libraryId="library-1" libraryType={type} />
    </QueryClientProvider>,
  )
}

beforeEach(() => {
  access.admin = true
  settings.enabled = false
  failSave = false
  episodes = [{
    placementId: 'pppppppppppppppppppp1',
    episodeId: 'eeeeeeeeeeeeeeeeeeee1',
    episodeNumber: 1,
    episodeTitle: 'Pilot',
    videoFileId: 'vvvvvvvvvvvvvvvvvvvv1',
    filePath: '/tv/Series/Pilot.mkv',
    startSeconds: 10,
    endSeconds: 50,
    source: 'chapter',
    noIntro: false,
  }, {
    placementId: 'pppppppppppppppppppp2',
    episodeId: 'eeeeeeeeeeeeeeeeeeee1',
    episodeNumber: 1,
    episodeTitle: 'Pilot',
    videoFileId: 'vvvvvvvvvvvvvvvvvvvv2',
    filePath: '/tv/Series/Pilot-alternate.mkv',
    startSeconds: null,
    endSeconds: null,
    source: null,
    noIntro: false,
  }]
  get.mockImplementation(async url => {
    if (url === `${prefix}/intro-analysis`) return { data: { data: { ...settings } } }
    if (url === `${prefix}/season/ssssssssssssssssssss1/intro`) return { data: { data: { episodes: [...episodes] } } }
    throw new Error(`Unexpected GET ${url}`)
  })
  put.mockImplementation(async (url, body) => {
    if (failSave) throw new Error('Unavailable')
    if (url === `${prefix}/intro-analysis`) {
      settings.enabled = (body as { enabled: boolean }).enabled
      return { data: { data: { ...settings } } }
    }
    const index = episodes.findIndex(item => url === `${prefix}/season/ssssssssssssssssssss1/intro/${item.episodeId}/placements/${item.placementId}`)
    if (index < 0) throw new Error(`Unexpected PUT ${url}`)
    const correction = body as { noIntro: boolean; startSeconds?: number; endSeconds?: number }
    episodes[index] = {
      ...episodes[index],
      source: 'manual',
      noIntro: correction.noIntro,
      startSeconds: correction.startSeconds ?? null,
      endSeconds: correction.endSeconds ?? null,
    }
    return { data: { data: episodes[index] } }
  })
  post.mockResolvedValue({ data: { data: { queued: true } } })
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('TV intro administration', () => {
  it('does not issue admin reads for members or movie libraries', () => {
    access.admin = false
    const member = mount()
    expect(get).not.toHaveBeenCalled()
    member.unmount()
    access.admin = true
    mount('movie')
    expect(get).not.toHaveBeenCalled()
  })

  it('starts disabled, keeps corrections available, and queues the selected season after enabling', async () => {
    const user = userEvent.setup()
    mount()
    const toggle = await screen.findByRole('checkbox', { name: 'Analyze intros in this library' })
    expect(toggle).not.toBeChecked()
    expect(await screen.findByRole('button', { name: 'Analyze this season again' })).toBeDisabled()
    expect(await screen.findAllByRole('button', { name: /Edit intro for episode/ })).toHaveLength(2)
    await user.click(toggle)
    await waitFor(() => expect(screen.getByRole('button', { name: 'Analyze this season again' })).toBeEnabled())
    await user.click(screen.getByRole('button', { name: 'Analyze this season again' }))
    expect(await screen.findByText('Season analysis queued.')).toBeInTheDocument()
    expect(put).toHaveBeenCalledWith(`${prefix}/intro-analysis`, { enabled: true })
    expect(post).toHaveBeenCalledWith(`${prefix}/season/ssssssssssssssssssss1/intro/analyze`)
  })

  it('edits only the selected edition and distinguishes a veto from an unverified result', async () => {
    const user = userEvent.setup()
    mount()
    expect(await screen.findByText('No verified intro yet')).toBeInTheDocument()
    await user.click(await screen.findByRole('button', { name: 'Edit intro for episode 1, /tv/Series/Pilot-alternate.mkv' }))
    const dialog = screen.getByRole('dialog')
    expect(within(dialog).getByText('/tv/Series/Pilot-alternate.mkv')).toBeInTheDocument()
    await user.click(within(dialog).getByRole('checkbox', { name: 'No intro in this edition' }))
    await user.click(within(dialog).getByRole('button', { name: 'Save intro' }))
    expect(await screen.findByText('No intro — manual decision')).toBeInTheDocument()
    expect(screen.getAllByText('10–50 seconds · Chapter').length).toBeGreaterThan(0)
    expect(put).toHaveBeenCalledWith(`${prefix}/season/ssssssssssssssssssss1/intro/eeeeeeeeeeeeeeeeeeee1/placements/pppppppppppppppppppp2`, { noIntro: true })
  })

  it('saves a shortened interval without changing the alternate edition', async () => {
    const user = userEvent.setup()
    mount()
    await user.click(await screen.findByRole('button', { name: 'Edit intro for episode 1, /tv/Series/Pilot.mkv' }))
    const end = screen.getByRole('spinbutton', { name: 'End in file seconds' })
    await user.clear(end)
    await user.type(end, '35.5')
    await user.click(screen.getByRole('button', { name: 'Save intro' }))
    expect(await screen.findByText('10–35.5 seconds · Manual correction')).toBeInTheDocument()
    expect(screen.getByText('No verified intro yet')).toBeInTheDocument()
    expect(put).toHaveBeenCalledWith(`${prefix}/season/ssssssssssssssssssss1/intro/eeeeeeeeeeeeeeeeeeee1/placements/pppppppppppppppppppp1`, {
      noIntro: false,
      startSeconds: 10,
      endSeconds: 35.5,
    })
  })

  it('rejects reversed offsets and restores persisted boundaries after a failed save', async () => {
    const user = userEvent.setup()
    mount()
    await user.click(await screen.findByRole('button', { name: 'Edit intro for episode 1, /tv/Series/Pilot.mkv' }))
    const start = screen.getByRole('spinbutton', { name: 'Start in file seconds' })
    const end = screen.getByRole('spinbutton', { name: 'End in file seconds' })
    await user.clear(end)
    await user.type(end, '5')
    expect(screen.getByRole('button', { name: 'Save intro' })).toBeDisabled()
    await user.clear(end)
    await user.type(end, '40')
    failSave = true
    await user.click(screen.getByRole('button', { name: 'Save intro' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not save the intro')
    expect(start).toHaveValue(10)
    expect(end).toHaveValue(50)
    expect(screen.getAllByText('10–50 seconds · Chapter').length).toBeGreaterThan(0)
  })

  it('keeps the saved toggle and offers retry after a settings read failure', async () => {
    get.mockRejectedValueOnce(new Error('Unavailable'))
    const user = userEvent.setup()
    mount()
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not load intro settings')
    await user.click(screen.getByRole('button', { name: 'Retry intro settings' }))
    const toggle = await screen.findByRole('checkbox', { name: 'Analyze intros in this library' })
    failSave = true
    await user.click(toggle)
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not save the analysis setting')
    expect(toggle).not.toBeChecked()
  })

  it('reloads a concurrent correction after a rejected save and retries with its persisted values', async () => {
    const user = userEvent.setup()
    mount()
    await user.click(await screen.findByRole('button', { name: 'Edit intro for episode 1, /tv/Series/Pilot.mkv' }))
    const end = screen.getByRole('spinbutton', { name: 'End in file seconds' })
    await user.clear(end)
    await user.type(end, '40')
    put.mockImplementationOnce(async () => {
      episodes[0] = { ...episodes[0], startSeconds: 12, endSeconds: 32, source: 'manual' }
      throw new Error('Concurrent write failed')
    })

    await user.click(screen.getByRole('button', { name: 'Save intro' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not save the intro')
    expect(screen.getByRole('spinbutton', { name: 'Start in file seconds' })).toHaveValue(12)
    expect(end).toHaveValue(32)
    expect(within(screen.getByRole('dialog')).getByText('12–32 seconds · Manual correction')).toBeInTheDocument()

    await user.click(screen.getByRole('button', { name: 'Save intro' }))
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
    expect(put).toHaveBeenLastCalledWith(`${prefix}/season/ssssssssssssssssssss1/intro/eeeeeeeeeeeeeeeeeeee1/placements/pppppppppppppppppppp1`, {
      noIntro: false,
      startSeconds: 12,
      endSeconds: 32,
    })
  })

  it('blocks editing when reloading persisted values fails and offers a retry', async () => {
    const user = userEvent.setup()
    mount()
    await user.click(await screen.findByRole('button', { name: 'Edit intro for episode 1, /tv/Series/Pilot.mkv' }))
    failSave = true
    get.mockRejectedValueOnce(new Error('Unavailable'))

    await user.click(screen.getByRole('button', { name: 'Save intro' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not reload the saved intro')
    expect(screen.getByRole('button', { name: 'Save intro' })).toBeDisabled()
    expect(screen.getByRole('spinbutton', { name: 'End in file seconds' })).toBeDisabled()

    episodes[0] = { ...episodes[0], noIntro: true, startSeconds: null, endSeconds: null, source: 'manual' }
    await user.click(screen.getByRole('button', { name: 'Retry saved intro' }))
    await waitFor(() => expect(screen.getByRole('checkbox', { name: 'No intro in this edition' })).toBeChecked())
    expect(screen.getByRole('button', { name: 'Save intro' })).toBeEnabled()
  })

  it('blocks resubmission when the selected edition was removed before a failed save', async () => {
    const user = userEvent.setup()
    mount()
    await user.click(await screen.findByRole('button', { name: 'Edit intro for episode 1, /tv/Series/Pilot.mkv' }))
    put.mockImplementationOnce(async () => {
      episodes = episodes.filter(item => item.placementId !== 'pppppppppppppppppppp1')
      throw new Error('Edition removed')
    })

    await user.click(screen.getByRole('button', { name: 'Save intro' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('This episode is no longer linked to that file edition')
    expect(screen.getByRole('button', { name: 'Save intro' })).toBeDisabled()
    expect(screen.getByRole('button', { name: 'Cancel' })).toBeEnabled()
  })
})
