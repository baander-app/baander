import { cleanup, fireEvent, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { AutoSkipIntroSetting } from '../AutoSkipIntroSetting'

const { setting, save, reset } = vi.hoisted(() => ({
  setting: {
    isPending: false, isError: false, refetch: vi.fn(),
    data: { key: 'video.auto_skip_intro', value: false, choice: null as boolean | null }
  },
  save: { isPending: false, error: null as Error | null, mutate: vi.fn(), reset: vi.fn() },
  reset: { isPending: false, error: null as Error | null, mutate: vi.fn(), reset: vi.fn() }
}))
vi.mock('../../hooks/use-user-settings', () => ({
  useUserSetting: () => setting,
  useSetUserSetting: () => save,
  useResetUserSetting: () => reset
}))
afterEach(cleanup)
beforeEach(() => {
  vi.clearAllMocks()
  setting.data.value = false
  setting.data.choice = null
  setting.isPending = false
  setting.isError = false
  save.error = null
  save.isPending = false
})

describe('automatic intro preference', () => {
  it('defaults off and saves the explicit opt-in', () => {
    render(<AutoSkipIntroSetting />)
    const control = screen.getByRole('switch', { name: 'Automatically skip intros' })
    expect(control).not.toBeChecked()
    fireEvent.click(control)
    expect(save.mutate).toHaveBeenCalledWith({ key: 'video.auto_skip_intro', data: { value: true } })
  })

  it('shows the persisted value and resets the choice', () => {
    setting.data.value = true
    setting.data.choice = true
    render(<AutoSkipIntroSetting />)
    expect(screen.getByRole('switch')).toBeChecked()
    fireEvent.click(screen.getByRole('button', { name: 'Reset to default' }))
    expect(reset.mutate).toHaveBeenCalledWith({ key: 'video.auto_skip_intro' })
  })

  it('keeps the saved value after a failed write and shows the failure', () => {
    save.error = new Error('Rejected')
    render(<AutoSkipIntroSetting />)
    expect(screen.getByRole('switch')).not.toBeChecked()
    expect(screen.getByRole('alert')).toHaveTextContent('Unable to save')
  })

  it('disables the control while loading and offers retry after a failed read', () => {
    setting.isPending = true
    const view = render(<AutoSkipIntroSetting />)
    expect(screen.getByRole('switch')).toBeDisabled()
    setting.isPending = false
    setting.isError = true
    view.rerender(<AutoSkipIntroSetting />)
    fireEvent.click(screen.getByRole('button', { name: 'Retry' }))
    expect(setting.refetch).toHaveBeenCalledOnce()
  })
})
