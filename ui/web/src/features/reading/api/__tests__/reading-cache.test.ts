import { afterEach, expect, it } from 'vitest'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { readingKeys } from '../../query-keys'
import { invalidateReadIssues } from '../reading-cache'

const client = new OwnedQueryClient()
afterEach(() => client.dispose())

it('reads the issues again after a turn, and leaves the marks', async () => {
  const issue = readingKeys.issue('harbour')
  const continued = readingKeys.continueReading({ page: 1, limit: 20 })
  const marks = readingKeys.marks('harbour')
  const allMarks = readingKeys.allMarks({ page: 1 })
  for (const key of [issue, continued, marks, allMarks]) client.setQueryData(key, { data: [] })
  await invalidateReadIssues(client)
  const isInvalidated = (key: readonly unknown[]) => client.getQueryState(key)?.isInvalidated

  expect([issue, continued].map(isInvalidated)).toEqual([true, true])
  expect([marks, allMarks].map(isInvalidated)).toEqual([false, false])
})
