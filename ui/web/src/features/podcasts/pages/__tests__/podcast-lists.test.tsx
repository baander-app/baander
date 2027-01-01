import { act, cleanup, fireEvent, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { Toaster } from '@/shared/components/ui/sonner'
import { saveFile } from '@/shared/utils/save-file'
import { noticesGone } from '../../../../../tests/notices'
import { pageOf, refusedWith, renderAt } from '../../../../../tests/pages'
import { aFeed, anEpisode, aRefusedPodcast, aShow, subscriptionsOf } from '../../__tests__/fixtures'
import type { Episode, Show, Subscriptions } from '../../api/types'
import { PodcastsHomePage } from '../PodcastsHomePage'
import { ShowsPage } from '../ShowsPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn(), delete: vi.fn() },
  customInstance: vi.fn(async () => ({ data: [] })),
}))
vi.mock('@/features/player/services/spoken-controls', () => ({ playSpokenItem: vi.fn(), spokenControls: {} }))
vi.mock('@/shared/utils/save-file', () => ({ saveFile: vi.fn() }))

const get = vi.mocked(AXIOS_INSTANCE.get)
const post = vi.mocked(AXIOS_INSTANCE.post)
const end = vi.mocked(AXIOS_INSTANCE.delete)
const save = vi.mocked(saveFile)

const LIST_PATH = '/api/podcasts/subscriptions/list'
const OPML = new File(['<opml/>'], 'podcasts.opml', { type: 'text/x-opml' })
const TEA = aRefusedPodcast()
const WALKS = aRefusedPodcast({
  name: 'Walks of Ove Sprogøe',
  address: null,
  message: 'There is no podcast at this address.',
})
const PLACES = [['Podcasts', '/podcasts'], ['All shows', '/podcasts/shows']] as const

const server: { subscriptions: Subscriptions; episodes: Episode[]; shows: Show[] } = {
  subscriptions: subscriptionsOf(),
  episodes: [],
  shows: [],
}

const PAGES = [
  { path: '/podcasts', element: <><main><PodcastsHomePage /></main><Toaster /></> },
  { path: '/podcasts/shows', element: <><main><ShowsPage /></main><Toaster /></> },
]

async function answer(url: string) {
  if (url === '/api/podcasts/subscriptions') return { data: server.subscriptions }
  if (url === LIST_PATH) return new Blob(['<opml/>'])
  if (url === '/api/podcasts/shows') return pageOf(server.shows)
  return pageOf(url.startsWith('/api/user/') ? [] : server.episodes)
}

function leave(list: Partial<Subscriptions['list']>) {
  server.subscriptions = subscriptionsOf({ list: { waiting: 0, refused: [], ...list } })
}

/** The request stays on its way until the returned function answers it. */
function holdBack(request: typeof post | typeof end) {
  let resolve: (response: unknown) => void = () => undefined
  request.mockReturnValue(new Promise((done) => { resolve = done }))

  return (response: unknown) => act(async () => resolve(response))
}

beforeAll(() => {
  // Radix menus use pointer capture and scrolling, which jsdom lacks.
  Element.prototype.hasPointerCapture = () => false
  Element.prototype.releasePointerCapture = () => undefined
  Element.prototype.scrollIntoView = () => undefined
})

beforeEach(() => {
  Object.assign(server, { subscriptions: subscriptionsOf(), episodes: [anEpisode()], shows: [aShow()] })
  get.mockImplementation(async url => ({ data: await answer(url) }))
  vi.spyOn(Element.prototype, 'clientHeight', 'get').mockReturnValue(480)
})

afterEach(async () => {
  await noticesGone()
  cleanup()
  vi.restoreAllMocks()
  vi.resetAllMocks()
})

