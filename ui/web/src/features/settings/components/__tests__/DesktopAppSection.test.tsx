import { cleanup, fireEvent, screen, waitFor } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { render } from '../../../../../tests/test-utils'
import { DesktopAppSection } from '../DesktopAppSection'

afterEach(() => {
  cleanup()
  vi.unstubAllGlobals()
})

function desktopApp(stored: boolean, saved: Promise<boolean> = Promise.resolve(true)) {
  const config = {
    getHardwareAcceleration: vi.fn().mockResolvedValue(stored),
    setHardwareAcceleration: vi.fn().mockReturnValue(saved),
  }
  vi.stubGlobal('BaanderElectron', { config })
  return config
}

describe('desktop app settings', () => {
  it('shows nothing in a browser', () => {
    const view = render(<DesktopAppSection />)

    expect(view.container).toBeEmptyDOMElement()
  })

  it('shows the stored hardware acceleration setting and saves a change for the next start', async () => {
    const config = desktopApp(true)
    render(<DesktopAppSection />)

    const control = screen.getByRole('switch', { name: 'Hardware acceleration' })
    await waitFor(() => expect(control).toBeChecked())
    expect(control).toHaveAccessibleDescription(/next time Bånder starts/)
    expect(control).toHaveAccessibleDescription(/HEVC video, downloads included, plays only with it on/)

    fireEvent.click(control)

    expect(config.setHardwareAcceleration).toHaveBeenCalledWith(false)
    await waitFor(() => expect(control).not.toBeChecked())
  })

  it('keeps the stored value when the change cannot be saved', async () => {
    desktopApp(false, Promise.resolve(false))
    render(<DesktopAppSection />)

    const control = screen.getByRole('switch', { name: 'Hardware acceleration' })
    await waitFor(() => expect(control).toBeEnabled())
    fireEvent.click(control)

    expect(await screen.findByRole('alert')).toHaveTextContent('Unable to save')
    expect(control).not.toBeChecked()
  })

  it('stays disabled and says so when the setting cannot be read', async () => {
    const config = desktopApp(true)
    config.getHardwareAcceleration.mockRejectedValue(new Error('IPC failed'))
    render(<DesktopAppSection />)

    expect(await screen.findByRole('alert')).toHaveTextContent('Unable to read')
    expect(screen.getByRole('switch', { name: 'Hardware acceleration' })).toBeDisabled()
  })
})
