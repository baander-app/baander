import { act, cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { Toaster } from '@/shared/components/ui/sonner'
import { pageOf, refusedWith, renderAt } from '../../../../../tests/pages'
import { aChoice, anEpisode, showDetails, subscriptionsOf } from '../../__tests__/fixtures'
import type { ShowChoice } from '../../api/types'
import { ShowPage } from '../ShowPage'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), put: vi.fn() },
  customInstance: vi.fn(async () => ({ data: [] })),
}))

const get = vi.mocked(AXIOS_INSTANCE.get)
const put = vi.mocked(AXIOS_INSTANCE.put)

const SHOW = '/api/podcasts/shows/harbour-talk'
const PAGES = [{ path: '/podcasts/shows/:showId', element: <><ShowPage /><Toaster /></> }]

/** What the server keeps for the member. */
let choice: ShowChoice

const openShow = () => renderAt('/podcasts/shows/harbour-talk', PAGES)
const messages = () => screen.findByRole('switch', { name: 'Tell me about new episodes' })

/** Runs what the server does, and lets the query client tell the page of it, which takes a task of its own. */
const after = (happen: () => void) => act(async () => {
  happen()
  await new Promise(resolve => setTimeout(resolve))
})

beforeEach(() => {
  choice = aChoice()
  get.mockImplementation(async (url) => {
    if (url === SHOW) return { data: { data: showDetails({ choice }) } }
    if (url === '/api/podcasts/subscriptions') return { data: { data: subscriptionsOf() } }
    return { data: pageOf([anEpisode()]) }
  })
  put.mockImplementation(async (_, body) => {
    choice = { ...choice, ...(body as Partial<ShowChoice>) }
    return { data: { data: choice } }
  })
})

afterEach(() => {
  cleanup()
  vi.clearAllMocks()
})

describe('messages about new episodes of a show', () => {
  it('are off at first, and turned on by keyboard and off by a press on the words', async () => {
    const user = userEvent.setup()
    openShow()
    const control = await messages()
    expect(control).not.toBeChecked()

    control.focus()
    await user.keyboard(' ')
    await waitFor(() => expect(choice.notify).toBe(true))
    expect(control).toBeChecked()
    expect(control).toHaveFocus()

    await user.click(screen.getByText('Tell me about new episodes'))
    await waitFor(() => expect(choice.notify).toBe(false))
    expect(control).not.toBeChecked()
    expect(put.mock.calls).toEqual([
      [`${SHOW}/messages`, { notify: true }],
      [`${SHOW}/messages`, { notify: false }],
    ])
  })

  it('end as the last of several quick presses left them', async () => {
    const saves: (() => void)[] = []
    put.mockImplementation((_, body) => new Promise((resolve) => {
      saves.push(() => {
        choice = { ...choice, ...(body as Partial<ShowChoice>) }
        resolve({ data: { data: choice } })
      })
    }))
    openShow()
    const control = await messages()

    fireEvent.click(control)
    fireEvent.click(control)
    expect(control).not.toBeChecked()
    await waitFor(() => expect(put).toHaveBeenCalledOnce())

    await after(saves[0])
    await waitFor(() => expect(put).toHaveBeenCalledTimes(2))
    expect(choice.notify).toBe(true)
    expect(control).not.toBeChecked()

    await after(saves[1])
    expect(put).toHaveBeenLastCalledWith(`${SHOW}/messages`, { notify: false })
    expect(choice.notify).toBe(false)
    expect(control).not.toBeChecked()
  })

  it('go back when the server refuses, with a sentence', async () => {
    const user = userEvent.setup()
    let refuse = () => {}
    put.mockReturnValue(new Promise((_, reject) => {
      refuse = () => reject(refusedWith(503, 'Not now'))
    }))
    openShow()
    const control = await messages()

    await user.click(control)
    expect(control).toBeChecked()
    await after(refuse)

    expect(await screen.findByText('Could not change the notifications of the show. Try again.')).toBeInTheDocument()
    expect(control).not.toBeChecked()
    expect(control).toBeEnabled()
  })

  it('show what was chosen elsewhere', async () => {
    const { client } = openShow()
    const control = await messages()

    choice = aChoice({ notify: true })
    await act(async () => client.invalidateQueries())

    await waitFor(() => expect(control).toBeChecked())
  })

  it('stay as they are when the answer about the order is the older one', async () => {
    const user = userEvent.setup()
    let answerOrder = () => {}
    const { client } = openShow()
    const control = await messages()
    put.mockReturnValueOnce(new Promise((resolve) => {
      answerOrder = () => resolve({ data: { data: aChoice({ oldestFirst: true }) } })
    }))

    await user.click(screen.getByRole('button', { name: 'Newest first' }))
    await user.click(await screen.findByRole('menuitemradio', { name: 'Oldest first' }))
    await user.click(control)
    await waitFor(() => expect(client.isMutating()).toBe(1))
    get.mockReturnValue(new Promise(() => undefined))
    await after(answerOrder)

    expect(screen.getByRole('button', { name: 'Oldest first' })).toBeInTheDocument()
    expect(control).toBeChecked()
  })
})
