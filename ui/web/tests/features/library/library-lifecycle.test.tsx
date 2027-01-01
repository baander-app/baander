import type { ReactNode } from 'react'
import { ThemeProvider } from 'styled-components'
import { act, fireEvent, render, renderHook, screen, waitFor } from '@testing-library/react'
import { expect, it, vi } from 'vitest'
import { resolveTheme } from '@/shared/theme/resolve-theme'
import {
  CreateLibraryDialog,
  EditLibraryDialog,
  ScanLibraryDialog,
} from '@/features/library/components/LibraryDialogs'
import { usePathValidation } from '@/features/library/hooks/use-path-validation'
import { advanceAuthorization } from '@/shared/live/ownership'
import { validatePath, type Library } from '@/features/library/api/library-api'

vi.mock('@/features/library/api/library-api', () => ({
  LIBRARY_TYPES: ['music', 'movie'],
  LIBRARY_TYPE_LABELS: { music: 'Music', movie: 'Movie' },
  validatePath: vi.fn(),
}))

type ValidationResult = Awaited<ReturnType<typeof validatePath>>

function wrapper({ children }: { children: ReactNode }) {
  return (
    <ThemeProvider theme={resolveTheme('dark', 'violet')}>
      {children}
    </ThemeProvider>
  )
}

const library: Library = {
  publicId: 'library-a',
  name: 'Music',
  slug: 'music',
  path: '/music',
  type: 'music',
  kept: false,
  sortOrder: 2,
  lastScan: null,
  scanStatus: null,
  createdAt: '',
  updatedAt: '',
}

it('discards create drafts when closed and initializes the next opening cleanly', () => {
  const props = {
    onClose: vi.fn(),
    onSubmit: vi.fn(),
    isPending: false,
  }
  const { rerender } = render(
    <CreateLibraryDialog open {...props} />,
    { wrapper },
  )

  fireEvent.change(screen.getByPlaceholderText('My Music'), {
    target: { value: 'Old draft' },
  })
  rerender(<CreateLibraryDialog open={false} {...props} />)
  rerender(<CreateLibraryDialog open {...props} />)

  expect(screen.getByPlaceholderText('My Music')).toHaveValue('')
})

it('owns edit drafts and scan options by the selected library', () => {
  const props = {
    onClose: vi.fn(),
    onSubmit: vi.fn(),
    isPending: false,
  }
  const { rerender, unmount } = render(
    <EditLibraryDialog library={library} {...props} />,
    { wrapper },
  )

  fireEvent.change(screen.getByRole('textbox'), {
    target: { value: 'Draft' },
  })
  const next = {
    ...library,
    publicId: 'library-b',
    name: 'Movies',
    sortOrder: 5,
  }
  rerender(<EditLibraryDialog library={next} {...props} />)

  expect(screen.getByRole('textbox')).toHaveValue('Movies')
  expect(screen.getByRole('spinbutton')).toHaveValue(5)

  unmount()
  const scan = render(
    <ScanLibraryDialog
      library={library}
      onClose={props.onClose}
      onConfirm={vi.fn()}
      isPending={false}
    />,
    { wrapper },
  )

  fireEvent.click(screen.getByRole('checkbox'))
  scan.rerender(
    <ScanLibraryDialog
      library={next}
      onClose={props.onClose}
      onConfirm={vi.fn()}
      isPending={false}
    />,
  )

  expect(screen.getByRole('checkbox')).not.toBeChecked()
})

it('ignores validation replies after path reset or a newer request', async () => {
  let release!: (value: ValidationResult) => void
  vi.mocked(validatePath)
    .mockReturnValueOnce(new Promise((resolve) => {
      release = resolve
    }))
    .mockResolvedValue({
      valid: true,
      error: null,
      resolvedPath: '/new',
    })
  const { result } = renderHook(() => usePathValidation())
  let first!: Promise<void>

  act(() => {
    first = result.current.validate('/old')
  })
  await waitFor(() => expect(validatePath).toHaveBeenCalledWith('/old'))
  act(() => result.current.reset())
  await act(async () => {
    await result.current.validate('/new')
  })
  await act(async () => {
    release({
      valid: false,
      error: 'Old path',
      resolvedPath: null,
    })
    await first
  })

  expect(result.current.result).toEqual({
    valid: true,
    error: null,
    resolvedPath: '/new',
  })
  expect(result.current.isValidating).toBe(false)
})

it('clears validation state on authorization change without letting an old reply finish a newer request', async () => {
  const pending = new Map<string, (value: ValidationResult) => void>()
  vi.mocked(validatePath).mockImplementation(path => new Promise(resolve => {
    pending.set(path, resolve)
  }))
  const { result, unmount } = renderHook(() => usePathValidation())
  let first!: Promise<void>
  act(() => {
    first = result.current.validate('/old-authorization')
  })
  await waitFor(() => expect(pending.has('/old-authorization')).toBe(true))
  expect(result.current.isValidating).toBe(true)

  act(() => advanceAuthorization())
  expect(result.current.isValidating).toBe(false)
  expect(result.current.result).toBeNull()

  let current!: Promise<void>
  act(() => {
    current = result.current.validate('/current-authorization')
  })
  await waitFor(() => expect(pending.has('/current-authorization')).toBe(true))
  await act(async () => {
    pending.get('/old-authorization')!({ valid: true, error: null, resolvedPath: '/old' })
    await first
  })
  expect(result.current.isValidating).toBe(true)
  expect(result.current.result).toBeNull()

  await act(async () => {
    pending.get('/current-authorization')!({ valid: true, error: null, resolvedPath: '/current' })
    await current
  })
  expect(result.current.isValidating).toBe(false)
  expect(result.current.result?.resolvedPath).toBe('/current')
  act(() => advanceAuthorization())
  expect(result.current.result).toBeNull()
  unmount()
  act(() => advanceAuthorization())
})

it('preserves library text across remote conflicts and disables unavailable saves', () => {
  const props = { onClose: vi.fn(), onSubmit: vi.fn(), isPending: false }
  const { rerender } = render(<EditLibraryDialog library={library} {...props} />, { wrapper })
  fireEvent.change(screen.getByRole('textbox'), { target: { value: 'My draft' } })
  rerender(<EditLibraryDialog library={{ ...library, name: 'Remote name' }} {...props} />)
  expect(screen.getByRole('textbox')).toHaveValue('My draft')
  expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled()
  fireEvent.click(screen.getByRole('button', { name: 'Keep my changes' }))
  expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled()
  rerender(<EditLibraryDialog library={library} unavailable {...props} />)
  expect(screen.getByRole('textbox')).toHaveValue('My draft')
  expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled()
})

it('retains edits made during a library save and purges server fields on authority loss', async () => {
  let finish!: () => void
  const onSubmit = vi.fn(() => new Promise<void>(resolve => { finish = resolve }))
  render(<EditLibraryDialog library={library} onClose={vi.fn()} onSubmit={onSubmit} isPending={false} />, { wrapper })
  fireEvent.change(screen.getByRole('textbox'), { target: { value: 'Submitted' } })
  fireEvent.click(screen.getByRole('button', { name: 'Save' }))
  fireEvent.change(screen.getByRole('textbox'), { target: { value: 'Newer text' } })
  await act(async () => { finish() })
  expect(screen.getByRole('textbox')).toHaveValue('Newer text')
  expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled()
  act(() => { advanceAuthorization() })
  expect(screen.getByRole('textbox')).toHaveValue('Newer text')
  expect(screen.getByRole('spinbutton')).toHaveValue(0)
  expect(screen.queryByText('/music')).not.toBeInTheDocument()
  expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled()
})
