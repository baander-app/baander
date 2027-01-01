const MESSAGE_PATH = /^\/notifications\/[\w-]+$/

/** The page of one message. */
export function messageRoute(messageId: string): string {
  return `/notifications/${encodeURIComponent(messageId)}`
}

/**
 * The path of the message's page that `address` names, or null when it names another page. The server writes its first
 * address into a message, and this browser may use another one, so the origin is left out and never opened.
 */
export function messagePath(address: unknown): string | null {
  if (typeof address !== 'string') return null
  let path: string
  try {
    // A path alone needs some origin to be read.
    path = new URL(address, 'https://baander.app').pathname
  } catch {
    return null
  }

  return MESSAGE_PATH.test(path) ? path : null
}
