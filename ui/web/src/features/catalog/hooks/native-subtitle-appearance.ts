export type NativeSubtitleSize = 'small' | 'normal' | 'large'

/** Native cue typography follows the displayed video content rather than the page font. */
export function createNativeSubtitleAppearance(video: HTMLVideoElement) {
  const document = video.ownerDocument
  const style = document.createElement('style')
  const styleId = `subtitle-${crypto.randomUUID()}`
  video.dataset.subtitleStyle = styleId
  document.head.appendChild(style)
  let size: NativeSubtitleSize = 'normal'
  let background = true
  let disposed = false

  const update = () => {
    if (disposed) return
    const bounds = video.getBoundingClientRect()
    const height = video.videoWidth > 0 && video.videoHeight > 0
      ? video.videoHeight * Math.min(bounds.width / video.videoWidth, bounds.height / video.videoHeight)
      : bounds.height
    if (height <= 0) return
    const scale = { small: 0.8, normal: 1, large: 1.25 }[size]
    const pixels = Math.round(height * 0.05 * scale * 100) / 100
    style.textContent = `video[data-subtitle-style="${styleId}"]::cue { font-size: ${pixels}px; background-color: ${background ? 'rgba(0, 0, 0, 0.8)' : 'transparent'}; }`
  }

  const observer = new ResizeObserver(update)
  observer.observe(video)
  video.addEventListener('loadedmetadata', update)
  video.addEventListener('resize', update)
  document.addEventListener('fullscreenchange', update)
  update()

  return {
    set(nextSize: NativeSubtitleSize, nextBackground: boolean) {
      size = nextSize
      background = nextBackground
      update()
    },
    dispose() {
      if (disposed) return
      disposed = true
      observer.disconnect()
      video.removeEventListener('loadedmetadata', update)
      video.removeEventListener('resize', update)
      document.removeEventListener('fullscreenchange', update)
      delete video.dataset.subtitleStyle
      style.remove()
    }
  }
}
