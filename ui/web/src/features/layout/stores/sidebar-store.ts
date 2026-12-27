import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { withStoreDebug } from '@/shared/stores/debug'
import { create } from 'zustand'
import type { MediaSidebarSchema } from '../schemas/types'
import { ALL_SCHEMAS } from '../schemas'
import type { MediaType } from './media-mode-store'

export interface SidebarItemData {
  id: string
  type: 'page_link' | 'smart_filter' | 'panel_action'
  label: string
  icon: string
  config: Record<string, unknown>
}

/** How the read of the server's sections went: refused is a sidebar the server no longer gives this account. */
export type SidebarRead = 'succeeded' | 'failed' | 'refused'

interface SidebarState {
  isEditorOpen: boolean
  /** The server's sections of the media types whose read succeeded, and the fallback ones of the others. */
  schemas: Record<MediaType, MediaSidebarSchema>
  /** Media types without an entry have not been read yet. */
  reads: Partial<Record<MediaType, SidebarRead>>
  resetForPrincipal: () => void
  setEditorOpen: (open: boolean) => void
  /** Takes the sections the server answered. */
  setSchema: (media: MediaType, schema: MediaSidebarSchema) => void
  /** Records a read without an answer. Sections that were read before outlive it, unless the server refused them. */
  setReadFailed: (media: MediaType, read: Exclude<SidebarRead, 'succeeded'>) => void
  /** Forgets how the last read went, before another one. */
  clearRead: (media: MediaType) => void
}

export const useSidebarStore = create<SidebarState>()(withStoreDebug('layout.sidebar', withNoopGuard((set) => ({
  isEditorOpen: false,
  schemas: { ...ALL_SCHEMAS },
  reads: {},
  resetForPrincipal: () => set({
    schemas: { ...ALL_SCHEMAS },
    reads: {},
    isEditorOpen: false,
  }),
  setEditorOpen: (isEditorOpen) => set({ isEditorOpen }),
  setSchema: (media, schema) => set((state) => {
    if (state.schemas[media] === schema && state.reads[media] === 'succeeded') return state
    return {
      schemas: { ...state.schemas, [media]: schema },
      reads: { ...state.reads, [media]: 'succeeded' },
    }
  }),
  setReadFailed: (media, read) => set((state) => {
    const previous = state.reads[media]
    if (previous === read || (read === 'failed' && previous !== undefined)) return state
    return {
      schemas: { ...state.schemas, [media]: ALL_SCHEMAS[media] },
      reads: { ...state.reads, [media]: read },
    }
  }),
  clearRead: (media) => set((state) => ({ reads: { ...state.reads, [media]: undefined } })),
}))))
