import { cleanup, fireEvent, screen } from '@testing-library/react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { SubtitleDefaults } from '../SubtitleDefaults'

const { language, forced, save, reset } = vi.hoisted(() => ({
  language: {
    isPending: false,
    isError: false,
    refetch: vi.fn(),
    data: { value: 'source', choice: null as string | null },
  },
  forced: {
    isPending: false,
    isError: false,
    refetch: vi.fn(),
    data: { value: false, choice: null as boolean | null },
  },
  save: { isPending: false, isError: false, error: null, mutate: vi.fn(), reset: vi.fn() },
  reset: { isPending: false, isError: false, error: null, mutate: vi.fn(), reset: vi.fn() },
}))

vi.mock('../../hooks/use-user-settings', () => ({
  useUserSetting: (key: string) => key === 'video.subtitle_language' ? language : forced,
  useSetUserSetting: () => save,
  useResetUserSetting: () => reset,
}))

afterEach(cleanup)
beforeEach(() => {
  vi.clearAllMocks()
  language.data = { value: 'source', choice: null }
  language.isError = false
  save.isError = false
})

describe('subtitle account defaults', () => {
  it('saves a language independently of the interface locale', () => {
    language.data = { value: 'en', choice: 'en' }
    render(<SubtitleDefaults />)
    fireEvent.change(screen.getByRole('textbox', { name: 'Subtitle language' }), { target: { value: 'eng-GB' } })
    fireEvent.click(screen.getByRole('button', { name: 'Save' }))
    expect(save.mutate).toHaveBeenCalledWith(
      { key: 'video.subtitle_language', data: { value: 'eng-GB' } },
      expect.objectContaining({ onSuccess: expect.any(Function) }),
    )
  })

  it('shows and resets an explicit language and saves forced-only separately', () => {
    language.data = { value: 'en', choice: 'en' }
    render(<SubtitleDefaults />)
    expect(screen.getByRole('textbox', { name: 'Subtitle language' })).toHaveValue('en')
    fireEvent.click(screen.getByRole('button', { name: 'Reset to source default' }))
    expect(reset.mutate).toHaveBeenCalledWith(
      { key: 'video.subtitle_language' },
      expect.objectContaining({ onSuccess: expect.any(Function) }),
    )
    fireEvent.click(screen.getByRole('switch', { name: 'Forced subtitles only' }))
    expect(save.mutate).toHaveBeenCalledWith({ key: 'video.subtitle_forced_only', data: { value: true } })
  })

  it('shows a failed save without replacing the saved setting', () => {
    save.isError = true
    render(<SubtitleDefaults />)
    expect(screen.getByRole('alert')).toHaveTextContent('Unable to save')
    expect(screen.getByRole('combobox', { name: 'Subtitle preference' })).toHaveTextContent('Follow video default')
  })
})