describe('bringing a list from another app', () => {
  async function openDialog() {
    const user = userEvent.setup()
    const { client } = renderAt('/podcasts', PAGES)
    const opener = await screen.findByRole('button', { name: 'Subscribe' })
    await user.click(opener)
    const dialog = within(await screen.findByRole('dialog', { name: 'Subscribe to a podcast' }))

    return {
      user,
      client,
      opener,
      dialog,
      button: dialog.getByRole('button', { name: 'Bring a list' }),
      input: dialog.getByLabelText<HTMLInputElement>('List of podcasts'),
    }
  }

  it('opens the file chooser with the keyboard', async () => {
    const { user, button, input } = await openDialog()
    const choose = vi.spyOn(input, 'click').mockImplementation(() => undefined)
    button.focus()
    await user.keyboard('{Enter}')

    expect(choose).toHaveBeenCalledOnce()
    expect(input).not.toBeVisible()
  })

  it('sends the file into the chosen library, closes the dialog and tells what comes of it', async () => {
    server.subscriptions = subscriptionsOf({
      libraries: [{ publicId: 'shelf', name: 'Family podcasts' }, { publicId: 'study', name: 'Podcasts of Ove Sprogøe' }],
    })
    post.mockImplementation(async () => {
      server.subscriptions = subscriptionsOf({ list: { waiting: 40, refused: [] } })
      return { status: 202, data: { data: { found: 42, known: 2, added: 40 } } }
    })
    const { user, opener, dialog, input } = await openDialog()
    await user.click(dialog.getByRole('combobox', { name: 'Library' }))
    await user.click(await screen.findByRole('option', { name: 'Podcasts of Ove Sprogøe' }))
    await user.upload(input, OPML)

    expect(await screen.findByText('Bånder adds 40 podcasts, which takes about 4 minutes. You need not wait here.')).toBeInTheDocument()
    expect(screen.queryByRole('dialog')).toBeNull()
    expect(await screen.findByText('40 podcasts of your list are still to come.')).toBeInTheDocument()
    await waitFor(() => expect(opener).toHaveFocus())
    expect(post).toHaveBeenCalledExactlyOnceWith(LIST_PATH, OPML, {
      params: { library: 'study' },
      headers: { 'Content-Type': 'application/octet-stream' },
    })
  })

  it('sends nothing else and stays open while the file is on its way', async () => {
    Object.assign(server, { episodes: [], shows: [] })
    const respond = holdBack(post)
    const { user, client, opener, dialog, button, input } = await openDialog()
    await user.type(dialog.getByRole('textbox'), 'https://media.baander.app/harbour-talk.xml')
    button.focus()
    await user.upload(input, OPML)
    const choose = vi.spyOn(input, 'click').mockImplementation(() => undefined)

    await waitFor(() => expect(button).toHaveAccessibleName('Bringing…'))
    button.focus()
    await user.keyboard('{Enter}{Escape}')
    await user.click(dialog.getByRole('button', { name: 'Close' }))
    await user.type(dialog.getByRole('textbox'), '{Enter}')
    expect(dialog.getByRole('button', { name: 'Subscribe' })).toBeDisabled()
    expect(dialog.getByRole('button', { name: 'Cancel' })).toBeDisabled()
    expect(button).toHaveAttribute('aria-disabled', 'true')
    expect(choose).not.toHaveBeenCalled()

    // The first show of an earlier list takes the button of the empty page away, and not the dialog.
    Object.assign(server, { episodes: [anEpisode()], shows: [aShow()] })
    await act(() => client.invalidateQueries())
    await waitFor(() => expect(opener).not.toBeInTheDocument())
    expect(button).toBeInTheDocument()
    expect(post).toHaveBeenCalledOnce()

    await respond({ status: 202, data: { data: { found: 1, known: 1, added: 0 } } })
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
    await waitFor(() => expect(screen.getByRole('heading', { name: 'Podcasts' })).toHaveFocus())
  })

  it('says below the button what the server refuses, and takes the same file again', async () => {
    const sentence = 'This is no list of podcasts. Look for an export as OPML in the other app.'
    post.mockRejectedValue(refusedWith(422, sentence))
    const { user, dialog, button, input } = await openDialog()
    button.focus()
    await user.upload(input, OPML)

    expect(await dialog.findByRole('alert')).toHaveTextContent(sentence)
    expect(button).toHaveAccessibleName('Bring a list')
    expect(button).toHaveAccessibleDescription(sentence)
    expect(input.value).toBe('')
    expect(dialog.getByRole('textbox')).toBeValid()

    await user.upload(input, OPML)
    await waitFor(() => expect(post).toHaveBeenCalledTimes(2))
  })

  it('says when the server does not answer', async () => {
    post.mockRejectedValue(new Error('offline'))
    const { user, dialog, input } = await openDialog()
    await user.upload(input, OPML)

    expect(await dialog.findByRole('alert')).toHaveTextContent('Bånder does not answer. Try again.')
  })

  it('does not send a file that is too large for a list', async () => {
    const { user, dialog, input } = await openDialog()
    await user.upload(input, new File([new Uint8Array(4 * 1024 * 1024 + 1)], 'film.xml', { type: 'text/xml' }))

    expect(dialog.getByRole('alert')).toHaveTextContent('This file is too large for a list of podcasts.')
    expect(post).not.toHaveBeenCalled()
  })

  it('waits while an address is on its way', async () => {
    holdBack(post)
    const { user, dialog, button } = await openDialog()
    await user.type(dialog.getByRole('textbox'), 'https://media.baander.app/harbour-talk.xml{Enter}')

    await waitFor(() => expect(button).toBeDisabled())
  })
})

