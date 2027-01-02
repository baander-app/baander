import { QueryObserver } from '@tanstack/react-query'
import { afterEach, expect, it, vi } from 'vitest'
import { OwnedQueryClient } from '@/shared/live/query-client'
import { readAgain } from '../read-again'

const client = new OwnedQueryClient()
afterEach(() => client.dispose())

it('does not take the answer of a first read that began before the change', async () => {
  const answers: ((marks: string[]) => void)[] = []
  const queryFn = vi.fn(() => new Promise<string[]>(resolve => { answers.push(resolve) }))
  const observer = new QueryObserver(client, { queryKey: ['marks', 'harbour'], queryFn })
  const leave = observer.subscribe(() => undefined)
  await vi.waitFor(() => expect(answers).toHaveLength(1))

  const isReadAgain = readAgain(client, ['marks'])
  await vi.waitFor(() => expect(answers).toHaveLength(2))
  answers[0]([])
  answers[1](['page 1'])
  await isReadAgain
  expect(observer.getCurrentResult().data).toEqual(['page 1'])
  leave()
})
