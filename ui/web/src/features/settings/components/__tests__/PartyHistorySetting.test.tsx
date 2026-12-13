import { cleanup, fireEvent, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { PartyHistorySetting } from '../PartyHistorySetting'

const { setting, save, reset, requested } = vi.hoisted(() => ({
  setting: {
    isPending: false,
    isError: false,
    refetch: vi.fn(),
    data: {
      key: 'party.count_in_history',
      value: true,
      choice: null as boolean | null
    }
  },
  save: {
    isPending: false,
    error: null as Error | null,
    mutate: vi.fn(),
    reset: vi.fn()
  },
  reset: {
    isPending: false,
    error: null as Error | null,
    mutate: vi.fn(),
    reset: vi.fn()
  },
  requested: [] as string[]
}))

vi.mock('../../hooks/use-user-settings', () => ({
  useUserSetting: (key: string) => {
    requested.push(key)
    return setting
  },
  useSetUserSetting: () => save,
  useResetUserSetting: () => reset
}))

afterEach(cleanup)

beforeEach(() => {
  vi.clearAllMocks()
  requested.length = 0
  setting.data.value = true
  setting.data.choice = null
  setting.isPending = false
  setting.isError = false
  save.error = null
  save.isPending = false
})

describe('party history preference', () => {
  it('reads party.count_in_history, shows it on by default and writes the opt-out', () => {
    render(<PartyHistorySetting />)
    const control = screen.getByRole('switch', { name: 'Count party playback in history' })

    expect(requested).toContain('party.count_in_history')
    expect(control).toBeChecked()
    expect(control).toHaveAccessibleDescription(/Items outside your libraries are not recorded\./)

    fireEvent.click(control)

    expect(save.mutate).toHaveBeenCalledExactlyOnceWith({
      key: 'party.count_in_history',
      data: { value: false }
    })
  })

  it('shows a saved opt-out and resets it to the default', () => {
    setting.data.value = false
    setting.data.choice = false
    render(<PartyHistorySetting />)

    expect(screen.getByRole('switch')).not.toBeChecked()

    fireEvent.click(screen.getByRole('button', { name: 'Reset to default' }))

    expect(reset.mutate).toHaveBeenCalledExactlyOnceWith({ key: 'party.count_in_history' })
  })

  it('keeps the saved value after a failed write and says so', () => {
    save.error = new Error('Rejected')
    render(<PartyHistorySetting />)

    expect(screen.getByRole('switch')).toBeChecked()
    expect(screen.getByRole('alert')).toHaveTextContent('Your change was not saved. Try again.')
  })

  it('disables the control while loading and offers a retry after a failed read', () => {
    setting.isPending = true
    const view = render(<PartyHistorySetting />)

    expect(screen.getByRole('switch')).toBeDisabled()

    setting.isPending = false
    setting.isError = true
    view.rerender(<PartyHistorySetting />)

    expect(screen.getByRole('switch')).toBeDisabled()
    expect(screen.getByRole('alert')).toHaveTextContent('Your party history setting could not be loaded.')

    fireEvent.click(screen.getByRole('button', { name: 'Retry' }))

    expect(setting.refetch).toHaveBeenCalledOnce()
  })
})
