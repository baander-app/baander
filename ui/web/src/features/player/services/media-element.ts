const aborted = () => new DOMException('The media request was cancelled.', 'AbortError')

/** Resolves with the first event called `name`, and rejects with an error of the element or when it is given up. */
function eventOf(audio: HTMLAudioElement, name: string, signal: AbortSignal): Promise<void> {
  if (signal.aborted) return Promise.reject(aborted())
  return new Promise((resolve, reject) => {
    const cleanup = () => {
      audio.removeEventListener(name, done)
      audio.removeEventListener('error', failed)
      signal.removeEventListener('abort', cancel)
    }
    const done = () => {
      cleanup()
      resolve()
    }
    const failed = () => {
      cleanup()
      reject(new Error('The media could not be loaded.'))
    }
    const cancel = () => {
      cleanup()
      reject(aborted())
    }
    audio.addEventListener(name, done)
    audio.addEventListener('error', failed)
    signal.addEventListener('abort', cancel, { once: true })
  })
}

/** Resolves once the element can play its new source. */
export function elementReady(audio: HTMLAudioElement, signal: AbortSignal): Promise<void> {
  return audio.readyState >= HTMLMediaElement.HAVE_FUTURE_DATA ? Promise.resolve() : eventOf(audio, 'canplay', signal)
}

/** Resolves once the element stands at the position. */
export async function seekElement(audio: HTMLAudioElement, position: number, signal: AbortSignal): Promise<void> {
  if (Math.abs(audio.currentTime - position) < 0.01) return
  const seeked = eventOf(audio, 'seeked', signal)
  audio.currentTime = position
  await seeked
}

/**
 * Resolves once the element plays. The time that moves says so too: WebKitGTK leaves the promise of
 * `play()` open after a seek in a pause, although it plays.
 */
export function playElement(audio: HTMLAudioElement): Promise<void> {
  const from = audio.currentTime
  let moved = () => {}
  const moves = new Promise<void>((resolve) => {
    moved = () => {
      if (!audio.paused && audio.currentTime > from) resolve()
    }
    audio.addEventListener('timeupdate', moved)
  })

  return Promise.race([audio.play(), moves]).finally(() => audio.removeEventListener('timeupdate', moved))
}
