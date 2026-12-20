export const DEFAULT_CAST_NAMESPACE = 'urn:x-cast:app.baander.playback'

/**
 * Custom CAF receiver adapter. The receiver app owns one media element and hears
 * commands from the Cast sender over the custom namespace. Playback URLs are
 * opaque receiver grants issued by the server; renewal uses the narrow renewal
 * credential carried by the load message and never a browser session.
 */
export class BaanderCastReceiver {
  #context = null
  #namespace
  #mediaFactory
  #fetcher
  #media = null
  #senderId = null
  #renewalTimer = null
  #renewalIntervalMs
  #state = 'idle'
  #error = null
  #grant = null
  #lastPosition = 0
  #now

  constructor(options = {}) {
    this.#namespace = options.namespace ?? DEFAULT_CAST_NAMESPACE
    this.#mediaFactory = options.createMedia ?? defaultCreateMedia
    this.#fetcher = options.fetch ?? globalThis.fetch.bind(globalThis)
    this.#renewalIntervalMs = options.renewalIntervalMs ?? 60_000
    this.#now = options.now ?? (() => Date.now())
  }

  start(context) {
    this.#context = context
    context.addCustomMessageListener(this.#namespace, event => this.handleMessage(event))
  }

  stop() {
    this.#clearRenewal()
    if (this.#media !== null) {
      this.#media.pause?.()
      removeMediaListeners(this.#media, this)
      this.#media = null
    }
    this.#state = 'stopped'
    this.#context = null
  }

  /** @param {{senderId?: string, data: unknown}} event */
  handleMessage(event) {
    let message
    try {
      message = typeof event.data === 'string' ? JSON.parse(event.data) : event.data
    } catch {
      return
    }
    if (!message || typeof message !== 'object' || typeof message.type !== 'string') return
    this.#senderId = event.senderId ?? this.#senderId
    switch (message.type) {
      case 'load':
        this.#load(message)
        break
      case 'play':
        this.#play()
        break
      case 'pause':
        this.#pause()
        break
      case 'seek':
        if (Number.isFinite(message.position) && message.position >= 0 && this.#media !== null) {
          this.#media.currentTime = message.position
          this.#lastPosition = message.position
          this.#report()
        }
        break
      case 'volume':
        if (Number.isFinite(message.volume) && message.volume >= 0 && message.volume <= 1 && this.#media !== null) {
          this.#media.volume = message.volume
          this.#report()
        }
        break
      case 'stop':
        this.#stop()
        break
      default:
        this.#report('unsupported_command')
    }
  }

  #load(message) {
    if (typeof message.url !== 'string' || message.url === '' || typeof message.grantId !== 'string') {
      this.#report('invalid_load')
      return
    }
    this.#clearRenewal()
    this.#destroyMedia()
    const mediaKind = message.mediaKind === 'video' ? 'video' : 'song'
    const media = this.#mediaFactory(mediaKind)
    if (media === null || typeof media !== 'object') {
      this.#report('media_unavailable')
      return
    }
    this.#media = media
    this.#grant = {
      id: message.grantId,
      renewalToken: typeof message.renewalToken === 'string' ? message.renewalToken : '',
      renewalUrl: typeof message.renewalUrl === 'string' ? message.renewalUrl : '',
      expiresAt: typeof message.expiresAt === 'string' ? message.expiresAt : null,
    }
    addMediaListeners(media, this)
    media.src = message.url
    media.volume = Number.isFinite(message.volume) ? Math.max(0, Math.min(1, message.volume)) : 1
    if (Number.isFinite(message.position) && message.position > 0) {
      try {
        media.currentTime = message.position
      } catch {
        // Some receivers reject a seek before metadata loads; play from the start instead.
      }
    }
    this.#state = message.paused === true ? 'paused' : 'playing'
    if (message.paused === true) media.pause?.()
    else media.play?.()?.catch?.(() => { this.#state = 'paused'; this.#error = 'playback_failed'; this.#report() })
    this.#startRenewal()
    this.#report()
  }

  #play() {
    if (this.#media === null) return
    this.#state = 'playing'
    this.#media.play?.()?.catch?.(() => { this.#state = 'paused'; this.#error = 'playback_failed'; this.#report() })
    this.#report()
  }

  #pause() {
    if (this.#media === null) return
    this.#media.pause?.()
    this.#state = 'paused'
    this.#report()
  }

  #stop() {
    this.#clearRenewal()
    if (this.#media !== null) {
      this.#media.pause?.()
      this.#lastPosition = this.#position()
    }
    this.#state = 'stopped'
    this.#report()
  }

  #destroyMedia() {
    if (this.#media === null) return
    this.#media.pause?.()
    removeMediaListeners(this.#media, this)
    this.#media.src = ''
    this.#media.remove?.()
    this.#media = null
  }

  #startRenewal() {
    if (this.#grant === null || this.#grant.renewalUrl === '' || this.#grant.renewalToken === '') return
    this.#renewalTimer = setInterval(() => { void this.renewGrant() }, this.#renewalIntervalMs)
    this.#renewalTimer?.unref?.()
  }

  #clearRenewal() {
    if (this.#renewalTimer !== null) clearInterval(this.#renewalTimer)
    this.#renewalTimer = null
  }

  /** Renew the playback grant with the narrow receiver renewal credential. */
  async renewGrant() {
    if (this.#grant === null || this.#grant.renewalUrl === '' || this.#grant.renewalToken === '') return false
    try {
      const response = await this.#fetcher(this.#grant.renewalUrl, {
        method: 'POST',
        headers: { 'X-Baander-Receiver-Credential': this.#grant.renewalToken, Accept: 'application/json' },
      })
      if (!response.ok) {
        this.#error = response.status === 409 || response.status === 403 ? 'grant_revoked' : 'renewal_failed'
        this.#state = 'stopped'
        this.#clearRenewal()
        this.#media?.pause?.()
        this.#report()
        return false
      }
      const payload = await response.json()
      const expiresAt = payload?.data?.expiresAt
      if (typeof expiresAt === 'string') this.#grant.expiresAt = expiresAt
      this.#error = null
      this.#report()
      return true
    } catch {
      this.#error = 'renewal_failed'
      this.#report()
      return false
    }
  }

  #position() {
    const value = this.#media?.currentTime
    return Number.isFinite(value) && value >= 0 ? value : this.#lastPosition
  }

  onMediaTimeUpdate() {
    this.#lastPosition = this.#position()
    this.#report()
  }

  onMediaEnded() {
    this.#state = 'stopped'
    this.#lastPosition = this.#position()
    this.#clearRenewal()
    this.#report()
  }

  onMediaError() {
    this.#state = 'stopped'
    this.#error = 'playback_failed'
    this.#clearRenewal()
    this.#report()
  }

  #report(errorOverride) {
    if (this.#context === null || !this.#senderId || typeof this.#context.sendCustomMessage !== 'function') return
    const state = {
      type: 'state',
      state: this.#state,
      position: this.#position(),
      paused: this.#state !== 'playing',
      ended: this.#state === 'stopped' && this.#error === null,
      error: errorOverride ?? this.#error,
      grantId: this.#grant?.id ?? null,
      expiresAt: this.#grant?.expiresAt ?? null,
      duration: Number.isFinite(this.#media?.duration) ? this.#media.duration : 0,
      volume: Number.isFinite(this.#media?.volume) ? this.#media.volume : 1,
      timestamp: this.#now(),
    }
    this.#context.sendCustomMessage(this.#namespace, this.#senderId, JSON.stringify(state))
  }
}

function addMediaListeners(media, receiver) {
  media.__baanderReceiver = receiver
  if (typeof media.addEventListener !== 'function') return
  if (!media.__baanderHandlers) {
    media.__baanderHandlers = {
      timeupdate: () => media.__baanderReceiver?.onMediaTimeUpdate(),
      ended: () => media.__baanderReceiver?.onMediaEnded(),
      error: () => media.__baanderReceiver?.onMediaError(),
    }
  }
  for (const [name, handler] of Object.entries(media.__baanderHandlers)) media.addEventListener(name, handler)
}

function removeMediaListeners(media, receiver) {
  if (receiver !== media.__baanderReceiver) return
  media.__baanderReceiver = null
  if (typeof media.removeEventListener !== 'function' || !media.__baanderHandlers) return
  for (const [name, handler] of Object.entries(media.__baanderHandlers)) {
    media.removeEventListener(name, handler)
  }
}

function defaultCreateMedia(kind) {
  if (typeof document === 'undefined') return null
  const element = document.createElement(kind === 'video' ? 'video' : 'audio')
  element.autoplay = false
  element.preload = 'auto'
  if (kind === 'video') element.playsInline = true
  element.style.width = '100%'
  element.style.height = '100%'
  document.body.appendChild(element)
  return element
}
