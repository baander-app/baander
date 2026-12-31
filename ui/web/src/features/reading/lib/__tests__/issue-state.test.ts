import { describe, expect, it } from 'vitest'
import { readAllQuestion } from '../issue-state'

describe('the question before all issues of a title are marked as read', () => {
  it.each([
    [48, 3, 'Mark 48 issues as read?', 'You lose your place in 3 of them.'],
    [48, 1, 'Mark 48 issues as read?', 'You lose your place in 1 of them.'],
    [48, 0, 'Mark 48 issues as read?', undefined],
    [1, 1, 'Mark 1 issue as read?', 'You lose your place in it.'],
    [1, 0, 'Mark 1 issue as read?', undefined],
  ])('%i unread issues, %i of them begun', (unreadCount, startedCount, question, loss) => {
    expect(readAllQuestion({ unreadCount, startedCount })).toEqual({ question, loss })
  })
})
