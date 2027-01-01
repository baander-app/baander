import { expect, it } from 'vitest'
import { messageDestination } from '../message-destination'

const about = (eventType: string, subject: object = {}) => ({ eventType, party: null, podcast: null, ...subject })

it.each([
  ['one new episode', about('podcast.new_episodes', { podcast: { show: 'tea', episode: 'pier' } }), '/podcasts/episodes/pier'],
  ['several new episodes', about('podcast.new_episodes', { podcast: { show: 'tea', episode: null } }), '/podcasts/shows/tea'],
  ['a party', about('party.invited', { party: 'jam' }), '/party/jam'],
  ['a party that it does not name', about('party.joined'), '/party/invitations'],
])('leads to the page of %s, for everybody', (_, message, page) => {
  expect(messageDestination(message, false)).toBe(page)
  expect(messageDestination(message, true)).toBe(page)
})

it.each([
  ['library.scan_completed', '/admin/library'],
  ['security.passkey_deleted', '/admin/security?tab=users'],
  ['background_jobs.failed', '/admin?tab=jobs'],
  ['user.registered', '/admin'],
  ['admin_operations.backup', '/admin'],
])('leads an administrator alone from %s to the administration', (event, page) => {
  expect(messageDestination(about(event), true)).toBe(page)
  expect(messageDestination(about(event), false)).toBeNull()
})

it('leads nowhere from an event without a page', () => {
  expect(messageDestination(about('album.created'), true)).toBeNull()
})
