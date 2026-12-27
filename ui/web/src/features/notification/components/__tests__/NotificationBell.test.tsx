import { act, cleanup, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { NotificationBell } from '../NotificationBell'

afterEach(() => {
  cleanup()
  vi.useRealTimers()
})

describe('the notification bell', () => {
  it.each([
    [0, 'Notifications', ''],
    [1, '1 unread notification', '1'],
    [12, '12 unread notifications', '12'],
    [120, '120 unread notifications', '99+'],
  ])('is named for %i unread, also in its tooltip', async (unread, name, shown) => {
    const user = userEvent.setup()
    render(<NotificationBell unread={unread} />)
    const bell = screen.getByRole('button', { name })
    expect(bell).toHaveTextContent(shown)

    await user.tab()

    expect(bell).toHaveFocus()
    expect(await screen.findByRole('tooltip', { name })).toBeInTheDocument()
  })

  it('shows the count before the bell, which stays at the right end', () => {
    render(<NotificationBell unread={12} />)
    const count = screen.getByText('12')
    expect(count.nextElementSibling?.querySelector('svg')).toBeInTheDocument()
    expect(count.nextElementSibling).toBe(screen.getByRole('button').lastElementChild)
  })

  it('shows a dot in place of the count where only the icon fits', () => {
    const { rerender } = render(<NotificationBell unread={3} iconOnly />)
    expect(screen.getByRole('button', { name: '3 unread notifications' })).toHaveTextContent('')
    expect(screen.getByTestId('unread-dot')).toBeInTheDocument()

    rerender(<NotificationBell unread={0} iconOnly />)
    expect(screen.queryByTestId('unread-dot')).toBeNull()
  })

  it('has no tooltip while its pane is open', async () => {
    const user = userEvent.setup()
    const { rerender } = render(<NotificationBell unread={0} onClick={vi.fn()} aria-expanded={false} />)
    await user.tab()
    expect(await screen.findByRole('tooltip')).toBeInTheDocument()

    rerender(<NotificationBell unread={0} onClick={vi.fn()} aria-expanded />)
    expect(screen.queryByRole('tooltip')).toBeNull()
  })

  it('has none after the pane closes when the pointer rested on it only while the pane was open', async () => {
    vi.useFakeTimers({ shouldAdvanceTime: true })
    const user = userEvent.setup({ advanceTimers: vi.advanceTimersByTime })
    const { rerender } = render(<NotificationBell unread={0} aria-expanded />)
    const bell = screen.getByRole('button', { name: 'Notifications' })
    await user.hover(bell)
    act(() => vi.advanceTimersByTime(1_000))
    await user.unhover(bell)

    rerender(<NotificationBell unread={0} aria-expanded={false} />)
    act(() => vi.advanceTimersByTime(1_000))

    expect(screen.queryByRole('tooltip')).toBeNull()

    await user.hover(bell)
    act(() => vi.advanceTimersByTime(1_000))
    expect(screen.getByRole('tooltip', { name: 'Notifications' })).toBeInTheDocument()
  })
})
