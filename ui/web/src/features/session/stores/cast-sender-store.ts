import { create } from 'zustand'

export interface CastSenderState {
  supported: boolean
  connected: boolean
  receiverName: string | null
  error: string | null
}

/** Browser Cast sender state shared by the destination menu and the Cast controls. */
export const useCastSenderStore = create<CastSenderState>()(() => ({
  supported: false,
  connected: false,
  receiverName: null,
  error: null,
}))
