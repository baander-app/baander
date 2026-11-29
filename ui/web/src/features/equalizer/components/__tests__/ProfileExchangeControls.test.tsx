import { fireEvent, render, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { advanceAuthorization } from '@/shared/live/ownership'
import { ProfileExchangeControls } from '../ProfileExchangeControls'

function upload(text: string, name = 'Correction.txt'): void {
  const file = new File([text], name, { type: 'text/plain' })
  Object.defineProperty(file, 'text', { value: async () => text })
  fireEvent.change(screen.getByLabelText('Profile file'), { target: { files: [file] } })
}

afterEach(() => vi.restoreAllMocks())

describe('ProfileExchangeControls', () => {
  it('validates the entire file before calling create', async () => {
    const onImport = vi.fn()
    render(<ProfileExchangeControls profile={null} onImport={onImport} />)
    upload('Preamp: -3 dB\nFilter 1: ON PK Fc 100 Hz Gain 3 dB Q 1\nInclude: unsafe.txt')
    expect(await screen.findByRole('alert')).toHaveTextContent('Line 3:')
    expect(onImport).not.toHaveBeenCalled()
  })

  it('drops a selected file if ownership changes before the read completes', async () => {
    const onImport = vi.fn()
    const file = new File([], 'Desk.txt')
    let finishReading!: (text: string) => void
    const reading = new Promise<string>(resolve => { finishReading = resolve })
    Object.defineProperty(file, 'text', { value: () => reading })
    render(<ProfileExchangeControls profile={null} onImport={onImport} />)
    fireEvent.change(screen.getByLabelText('Profile file'), { target: { files: [file] } })
    advanceAuthorization()
    finishReading('Preamp: -3 dB')
    await waitFor(() => expect(screen.getByRole('button', { name: 'Import profile' })).toBeEnabled())
    expect(onImport).not.toHaveBeenCalled()
  })

  it('retains a server name conflict and permits another import', async () => {
    const onImport = vi.fn().mockRejectedValueOnce(new Error('A profile with this name already exists.')).mockResolvedValueOnce(undefined)
    render(<ProfileExchangeControls profile={null} onImport={onImport} />)
    upload('Preamp: -3 dB')
    expect(await screen.findByRole('alert')).toHaveTextContent('already exists')
    upload('Preamp: -4 dB', 'Other correction.txt')
    await waitFor(() => expect(onImport).toHaveBeenCalledTimes(2))
    expect(onImport.mock.calls[1][0]).toMatchObject({ name: 'Other correction', payload: { preampDb: -4 } })
    await waitFor(() => expect(screen.queryByRole('alert')).not.toBeInTheDocument())
  })

  it('writes the selected saved values into the downloadable document', async () => {
    let downloaded: Blob | undefined
    vi.stubGlobal('URL', {
      createObjectURL: (blob: Blob) => {
        downloaded = blob
        return 'blob:saved-profile'
      },
      revokeObjectURL: vi.fn(),
    })
    vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    render(<ProfileExchangeControls
      profile={{ publicId: 'saved', name: 'Saved values', icon: 'headphones', payload: { oldGain: -8 }, isDefault: false, sortOrder: 0, version: 1 }}
      onImport={vi.fn()}
    />)
    fireEvent.click(screen.getByRole('button', { name: 'Export Bånder' }))
    const contents = await new Promise<string>((resolve, reject) => {
      const reader = new FileReader()
      reader.onload = () => resolve(String(reader.result))
      reader.onerror = () => reject(reader.error)
      reader.readAsText(downloaded!)
    })
    expect(JSON.parse(contents)).toMatchObject({ name: 'Saved values', icon: 'headphones', settings: { oldGain: -8 } })
    vi.unstubAllGlobals()
  })

  it('exports the selected saved payload', () => {
    const createUrl = vi.fn().mockReturnValue('blob:profile')
    vi.stubGlobal('URL', { createObjectURL: createUrl, revokeObjectURL: vi.fn() })
    const click = vi.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(() => {})
    render(<ProfileExchangeControls
      profile={{ publicId: 'saved', name: 'Saved legacy', icon: 'custom', payload: { oldGain: 7 }, isDefault: false, sortOrder: 0, version: 1 }}
      onImport={vi.fn()}
    />)
    fireEvent.click(screen.getByRole('button', { name: 'Export Bånder' }))
    expect(createUrl).toHaveBeenCalledWith(expect.any(Blob))
    expect(click).toHaveBeenCalledOnce()
    vi.unstubAllGlobals()
  })
})
