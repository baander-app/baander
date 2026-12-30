import { cleanup, render, screen } from '@testing-library/react'
import { MemoryRouter } from 'react-router-dom'
import { afterEach, expect, it } from 'vitest'
import { useMediaModeStore, type MediaType } from '@/features/layout/stores/media-mode-store'
import { AdminSidebar } from '../AdminSidebar'

afterEach(() => {
  cleanup()
  useMediaModeStore.setState({ activeMedia: 'music' })
})

it.each<[MediaType, string]>([
  ['movies', '/movies'],
  ['tv', '/tv'],
  ['ebooks', '/reading'],
  ['audiobooks', '/audiobooks'],
])('leads back to %s when that was left for the admin area', (media, home) => {
  useMediaModeStore.setState({ activeMedia: media })
  render(<MemoryRouter initialEntries={['/admin']}><AdminSidebar /></MemoryRouter>)

  expect(screen.getByRole('link', { name: 'Back to app' })).toHaveAttribute('href', home)
})
