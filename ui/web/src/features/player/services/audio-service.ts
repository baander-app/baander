import { AudioProcessor } from './audio-processor'

class AudioService {
  private processor: AudioProcessor | null = null
  private processorListeners = new Set<() => void>()
  private isInitialized = false
  private connectionGeneration = 0

  public initialize() {
    if (this.isInitialized) return

    try {
      this.processor = new AudioProcessor()
      this.isInitialized = true
      this.processorListeners.forEach(listener => listener())
    } catch (error) {
      console.error('[AudioService] Failed to create AudioProcessor:', error)
      throw error
    }
  }

  public async connectAudioElement(audioElement: HTMLAudioElement) {
    if (!this.processor) {
      this.initialize()
    }

    const processor = this.processor
    if (!processor || !audioElement.src) return
    const generation = ++this.connectionGeneration
    const isCurrent = () => this.processor === processor && this.connectionGeneration === generation

    try {
      await processor.connectAudioElement(audioElement)
    } catch (error) {
      if (!isCurrent()) return
      // Native source creation is one-shot; passive mode cannot undo capture.
      throw error
    }
    if (!isCurrent()) return

    try {
      const { reapplyAllEqState } = await import('@/features/equalizer/stores/eq-reapply')
      if (!isCurrent()) return
      reapplyAllEqState()
    } catch (error) {
      if (isCurrent()) console.error('[AudioService] Failed to apply audio preferences:', error)
    }
  }

  public async connectDualAudioElements(elementA: HTMLAudioElement, elementB: HTMLAudioElement) {
    if (!this.processor) {
      this.initialize()
    }
    const processor = this.processor
    if (!processor) return
    const generation = ++this.connectionGeneration
    const isCurrent = () => this.processor === processor && this.connectionGeneration === generation

    try {
      await processor.connectDualAudioElements(elementA, elementB)
    } catch (error) {
      if (!isCurrent()) return
      // Native source creation is one-shot; passive mode cannot undo capture.
      throw error
    }
    if (!isCurrent()) return

    try {
      const { reapplyAllEqState } = await import('@/features/equalizer/stores/eq-reapply')
      if (!isCurrent()) return
      reapplyAllEqState()
    } catch (error) {
      if (isCurrent()) console.error('[AudioService] Failed to apply audio preferences:', error)
    }
  }

  public fenceOutput(): void {
    this.connectionGeneration++
    this.processor?.fenceOutput()
  }

  public rearmOutput(): void {
    this.processor?.rearmOutput()
  }

  public setPlayingState(isPlaying: boolean) {
    this.processor?.setPlayingState(isPlaying)
  }

  public async resumeContextIfNeeded(): Promise<void> {
    return this.processor?.resumeContextIfNeeded()
  }

  public subscribeProcessor(listener: () => void): () => void {
    this.processorListeners.add(listener)
    return () => { this.processorListeners.delete(listener) }
  }

  public getProcessor(): AudioProcessor | null {
    return this.processor
  }

  public destroy() {
    this.connectionGeneration++
    this.processor?.destroy()
    this.processor = null
    this.isInitialized = false
    this.processorListeners.forEach(listener => listener())
  }
}

export const audioService = new AudioService()
