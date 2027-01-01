import { cleanup, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { Popover } from 'radix-ui'
import { afterEach, expect, it, vi } from 'vitest'
import { renderAt } from '../../../../../tests/pages'
import { useNotificationStore } from '../../stores/notification-store'
import { NotificationPopout } from '../NotificationPopout'
import { NotificationReader } from '../NotificationReader'

vi.mock('@/shared/api-client/axios-instance', () => ({
  AXIOS_INSTANCE: {
    get: vi.fn(async (url: string) => ({ data: url.endsWith('unread-count') ? { data: { count: 0 } } : { data: [], nextCursor: null } })),
  },
}))

function Bell() {
  const isOpen = useNotificationStore(state => state.isPopoutOpen)
  const setOpen = useNotificationStore(state => state.setPopoutOpen)

  return (
    <NotificationReader>
      <Popover.Root open={isOpen} onOpenChange={setOpen}>
        <Popover.Trigger>Bell</Popover.Trigger>
        <NotificationPopout />
      </Popover.Root>
    </NotificationReader>
  )
}

afterEach(() => {
  cleanup()
  useNotificationStore.getState().resetForPrincipal()
})

it('leads from its head to the settings of notifications, and leaves the focus to them', async () => {
  const { router } = renderAt('/', [{ path: '*', element: <Bell /> }])
  const bell = screen.getByRole('button', { name: 'Bell' })
  await userEvent.click(bell)
  await userEvent.click(await screen.findByRole('link', { name: 'Choose notifications' }))

  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument())
  expect(router.state.location).toMatchObject({ pathname: '/settings', hash: '#notifications' })
  expect(bell).not.toHaveFocus()

  await userEvent.click(bell)
  await screen.findByRole('dialog')
  await userEvent.keyboard('{Escape}')
  await waitFor(() => expect(bell).toHaveFocus())
})
