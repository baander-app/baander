import { waitFor } from '@testing-library/react'
import { toast } from 'sonner'
import { expect } from 'vitest'

const gone = (selector: string) => waitFor(() => { expect(document.querySelector(selector)).toBeNull() })

/**
 * Dismisses the notices of a test and waits until they have left the page; run it while the page is
 * still mounted. Sonner unmounts a dismissed toast from a 200 ms timer it never cancels; one still
 * pending when jsdom releases window throws from React. The toast leaves the DOM only when that timer
 * fires, and waitFor lets React render the dismissal that starts it, which act would hold back. A toast
 * already leaving, as after a click on its action, goes first: dismissing it again while it is still
 * mounted would start a second timer.
 */
export async function noticesGone(): Promise<void> {
  await gone('[data-sonner-toast][data-removed="true"]')
  toast.dismiss()
  await gone('[data-sonner-toast]')
}
