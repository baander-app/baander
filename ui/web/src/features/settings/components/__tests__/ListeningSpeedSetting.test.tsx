import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { cleanup, render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { afterEach, beforeEach, expect, it, vi } from 'vitest'
import '@/shared/i18n'
import { ListeningSpeedSetting } from '../ListeningSpeedSetting'

const { index, save, reset } = vi.hoisted(() => ({ index: vi.fn(), save: vi.fn(), reset: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', async importOriginal => ({
  ...(await importOriginal<typeof import('@/shared/api-client/axios-instance')>()),
  customInstance: (url: string, { method, body }: { method: string; body?: string }) => {
    if (method === 'GET') return index()
    if (method === 'PUT') return save(url, JSON.parse(String(body)))
    return reset(url)
  },
}))

const stored = (value: number, choice: number | null) => ({ data: [{ key: 'spoken_audio.speed_percent', value, choice, resetValue: 100 }] })

function renderSetting() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  render(<QueryClientProvider client={client}><ListeningSpeedSetting /></QueryClientProvider>)
  return userEvent.setup()
}

beforeEach(() => {
  index.mockReset().mockResolvedValue(stored(100, null))
  save.mockReset().mockImplementation(async (_url, { value }) => ({ data: stored(value, value).data[0] }))
  reset.mockReset().mockResolvedValue({ data: stored(100, null).data[0] })
})

afterEach(cleanup)

it('shows the member\'s speed and keeps another one in percent', async () => {
  index.mockResolvedValueOnce(stored(125, 125))
  const user = renderSetting()
  await vi.waitFor(() => expect(screen.getByRole('button', { name: '1.25×' })).toHaveAttribute('aria-pressed', 'true'))

  await user.click(screen.getByRole('button', { name: 'Faster' }))
  expect(save).toHaveBeenCalledExactlyOnceWith('/api/user/settings/spoken_audio.speed_percent', { value: 130 })
})

it('goes back to the default', async () => {
  index.mockResolvedValueOnce(stored(150, 150))
  const user = renderSetting()
  await user.click(await screen.findByRole('button', { name: 'Reset to default' }))

  expect(reset).toHaveBeenCalledOnce()
})

it('says that the speed could not be loaded, and changes nothing then', async () => {
  index.mockRejectedValue(new Error('offline'))
  renderSetting()

  expect(await screen.findByRole('alert')).toHaveTextContent('Your speed could not be loaded.')
  expect(screen.getByRole('button', { name: 'Faster' })).toBeDisabled()
})
