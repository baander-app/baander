import { isAxiosError } from 'axios'

/** How long is asked again while the server works on what was asked for, or on what others asked for before. */
const ASKING_MS = 60_000

/**
 * Asks again for as long as the server says that something is not ready so far.
 *
 * @param wantedSince when it was asked for or came into view, read again after each answer
 */
export async function untilReady<T>(ask: () => Promise<T>, signal: AbortSignal, wantedSince: () => number): Promise<T> {
  for (;;) {
    try {
      return await ask()
    } catch (error) {
      const wait = millisecondsUntilReady(error)
      if (wait === null || Date.now() + wait >= wantedSince() + ASKING_MS) throw error
      await pause(wait, signal)
    }
  }
}

function pause(milliseconds: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    const stop = () => {
      clearTimeout(timer)
      reject(signal.reason as Error)
    }
    const timer = setTimeout(() => {
      signal.removeEventListener('abort', stop)
      resolve()
    }, milliseconds)
    signal.addEventListener('abort', stop, { once: true })
  })
}

/** What a 503 for something that is still in the queue asks to wait, or null for any other failure. */
function millisecondsUntilReady(error: unknown): number | null {
  if (!isAxiosError(error) || error.response?.status !== 503) return null
  const seconds = Number(error.response.headers['retry-after'])

  return seconds > 0 ? seconds * 1000 : null
}
