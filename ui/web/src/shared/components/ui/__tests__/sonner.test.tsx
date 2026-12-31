import { cleanup, render, screen } from '@testing-library/react'
import { toast } from 'sonner'
import { afterEach, expect, it } from 'vitest'
import { noticesGone } from '../../../../../tests/notices'
import { Toaster } from '../sonner'

afterEach(async () => {
  await noticesGone()
  cleanup()
})

it('writes the explanation of a toast in the colour and font of the theme', async () => {
  render(<Toaster />)
  toast.error('Playback request failed', { description: 'The other device does not answer.' })

  const explanation = getComputedStyle(await screen.findByText('The other device does not answer.'))
  expect(explanation.color).toBe('var(--color-muted-foreground)')
  expect(explanation.fontFamily).toBe('var(--font-ui)')
})
