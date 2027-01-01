import { expect, it } from 'vitest'
import { administrationPage, messageDestination } from '../message-destination'

const about = (eventType: string, subject: object = {}) => ({ eventType, party: null, podcast: null, ...subject })

it.each([
  ['one new episode', about('podcast.new_episodes', { podcast: { show: 'tea', episode: 'pier' } }), '/podcasts/episodes/pier'],
  ['several new episodes', about('podcast.new_episodes', { podcast: { show: 'tea', episode: null } }), '/podcasts/shows/tea'],
  ['a party', about('party.invited', { party: 'jam' }), '/party/jam'],
  ['a party that it does not name', about('party.invited'), '/party/invitations'],
])('goes on to the page of %s', (_, message, page) => {
  expect(messageDestination(message)).toBe(page)
  expect(administrationPage(message)).toBeNull()
})

it.each([
  ['library.scan_completed', '/admin/library'],
  ['transcode.job_completed', '/admin/media?tab=transcode'],
  ['transcode.job_failed', '/admin/media?tab=transcode'],
  ['admin.user_registered', '/admin/security?tab=users'],
  ['admin.health_degraded', '/admin?tab=diagnostics'],
])('has a link to the administration for %s, and never goes there by itself', (event, page) => {
  expect(administrationPage(about(event))).toBe(page)
  expect(messageDestination(about(event))).toBeNull()
})

it.each([
  'user.password_changed',
  'user.passkey_registered',
  'user.passkey_deleted',
  'user.registered',
  'token.revoked',
  'device_code.approved',
  'album.created',
])('ends at its own page for %s, which is about the account of its reader or has no page', event => {
  expect(messageDestination(about(event))).toBeNull()
  expect(administrationPage(about(event))).toBeNull()
})
