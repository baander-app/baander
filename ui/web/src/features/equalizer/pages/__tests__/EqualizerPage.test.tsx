import { render, screen } from '@testing-library/react'
import { expect, it, vi } from 'vitest'
import { EqualizerPage } from '../EqualizerPage'

vi.mock('../../components/EqualizerPanel', () => ({ EqualizerPanel: () => <p>Bands</p> }))

it('has a title', () => {
  render(<EqualizerPage />)

  expect(screen.getByRole('heading', { name: 'Equalizer', level: 1 })).toBeInTheDocument()
  expect(screen.getByText('Bands')).toBeInTheDocument()
})
