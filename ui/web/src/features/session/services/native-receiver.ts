import { useNativeReceiverStore } from '../stores/native-receiver-store'

interface AirPlayMediaElement extends HTMLMediaElement {
  webkitShowPlaybackTargetPicker?: () => void
  webkitCurrentPlaybackTargetIsWireless?: boolean
}

interface AvailabilityEvent extends Event {
  availability?: string
}

interface Registration {
  kind: 'song' | 'video'
  available: boolean
  remove: () => void
}

const registrations = new Map<HTMLMediaElement, Registration>()
let activeElement: HTMLMediaElement | null = null

/** Safari exposes the system AirPlay picker on a media element; other browsers do not. */
export function supportsNativeAirPlay(): boolean {
  return typeof HTMLMediaElement !== 'undefined'
    && typeof (HTMLMediaElement.prototype as AirPlayMediaElement).webkitShowPlaybackTargetPicker === 'function'
}

function syncStore(element: HTMLMediaElement | null = activeElement): void {
  const registration = element === null ? undefined : registrations.get(element)
  const media = element as AirPlayMediaElement | null
  useNativeReceiverStore.setState({
    supported: supportsNativeAirPlay(),
    available: registration?.available === true,
    wireless: media?.webkitCurrentPlaybackTargetIsWireless === true,
    paused: element?.paused ?? false,
    targetKind: registration?.kind ?? null,
  })
}

function makeActive(element: HTMLMediaElement): void {
  if (!registrations.has(element)) return
  activeElement = element
  syncStore(element)
}

/** Registers a media element that can route to Safari's system AirPlay receiver. */
export function registerNativeReceiver(kind: 'song' | 'video', element: HTMLMediaElement): () => void {
  if (!supportsNativeAirPlay()) return () => undefined
  const media = element as AirPlayMediaElement
  media.setAttribute('x-webkit-airplay', 'allow')
  if (element.tagName === 'VIDEO') {
    element.setAttribute('playsinline', '')
    ;(element as HTMLVideoElement).playsInline = true
  }
  const registration: Registration = { kind, available: true, remove: () => undefined }
  const availability = (event: Event) => {
    registration.available = (event as AvailabilityEvent).availability !== 'not-available'
    if (element === activeElement) syncStore(element)
  }
  const wireless = () => {
    if (element === activeElement) {
      syncStore(element)
      return
    }
    if (media.webkitCurrentPlaybackTargetIsWireless === true) makeActive(element)
  }
  const play = () => { makeActive(element); syncStore(element) }
  const pause = () => { makeActive(element); syncStore(element) }
  const loaded = () => makeActive(element)
  element.addEventListener('webkitplaybacktargetavailabilitychanged', availability)
  element.addEventListener('webkitcurrentplaybacktargetiswirelesschanged', wireless)
  element.addEventListener('play', play)
  element.addEventListener('playing', play)
  element.addEventListener('pause', pause)
  element.addEventListener('loadedmetadata', loaded)
  if (activeElement === null) activeElement = element
  registration.remove = () => {
    element.removeEventListener('webkitplaybacktargetavailabilitychanged', availability)
    element.removeEventListener('webkitcurrentplaybacktargetiswirelesschanged', wireless)
    element.removeEventListener('play', play)
    element.removeEventListener('playing', play)
    element.removeEventListener('pause', pause)
    element.removeEventListener('loadedmetadata', loaded)
  }
  registrations.set(element, registration)
  syncStore(activeElement)
  return () => {
    registration.remove()
    registrations.delete(element)
    if (activeElement === element) activeElement = [...registrations.keys()].at(-1) ?? null
    syncStore(activeElement)
  }
}

/** Opens the system receiver picker for the current media element, if one is loaded. */
export function showNativeReceiver(): boolean {
  if (!supportsNativeAirPlay()) return false
  const candidates = [...registrations.keys()]
  const loaded = (element: HTMLMediaElement) => element.currentSrc !== '' || element.getAttribute('src') !== null
  const target = activeElement && loaded(activeElement)
    ? activeElement
    : candidates.find(element => !element.paused && loaded(element)) ?? candidates.find(loaded)
  if (!target) return false
  makeActive(target)
  const picker = (target as AirPlayMediaElement).webkitShowPlaybackTargetPicker
  if (typeof picker !== 'function') return false
  picker.call(target)
  return true
}

/** Test-only reset for the module-level registrations. */
export function resetNativeReceiverForTests(): void {
  for (const registration of registrations.values()) registration.remove()
  registrations.clear()
  activeElement = null
  useNativeReceiverStore.setState({ supported: false, available: false, wireless: false, paused: false, targetKind: null })
}
