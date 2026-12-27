import { describe, it, expect, beforeEach } from 'vitest'
import { useSidebarStore } from '@/features/layout/stores/sidebar-store'
import { ALL_SCHEMAS } from '@/features/layout/schemas'

beforeEach(() => {
  useSidebarStore.setState({
    schemas: { ...ALL_SCHEMAS },
    reads: {},
    isEditorOpen: false,
  })
})

describe('sidebar-store (extended)', () => {
  describe('schemas', () => {
    it('schemas initialize from ALL_SCHEMAS', () => {
      expect(useSidebarStore.getState().schemas).toEqual(ALL_SCHEMAS)
    })

    it('setSchema updates a single media type schema', () => {
      const customSchema = { ...ALL_SCHEMAS.music, sections: [] }
      useSidebarStore.getState().setSchema('music', customSchema)
      expect(useSidebarStore.getState().schemas.music.sections).toEqual([])
    })
  })

  describe('reads', () => {
    const customSchema = { ...ALL_SCHEMAS.music, sections: [] }

    it('records per media type that the server answered, also when it answered what was there', () => {
      useSidebarStore.getState().setSchema('music', ALL_SCHEMAS.music)
      expect(useSidebarStore.getState().reads).toEqual({ music: 'succeeded' })
    })

    it('keeps the sections of an earlier answer when a later read fails', () => {
      useSidebarStore.getState().setSchema('music', customSchema)
      useSidebarStore.getState().setReadFailed('music', 'failed')
      expect(useSidebarStore.getState().schemas.music).toBe(customSchema)
      expect(useSidebarStore.getState().reads.music).toBe('succeeded')
    })

    it('drops the sections that the server refuses, until it answers again', () => {
      useSidebarStore.getState().setSchema('music', customSchema)
      useSidebarStore.getState().setReadFailed('music', 'refused')
      useSidebarStore.getState().setReadFailed('music', 'failed')
      expect(useSidebarStore.getState().schemas.music).toBe(ALL_SCHEMAS.music)
      expect(useSidebarStore.getState().reads.music).toBe('refused')
      useSidebarStore.getState().setSchema('music', customSchema)
      expect(useSidebarStore.getState().reads.music).toBe('succeeded')
    })
  })
})

it('removes account-specific schemas and editor state on ownership reset', () => {
  useSidebarStore.getState().setSchema('music', { ...ALL_SCHEMAS.music, sections: [] })
  useSidebarStore.getState().setEditorOpen(true)
  useSidebarStore.getState().setReadFailed('movies', 'refused')

  useSidebarStore.getState().resetForPrincipal()

  expect(useSidebarStore.getState()).toMatchObject({
    schemas: ALL_SCHEMAS,
    isEditorOpen: false,
    reads: {},
  })
})
