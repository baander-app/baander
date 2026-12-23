/** The HTTP status of the answer a request failed with; null when the server did not answer. */
export function errorStatus(error: unknown): number | null {
  const status = (error as { response?: { status?: unknown } } | null)?.response?.status
  return typeof status === 'number' ? status : null
}

/** Whether the server refused the request for good. Every other failure can go away by itself. */
export function isRefusal(error: unknown): boolean {
  const status = errorStatus(error)
  return status !== null && status >= 400 && status < 500 && ![401, 408, 409, 429].includes(status)
}
