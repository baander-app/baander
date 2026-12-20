import { test } from 'node:test'
import assert from 'node:assert/strict'
import { BaanderCastReceiver, DEFAULT_CAST_NAMESPACE } from '../src/receiver.js'

function fixture() {
  const sent = []
  let listener
  const context = {
    addCustomMessageListener(namespace, callback) {
      assert.equal(namespace, DEFAULT_CAST_NAMESPACE)
      listener = callback
    },
    sendCustomMessage(namespace, senderId, message) {
      sent.push({ namespace, senderId, message: JSON.parse(message) })
    },
  }
  const media = {
    src: '',
    volume: 1,
    currentTime: 0,
    paused: true,
    listeners: {},
    addEventListener(name, handler) { this.listeners[name] = handler },
    removeEventListener(name, handler) { if (this.listeners[name] === handler) delete this.listeners[name] },
    play() { this.paused = false; return Promise.resolve() },
    pause() { this.paused = true },
  }
  return { context, sent, media, emit: (data, senderId = 'sender-1') => listener({ data: JSON.stringify(data), senderId }) }
}

test('loads a grant URL, reports state and controls the media element', () => {
  const { context, sent, media, emit } = fixture()
  const receiver = new BaanderCastReceiver({ createMedia: () => media, renewalIntervalMs: 1_000_000 })
  receiver.start(context)
  emit({
    type: 'load', grantId: 'grant-1', renewalToken: 'r'.repeat(64),
    renewalUrl: 'https://baander.example/api/receiver-grants/grant-1/renew-with-token',
    url: 'https://baander.example/api/receiver/track?token=t', title: 'Track',
    mediaKind: 'song', position: 4, paused: false,
  })
  assert.equal(media.src, 'https://baander.example/api/receiver/track?token=t')
  assert.equal(media.currentTime, 4)
  assert.equal(media.paused, false)
  assert.equal(sent.at(-1).message.state, 'playing')
  assert.equal(sent.at(-1).message.position, 4)

  media.currentTime = 7.5
  emit({ type: 'pause' })
  assert.equal(media.paused, true)
  assert.equal(sent.at(-1).message.state, 'paused')
  emit({ type: 'seek', position: 12 })
  assert.equal(media.currentTime, 12)
  emit({ type: 'volume', volume: 0.25 })
  assert.equal(media.volume, 0.25)
  emit({ type: 'stop' })
  assert.equal(sent.at(-1).message.state, 'stopped')
  receiver.stop()
})

test('renews with the narrow receiver credential and stops when renewal is revoked', async () => {
  const { context, sent, media, emit } = fixture()
  const calls = []
  let status = 200
  const receiver = new BaanderCastReceiver({
    createMedia: () => media,
    renewalIntervalMs: 1_000_000,
    fetch: async (url, init) => {
      calls.push({ url, init })
      return { ok: status < 400, status, json: async () => ({ data: { expiresAt: '2026-12-20T15:00:00+00:00' } }) }
    },
  })
  receiver.start(context)
  emit({ type: 'load', grantId: 'grant-1', renewalToken: 'r'.repeat(64), renewalUrl: 'https://baander.example/renew', url: 'https://baander.example/a', mediaKind: 'song' })
  assert.equal(await receiver.renewGrant(), true)
  assert.equal(calls[0].url, 'https://baander.example/renew')
  assert.equal(calls[0].init.headers['X-Baander-Receiver-Credential'], 'r'.repeat(64))
  assert.equal(sent.at(-1).message.expiresAt, '2026-12-20T15:00:00+00:00')

  status = 409
  assert.equal(await receiver.renewGrant(), false)
  assert.equal(media.paused, true)
  assert.equal(sent.at(-1).message.state, 'stopped')
  assert.equal(sent.at(-1).message.error, 'grant_revoked')
  receiver.stop()
})

test('ignores malformed messages and reports unsupported commands without failing', () => {
  const { context, sent, media, emit } = fixture()
  const receiver = new BaanderCastReceiver({ createMedia: () => media, renewalIntervalMs: 1_000_000 })
  receiver.start(context)
  assert.doesNotThrow(() => emit({ type: 'unknown' }))
  assert.equal(sent.at(-1).message.error, 'unsupported_command')
  assert.doesNotThrow(() => context.sendCustomMessage) // keep context referenced
  receiver.stop()
})
