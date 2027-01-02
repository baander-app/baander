import { toast } from 'sonner'
import { COPY_NOTICE } from './mark-notices'

/** Puts text into the clipboard. It fails without the browser's leave, and outside of a secure page. */
async function copyText(text: string): Promise<void> {
  if (!navigator.clipboard) throw new Error('The clipboard is unavailable')
  await navigator.clipboard.writeText(text)
}

/** Copies words, and says how that went. */
export function copyWords(text: string): void {
  copyText(text)
    .then(() => toast('Copied', { id: COPY_NOTICE }))
    .catch(() => toast.error('The words could not be copied.', { id: COPY_NOTICE }))
}
