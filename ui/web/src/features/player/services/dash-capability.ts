export function supportsDashPlayback(): boolean {
  if (typeof MediaSource === 'undefined') return false
  return MediaSource.isTypeSupported('video/mp4; codecs="avc1.42E01E"')
}