describe('what is left of a list', () => {
  const regions = () => [...document.querySelectorAll('main span[aria-live="polite"]')].map(region => region.textContent)

  it.each(PLACES)('stands below the heading of %s in two lines without an icon', async (title, address) => {
    leave({ waiting: 32, refused: [TEA, WALKS, TEA] })
    renderAt(address, PAGES)

    expect(await screen.findByText('32 podcasts of your list are still to come.')).toBeVisible()
    expect(screen.getByText('3 podcasts of your list could not be added.')).toBeVisible()
    for (const name of ['Stop', 'Show them']) {
      const button = screen.getByRole('button', { name })
      expect(button.querySelector('svg')).toBeNull()
      expect(screen.getByRole('heading', { level: 1, name: title }).compareDocumentPosition(button))
        .toBe(Node.DOCUMENT_POSITION_FOLLOWING)
    }
  })

  it.each(PLACES)('leaves %s as it is when nothing is left', async (title, address) => {
    renderAt(address, PAGES)
    await screen.findByRole('button', { name: 'Subscribe' })

    expect(screen.getByRole('heading', { level: 1, name: title })).toBeInTheDocument()
    expect(screen.queryByText(/of your list/)).toBeNull()
  })

  it('shows on a page without podcasts, which keeps its sentence and its one button', async () => {
    Object.assign(server, { episodes: [], shows: [] })
    leave({ waiting: 1 })
    renderAt('/podcasts', PAGES)

    expect(await screen.findByText('1 podcast of your list is still to come.')).toBeInTheDocument()
    expect(await screen.findByText(/Subscribe to a podcast with its address\.$/)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Subscribe' })).toBeInTheDocument()
  })

  it('tells a screen reader the number as a line comes and goes, and not each one in between', async () => {
    const { client } = renderAt('/podcasts', PAGES)
    await screen.findByRole('button', { name: 'Subscribe' })
    expect(regions()).toEqual(['', ''])
    const read = async (list: Partial<Subscriptions['list']>) => {
      leave(list)
      await act(() => client.invalidateQueries())
    }

    await read({ waiting: 3 })
    await waitFor(() => expect(regions()).toEqual(['3 podcasts of your list are still to come.', '']))
    await read({ waiting: 2, refused: [TEA] })
    expect(await screen.findByText('2 podcasts of your list are still to come.')).toBeInTheDocument()
    expect(regions()).toEqual(['', '1 podcast of your list could not be added.'])
    await read({ refused: [TEA, WALKS] })
    expect(await screen.findByText('2 podcasts of your list could not be added.')).toBeInTheDocument()
    expect(regions()).toEqual(['0 podcasts of your list are still to come.', ''])
    await read({})
    await waitFor(() => expect(screen.queryByText(/could not be added/)).toBeNull())
    expect(regions()).toEqual(['0 podcasts of your list are still to come.', ''])
  })

  it('stops with one request for two presses, and gives the focus to the heading', async () => {
    leave({ waiting: 32 })
    const respond = holdBack(end)
    renderAt('/podcasts', PAGES)
    const button = await screen.findByRole('button', { name: 'Stop' })
    button.focus()
    fireEvent.click(button)
    fireEvent.click(button)
    await waitFor(() => expect(end).toHaveBeenCalledExactlyOnceWith(`${LIST_PATH}/waiting`))
    expect(button).toHaveFocus()

    leave({})
    await respond({ status: 204 })
    await waitFor(() => expect(button).not.toBeInTheDocument())
    expect(screen.getByRole('heading', { name: 'Podcasts' })).toHaveFocus()
  })

  it('goes on when the server could not stop, and says so', async () => {
    leave({ waiting: 32 })
    end.mockRejectedValue(new Error('offline'))
    const user = userEvent.setup()
    renderAt('/podcasts', PAGES)
    await user.click(await screen.findByRole('button', { name: 'Stop' }))

    expect(await screen.findByText('The list could not be stopped. Try again.')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Stop' })).toHaveFocus()
  })

  it('gives the focus to the heading when the button of the empty page goes with the first show', async () => {
    Object.assign(server, { episodes: [], shows: [] })
    const { client } = renderAt('/podcasts', PAGES)
    const button = await screen.findByRole('button', { name: 'Subscribe' })
    button.focus()
    Object.assign(server, { episodes: [anEpisode()], shows: [aShow()] })
    await act(() => client.invalidateQueries())

    await waitFor(() => expect(button).not.toBeInTheDocument())
    expect(screen.getByRole('heading', { name: 'Podcasts' })).toHaveFocus()
  })
})

describe('the podcasts that could not be added', () => {
  async function show(name = 'Show them') {
    const user = userEvent.setup()
    const { client } = renderAt('/podcasts/shows', PAGES)
    const opener = await screen.findByRole('button', { name })
    await user.click(opener)

    return { user, client, opener, dialog: within(await screen.findByRole('dialog', { name: 'Podcasts that could not be added' })) }
  }

  it('have their names and the messages of the server, and no address', async () => {
    leave({ refused: [TEA, WALKS] })
    const { user, opener, dialog } = await show()

    expect(dialog.getAllByRole('listitem').map(row => row.textContent)).toEqual([
      'Tea with Ghita NørbyNothing answered at this address.',
      'Walks of Ove SprogøeThere is no podcast at this address.',
    ])
    expect(screen.getByRole('dialog')).not.toHaveTextContent('media.baander.app')
    expect(dialog.getByRole('region', { name: 'Podcasts' })).toHaveFocus()

    await user.click(dialog.getAllByRole('button', { name: 'Close' })[0])
    await waitFor(() => expect(opener).toHaveFocus())
    expect(end).not.toHaveBeenCalled()
  })

  it('go with the note, which one request removes for two presses', async () => {
    leave({ refused: [TEA] })
    const respond = holdBack(end)
    const { client, dialog } = await show('Show it')
    const button = dialog.getByRole('button', { name: 'Remove this note' })
    fireEvent.click(button)
    fireEvent.click(button)
    await waitFor(() => expect(end).toHaveBeenCalledExactlyOnceWith(`${LIST_PATH}/refused`))

    leave({})
    await respond({ status: 204 })
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull())
    expect(screen.queryByText(/could not be added/)).toBeNull()
    await waitFor(() => expect(screen.getByRole('heading', { name: 'All shows' })).toHaveFocus())

    // The next one brings the line back, and not the dialog.
    leave({ refused: [WALKS] })
    await act(() => client.invalidateQueries())
    expect(await screen.findByRole('button', { name: 'Show it' })).toBeInTheDocument()
    expect(screen.queryByRole('dialog')).toBeNull()
  })

  it('stay when the note could not be removed', async () => {
    leave({ refused: [TEA] })
    end.mockRejectedValue(new Error('offline'))
    const { user, dialog } = await show('Show it')
    await user.click(dialog.getByRole('button', { name: 'Remove this note' }))

    expect(await screen.findByText('The note could not be removed. Try again.')).toBeInTheDocument()
    expect(dialog.getByRole('button', { name: 'Remove this note' })).toHaveFocus()
  })
})

describe('the heading of All shows', () => {
  it('has the button to subscribe, also while another order is read', async () => {
    renderAt('/podcasts/shows?sort=latest_desc', PAGES)
    get.mockImplementation(async url => (
      url === '/api/podcasts/shows' ? new Promise(() => undefined) : { data: await answer(url) }
    ))

    expect((await screen.findByRole('button', { name: 'Subscribe' })).closest('header'))
      .toContainElement(screen.getByRole('heading', { name: 'All shows' }))
  })

  it('offers no file to a member without a subscription', async () => {
    renderAt('/podcasts/shows', PAGES)
    await screen.findByRole('button', { name: 'Subscribe' })

    expect(screen.queryByRole('button', { name: 'Save my subscriptions' })).toBeNull()
  })

  it('saves the subscriptions once for two presses, also for a member who may subscribe no more', async () => {
    server.subscriptions = subscriptionsOf({ maySubscribe: false, subscriptions: [aFeed()] })
    renderAt('/podcasts/shows', PAGES)
    const button = await screen.findByRole('button', { name: 'Save my subscriptions' })
    fireEvent.click(button)
    fireEvent.click(button)

    await waitFor(() => expect(save).toHaveBeenCalledExactlyOnceWith(expect.any(Blob), 'podcasts.opml'))
    expect(get).toHaveBeenCalledWith(LIST_PATH, { responseType: 'blob' })
    expect(screen.queryByRole('button', { name: 'Subscribe' })).toBeNull()
  })

  it('says when the subscriptions could not be saved', async () => {
    server.subscriptions = subscriptionsOf({ subscriptions: [aFeed()] })
    get.mockImplementation(async (url) => {
      if (url === LIST_PATH) throw refusedWith(500, 'Internal error')
      return { data: await answer(url) }
    })
    const user = userEvent.setup()
    renderAt('/podcasts/shows', PAGES)
    await user.click(await screen.findByRole('button', { name: 'Save my subscriptions' }))

    expect(await screen.findByText('Your subscriptions could not be saved. Try again.')).toBeInTheDocument()
    expect(save).not.toHaveBeenCalled()
  })
})
