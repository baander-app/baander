import { screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { expect, it, vi } from 'vitest'
import { MemoryRouter, Route, Routes } from 'react-router-dom'
import { render } from '../../../../../../tests/test-utils'
import { AdminShell } from '../AdminShell'

vi.mock('../AdminSidebar', () => ({ AdminSidebar: () => <nav><a href="/admin">Dashboard</a></nav> }))
vi.mock('../AdminNotificationBell', () => ({ AdminNotificationBell: () => <button type="button">Notifications</button> }))

it.each(['/admin/users', '/admin/spans'])('leads past the navigation and the bell to the content of %s', async (address) => {
  render(
    <MemoryRouter initialEntries={[address]}>
      <Routes>
        <Route element={<AdminShell />}><Route path="*" element={<button type="button">Add a member</button>} /></Route>
      </Routes>
    </MemoryRouter>,
  )
  await userEvent.tab()
  expect(screen.getByRole('link', { name: 'Skip to content' })).toHaveFocus()
  await userEvent.keyboard('{Enter}')
  expect(screen.getByRole('main')).toHaveFocus()
  await userEvent.tab()
  expect(screen.getByRole('button', { name: 'Add a member' })).toHaveFocus()
})
