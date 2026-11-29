import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { act, fireEvent, screen, waitFor } from '@testing-library/react'
import { render } from '../../../../../tests/test-utils'
import userEvent from '@testing-library/user-event'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import { OutputAssignmentsPanel } from '../OutputAssignmentsPanel'
import { useEqOutputsStore } from '../../stores/eq-outputs-store'

const mocks = vi.hoisted(() => ({ save: vi.fn(), remove: vi.fn() }))
vi.mock('@/features/auth/stores/auth-store', () => {
  const state = { principalSessionId: 'principal', user: { publicId: 'account' } }
  return { useAuthStore: Object.assign((selector: (value: typeof state) => unknown) => selector(state), { getState: () => state }) }
})
vi.mock('../../hooks/use-output-assignments', () => ({ outputAssignmentsQueryKey: (principal: string) => ['outputs', principal] }))
vi.mock('../../api/output-assignments-api', () => ({ saveOutputAssignment: mocks.save, deleteOutputAssignment: mocks.remove }))
vi.mock('../../services/output-selection', () => ({ chooseAvailableOutput: vi.fn(), chooseBrowserOutput: vi.fn(), selectNamedOutput: vi.fn(), rebindSelectedOutput: vi.fn() }))
vi.mock('../../stores/eq-profiles-store', () => {
  const state = { profiles: [{ publicId: 'profile', name: 'Headphone correction', deviceId: 'legacy-token' }] }
  return { useEqProfilesStore: (selector: (value: typeof state) => unknown) => selector(state) }
})

beforeEach(() => {
  vi.clearAllMocks()
  mocks.save.mockResolvedValue(undefined)
  mocks.remove.mockResolvedValue(undefined)
  useEqOutputsStore.getState().reset()
  useEqOutputsStore.getState().setAccountData([
    { publicId: 'device', deviceId: 'installation', name: 'Office' },
    { publicId: 'remote', deviceId: 'other-installation', name: 'Laptop' },
  ], 'device', [])
  useEqOutputsStore.getState().selectOutput({ key: 'stable-output', kind: 'manual', label: 'Headphones' })
})

function setup() {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  return render(<QueryClientProvider client={client}><OutputAssignmentsPanel /></QueryClientProvider>)
}

describe('output assignment controls', () => {
  it('explicitly binds a legacy profile without copying its old device token', async () => {
    setup()
    fireEvent.change(screen.getByLabelText('Output profile'), { target: { value: 'profile' } })
    const assign = screen.getByRole('button', { name: 'Assign profile' })
    await userEvent.click(assign)
    await waitFor(() => expect(mocks.save).toHaveBeenCalledWith({
      devicePublicId: 'device', outputKey: 'stable-output', label: 'Headphones', profilePublicId: 'profile',
    }, undefined))
    await waitFor(() => expect(assign).toHaveFocus())
    expect(screen.getByRole('status')).toHaveTextContent('Output assignment saved.')
  })

  it('restores focus after an asynchronous save re-enables the assignment button', async () => {
    let finish!: () => void
    mocks.save.mockImplementation(() => new Promise<void>(resolve => { finish = resolve }))
    setup()
    fireEvent.change(screen.getByLabelText('Output profile'), { target: { value: 'profile' } })
    const assign = screen.getByRole('button', { name: 'Assign profile' })
    await userEvent.click(assign)
    expect(assign).toBeDisabled()
    screen.getByLabelText('Output name').focus()
    expect(assign).not.toHaveFocus()
    await act(async () => { finish() })
    await waitFor(() => expect(assign).toBeEnabled())
    expect(assign).toHaveFocus()
  })

  it('keeps the name and profile selection when a write fails', async () => {
    mocks.save.mockRejectedValue(new Error('Offline'))
    setup()
    fireEvent.change(screen.getByLabelText('Output name'), { target: { value: 'Travel headphones' } })
    fireEvent.change(screen.getByLabelText('Output profile'), { target: { value: 'profile' } })
    await userEvent.click(screen.getByRole('button', { name: 'Assign profile' }))
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('could not be saved'))
    expect(screen.getByLabelText('Output name')).toHaveValue('Travel headphones')
    expect(screen.getByLabelText('Output profile')).toHaveValue('profile')
  })

  it('labels remote assignments with their device and never offers local routing for them', () => {
    useEqOutputsStore.getState().setAccountData([
      { publicId: 'device', deviceId: 'installation', name: 'Office' },
      { publicId: 'remote', deviceId: 'other-installation', name: 'Laptop' },
    ], 'device', [{ publicId: 'assignment', devicePublicId: 'remote', outputKey: 'remote-output', label: 'Headphones', profilePublicId: 'profile' }])
    setup()
    expect(screen.getByRole('list', { name: 'Account output assignments' })).toHaveTextContent('Laptop · Headphones · Headphone correction')
    expect(screen.queryByRole('button', { name: 'Use output' })).not.toBeInTheDocument()
  })

  it('makes output selection reachable by keyboard', async () => {
    setup()
    await userEvent.tab()
    expect(screen.getByRole('button', { name: 'Choose audio output' })).toHaveFocus()
    await userEvent.tab()
    expect(screen.getByLabelText('Output name')).toHaveFocus()
  })
})
