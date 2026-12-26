import { AxiosError, AxiosHeaders } from 'axios'
import { describe, expect, it, vi } from 'vitest'
import { OwnedQueryClient } from '../query-client'

function answered(status: number, error: object): AxiosError {
  const config = { headers: new AxiosHeaders() }
  return new AxiosError('failed', undefined, config, undefined, {
    status, statusText: '', headers: {}, config, data: { error }
  })
}

async function attempts(failure: AxiosError): Promise<number> {
  const client = new OwnedQueryClient()
  const queryFn = vi.fn(() => Promise.reject(failure))
  await expect(client.fetchQuery({ ...client.getDefaultOptions().queries, queryKey: ['read'], queryFn, retryDelay: 0 })).rejects.toBe(failure)
  return queryFn.mock.calls.length
}

describe('the retries of a failed read', () => {
  it('tries once more', async () => {
    expect(await attempts(answered(503, { message: 'Away.', code: 503 }))).toBe(2)
  })

  it('leaves a query alone that the database cancelled at its time limit', async () => {
    expect(await attempts(answered(503, {
      message: 'The database took too long to answer.', code: 503, details: { reason: 'query_time_limit' }
    }))).toBe(1)
  })
})
