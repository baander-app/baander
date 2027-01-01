const MESSAGE_PATH = /^\/notifications\/[\w-]+$/

/** The page of one message. */
export function messageRoute(messageId: string): string {
  return `/notifications/${encodeURIComponent(messageId)}`
}

/** The path that `address` names, or null unless it is the page of a message on `origin`. */
export function messagePath(address: unknown, origin: string): string | null {
  if (typeof address !== 'string') return null
  let url: URL
  try {
    url = new URL(address, origin)
  } catch {
    return null
  }

  return url.origin === origin && MESSAGE_PATH.test(url.pathname) ? url.pathname : null
}
