/** Puts text into the clipboard. It fails without the browser's leave, and outside of a secure page. */
export async function copyText(text: string): Promise<void> {
  if (!navigator.clipboard) throw new Error('The clipboard is unavailable')
  await navigator.clipboard.writeText(text)
}
