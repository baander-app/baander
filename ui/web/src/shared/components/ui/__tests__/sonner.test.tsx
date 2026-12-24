import { cleanup, render, screen } from '@testing-library/react'
import { toast } from 'sonner'
import { afterEach, expect, it } from 'vitest'
import { Toaster } from '../sonner'

afterEach(() => {
  toast.dismiss()
  cleanup()
})

it('writes the explanation of a toast in the colour and font of the theme', async () => {
  render(<Toaster />)
  toast.error('Playback request failed', { description: 'Previous playback is unconfirmed.' })

  const explanation = getComputedStyle(await screen.findByText('Previous playback is unconfirmed.'))
  expect(explanation.color).toBe('var(--color-muted-foreground)')
  expect(explanation.fontFamily).toBe('var(--font-ui)')
})
