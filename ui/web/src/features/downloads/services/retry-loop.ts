const FIRST_WAIT_MS = 5_000
const LONGEST_WAIT_MS = 5 * 60_000

export interface RetryLoop {
  /** Starts the work now, or once more after a run in progress. */
  run: () => void
  stop: () => void
}

/**
 * Runs `work` on request, one run at a time. `work` answers whether it left nothing undone; what is
 * left is tried again after a wait that doubles with each run in a row that left something.
 */
export function retryLoop(work: () => Promise<boolean>): RetryLoop {
  let running = false
  let requested = false
  let stopped = false
  let failures = 0
  let timer: ReturnType<typeof setTimeout> | undefined

  const run = () => {
    clearTimeout(timer)
    if (stopped) return
    if (running) {
      requested = true
      return
    }
    running = true
    requested = false
    work().catch(() => false).then(done => {
      running = false
      failures = done ? 0 : failures + 1
      if (stopped) return
      if (requested) run()
      else if (!done) timer = setTimeout(run, Math.min(LONGEST_WAIT_MS, FIRST_WAIT_MS * 2 ** (failures - 1)))
    }).catch(() => undefined)
  }

  return {
    run,
    stop: () => {
      stopped = true
      clearTimeout(timer)
    },
  }
}
