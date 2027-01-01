import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { onlineManager } from '@tanstack/react-query'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { setAuthorityPending } from '@/shared/live/ownership'
import { LiveClientProvider, startLiveClient } from '../../../../../tests/live-updates/live-client'
import { refusedWith, renderAt } from '../../../../../tests/pages'
import { FakePush, installPush, serverKey } from '../../../../../tests/shared/push/push-fakes'
import { TestThemeProvider } from '../../../../../tests/TestThemeProvider'
import { setPushWish, wantsPush } from '../../push/push-wish'
import { BrowserPushSetting } from '../BrowserPushSetting'

/** The server: an answer for each request, or the error that it is refused with. */
const answers = vi.hoisted(() => new Map<string, unknown>())
const requests = vi.hoisted(() => [] as string[])

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: { get: vi.fn(), post: vi.fn() },
  customInstance: vi.fn(async (url: string, { method }: { method: string }) => {
    requests.push(`${method} ${url}`)
    const answer = answers.get(`${method} ${url}`)
    if (answer instanceof Error) throw answer
    return answer
  }),
}))
vi.mock('@/shared/lib/logger', () => ({ createLogger: () => ({ warn: vi.fn() }) }))

const NAME = 'Push notifications in this browser'
const DESCRIPTION = 'They arrive when Bånder is closed, too.'

let push: FakePush
let uninstall: () => void

beforeEach(() => {
  push = new FakePush()
  push.permission = 'default'
  uninstall = installPush(push)
  requests.length = 0
  answers.clear()
  answers.set('GET /api/push/key', { data: { publicKey: serverKey(1) } })
  answers.set('POST /api/push/subscribe', { status: 'subscribed' })
  useAuthStore.setState({
    isAuthenticated: true,
    principalSessionId: 'principal:1',
    user: { publicId: 'ghita', email: 'ghita@baander.app', name: 'Ghita Nørby', roles: ['ROLE_USER'] },
  })
})

afterEach(() => {
  cleanup()
  uninstall()
  localStorage.clear()
  Reflect.deleteProperty(navigator, 'standalone')
  useAuthStore.setState({ isAuthenticated: false, principalSessionId: null, user: null })
})

const show = () => renderAt('/', [{ path: '/', element: <BrowserPushSetting /> }])
const choice = () => screen.getByRole('switch', { name: NAME })

