import { create } from 'zustand'

export interface NativeReceiverState {
  supported: boolean
  available: boolean
  wireless: boolean
  paused: boolean
  targetKind: 'song' | 'video' | null
}

/** Browser-native receiver route state (Safari AirPlay), shared by the media elements and the destination menu. */
export const useNativeReceiverStore = create<NativeReceiverState>()(() => ({
  supported: false,
  available: false,
  wireless: false,
  paused: false,
  targetKind: null,
}))
