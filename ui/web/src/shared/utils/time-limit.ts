/** A browser function that did not answer in time. */
export class TimeLimitError extends Error {
  constructor(ms: number) {
    super(`No answer within ${ms} ms`)
    this.name = 'TimeLimitError'
  }
}

/** Settles as `work` does, or rejects once `ms` have passed. The work itself goes on. */
export function within<T>(ms: number, work: Promise<T>): Promise<T> {
  let timer: ReturnType<typeof setTimeout>
  const limit = new Promise<never>((_, reject) => {
    timer = setTimeout(() => reject(new TimeLimitError(ms)), ms)
  })

  return Promise.race([work, limit]).finally(() => clearTimeout(timer))
}