describe('the switch for push notifications in this browser', () => {
  it('asks for the permission only once it is pressed, here by keyboard', async () => {
    show()
    expect(choice()).not.toBeChecked()
    expect(choice()).toHaveAccessibleDescription(DESCRIPTION)
    await waitFor(() => expect(requests).toEqual(['GET /api/push/key']))
    expect(push.requestPermission).not.toHaveBeenCalled()

    await userEvent.tab()
    expect(choice()).toHaveFocus()
    await userEvent.keyboard(' ')
    expect(choice()).toBeChecked()

    await waitFor(() => expect(requests).toContain('POST /api/push/subscribe'))
    expect(push.requestPermission).toHaveBeenCalledOnce()
    await waitFor(() => expect(choice().closest('[aria-busy]')).toHaveAttribute('aria-busy', 'false'))
    expect(choice()).toBeChecked()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('asks within the press itself, as browsers want it', () => {
    show()
    fireEvent.click(choice())

    expect(push.requestPermission).toHaveBeenCalledOnce()
  })

  it('is off while the question is open, and takes another press', async () => {
    const answers: ((permission: NotificationPermission) => void)[] = []
    push.requestPermission.mockImplementation(() => new Promise(resolve => {
      answers.push(permission => {
        push.permission = permission
        resolve(permission)
      })
    }))
    show()
    await userEvent.click(choice())
    expect(choice()).not.toBeChecked()
    expect(choice()).toBeEnabled()
    await userEvent.click(choice())
    expect(push.requestPermission).toHaveBeenCalledTimes(2)
    expect(push.subscribe).not.toHaveBeenCalled()

    answers.forEach(answer => answer('granted'))
    await waitFor(() => expect(choice()).toBeChecked())
    await waitFor(() => expect(choice().closest('[aria-busy]')).toHaveAttribute('aria-busy', 'false'))
    expect(requests.filter(request => request === 'POST /api/push/subscribe')).toHaveLength(1)
  })

  it('goes back and says why when the member refuses', async () => {
    push.answer = 'denied'
    show()
    await userEvent.click(choice())

    await waitFor(() => expect(choice()).toBeDisabled())
    expect(choice()).not.toBeChecked()
    expect(choice()).toHaveAccessibleDescription('You have blocked notifications from Bånder in this browser. Allow them in the browser\'s settings for this site.')
    expect(requests).not.toContain('POST /api/push/subscribe')
  })

  it('goes back without a word when the member closes the question', async () => {
    push.answer = 'default'
    show()
    await userEvent.click(choice())

    await waitFor(() => expect(choice()).not.toBeChecked())
    expect(choice()).toBeEnabled()
    expect(choice()).toHaveAccessibleDescription(DESCRIPTION)
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it.each([
    ['the server does not know the push service', 422, 'Bånder does not know the push service of this browser.'],
    ['the server fails', 503, 'Could not turn on push notifications. Try again.'],
  ])('goes back and says it when %s', async (_, status, words) => {
    answers.set('POST /api/push/subscribe', refusedWith(status, 'Refused'))
    show()
    await userEvent.click(choice())

    expect(await screen.findByRole('alert')).toHaveTextContent(words)
    expect(choice()).not.toBeChecked()
    expect(choice()).toBeEnabled()

    answers.set('POST /api/push/subscribe', { status: 'subscribed' })
    await userEvent.click(choice())
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument())
    await waitFor(() => expect(wantsPush('ghita')).toBe(true))
    expect(choice()).toBeChecked()
  })

  it('turns them off', async () => {
    push.permission = 'granted'
    push.seed('ghita')
    setPushWish('ghita', true)
    show()
    expect(choice()).toBeChecked()
    await userEvent.click(choice())

    await waitFor(() => expect(requests).toContain('DELETE /api/push/subscribe'))
    expect(choice()).not.toBeChecked()
    expect(push.subscription).toBeNull()
  })

  it('turns them off while the connection is lost, when everything that asks the server waits', async () => {
    push.permission = 'granted'
    const subscription = push.seed('ghita')
    setPushWish('ghita', true)
    answers.set('DELETE /api/push/subscribe', refusedWith(503, 'No connection'))
    const live = startLiveClient(['notifications'])
    render(<LiveClientProvider live={live}><TestThemeProvider><BrowserPushSetting /></TestThemeProvider></LiveClientProvider>)
    act(() => onlineManager.setOnline(false))
    setAuthorityPending(true)
    await userEvent.click(choice())

    await waitFor(() => expect(subscription.unsubscribe).toHaveBeenCalledOnce())
    await waitFor(() => expect(choice()).not.toBeChecked())
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    setAuthorityPending(false)
    act(() => onlineManager.setOnline(true))
    live.release()
  })

  it('stays on and says it when they could not be turned off', async () => {
    push.permission = 'granted'
    push.seed('ghita').unsubscribe.mockRejectedValue(new Error('Refused'))
    setPushWish('ghita', true)
    answers.set('DELETE /api/push/subscribe', refusedWith(503, 'Not now'))
    show()
    await userEvent.click(choice())

    expect(await screen.findByRole('alert')).toHaveTextContent('Could not turn off push notifications. Try again.')
    expect(choice()).toBeChecked()
  })

  it('follows another tab, and a permission that was taken back in the browser', async () => {
    push.permission = 'granted'
    show()
    expect(choice()).not.toBeChecked()

    setPushWish('ghita', true)
    await waitFor(() => expect(choice()).toBeChecked())

    push.setPermission('denied')
    await waitFor(() => expect(choice()).toBeDisabled())
    expect(choice()).not.toBeChecked()

    push.permission = 'granted'
    document.dispatchEvent(new Event('visibilitychange'))
    await waitFor(() => expect(choice()).toBeChecked())
  })

  it('reads again when the settings open whether the server sends any', async () => {
    answers.set('GET /api/push/key', { data: { publicKey: null } })
    // With the live updates, which alone decide when a cached query is read again.
    const live = startLiveClient(['notifications'])
    const settings = (isOpen: boolean) => (
      <LiveClientProvider live={live}>
        <TestThemeProvider>{isOpen && <BrowserPushSetting />}</TestThemeProvider>
      </LiveClientProvider>
    )
    const { rerender } = render(settings(true))
    await waitFor(() => expect(choice()).toBeDisabled())
    rerender(settings(false))
    answers.set('GET /api/push/key', { data: { publicKey: serverKey(1) } })
    rerender(settings(true))

    await waitFor(() => expect(choice()).toBeEnabled())
    live.release()
  })
})

describe('a browser that cannot have push notifications', () => {
  async function expectObstacle(words: string) {
    await waitFor(() => expect(choice()).toHaveAccessibleDescription(words))
    expect(screen.getByRole('status')).toHaveTextContent(words)
    expect(choice()).toBeDisabled()
    expect(choice()).not.toBeChecked()
  }

  it('says that the server has turned them off, also to a member who wants them', async () => {
    push.permission = 'granted'
    setPushWish('ghita', true)
    answers.set('GET /api/push/key', { data: { publicKey: null } })
    show()

    await expectObstacle('Push notifications are turned off on this server.')
  })

  it('does not take a refusal of the key for that', async () => {
    answers.set('GET /api/push/key', refusedWith(403, 'Confirm your address first'))
    show()
    await waitFor(() => expect(requests).toEqual(['GET /api/push/key']))

    expect(choice()).toBeEnabled()
    expect(choice()).toHaveAccessibleDescription(DESCRIPTION)
  })

  it('learns at the press that the server has turned them off since', async () => {
    show()
    await waitFor(() => expect(requests).toEqual(['GET /api/push/key']))
    answers.set('GET /api/push/key', { data: { publicKey: null } })
    await userEvent.click(choice())

    await expectObstacle('Push notifications are turned off on this server.')
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
    expect(wantsPush('ghita')).toBe(false)
  })

  it('says that the browser has none, and asks the server nothing', async () => {
    Reflect.deleteProperty(globalThis, 'PushManager')
    show()

    await expectObstacle('This browser cannot show push notifications.')
    expect(requests).toEqual([])
  })

  it('leads the way to the Home Screen on an iPhone', async () => {
    Reflect.deleteProperty(globalThis, 'PushManager')
    Object.defineProperty(navigator, 'standalone', { configurable: true, value: false })
    show()

    await expectObstacle('On iPhone and iPad, push notifications need Bånder on the Home Screen. Open the share menu, choose “Add to Home Screen”, and open Bånder from there.')
  })
})
