import { expect, it } from 'vitest'
import { screen } from '@testing-library/react'
import { render } from '../../../../../tests/test-utils'
import { QrCode } from '../QrCode'

it('draws the code inside the light border scanners need', () => {
  render(<QrCode text="HELLO" label="A code" />)

  const image = screen.getByRole('img', { name: 'A code' })
  // The smallest code has 21 modules a side, with four light ones on each side of it.
  expect(image).toHaveAttribute('viewBox', '0 0 29 29')
  const drawn = image.querySelector('path')?.getAttribute('d') ?? ''
  const corners = [...drawn.matchAll(/M(\d+) (\d+)/g)].map(([, x, y]) => [Number(x), Number(y)])
  expect(corners[0]).toEqual([4, 4])
  expect(Math.max(...corners.flat())).toBeLessThan(25)
})
