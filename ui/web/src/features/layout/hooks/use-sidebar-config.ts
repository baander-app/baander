import { replaceEqualDeep } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { useCallback, useEffect } from 'react'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'
import { useLiveCoordinator } from '@/shared/live/context'
import { useLiveOutageStore } from '@/shared/live/outage-store'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import type { LiveQueryCoordinator } from '@/shared/live/query-coordinator'
import { useSidebarStore } from '../stores/sidebar-store'
import type { MediaType } from '../stores/media-mode-store'
import { ALL_SCHEMAS } from '../schemas'
import type { MediaSidebarSchema } from '../schemas/types'

interface SharedReader {
  users: number
  stop: () => void
}

const WITHOUT_COORDINATOR = {}

/** The coordinator refuses a second reader of the same data, so everything that uses a media type's sections shares one. */
const sharedReaders = new WeakMap<object, Map<MediaType, SharedReader>>()

function readersOf(coordinator: LiveQueryCoordinator | null): Map<MediaType, SharedReader> {
  const owner = coordinator ?? WITHOUT_COORDINATOR
  const readers = sharedReaders.get(owner) ?? new Map<MediaType, SharedReader>()
  sharedReaders.set(owner, readers)
  return readers
}

/** The sections to use of an answer: one that has none stands for the defaults. */
function answeredSchema(media: MediaType, data: unknown): MediaSidebarSchema {
  const schema = (data as { data?: MediaSidebarSchema } | null)?.data
  if (!Array.isArray(schema?.sections)) throw new Error('The answer holds no sidebar sections')
  return schema.sections.length > 0 ? schema : ALL_SCHEMAS[media]
}

function startReader(media: MediaType, coordinator: LiveQueryCoordinator | null): () => void {
  const controller = new AbortController()
  const read = async (signal: AbortSignal) => {
    const owner = captureOwnership()
    const current = () => !signal.aborted && !controller.signal.aborted && isCurrentOwnership(owner)
    try {
      const response = await AXIOS_INSTANCE.get(apiPath`/api/user/sidebar-config/${media}`, { signal })
      if (!current()) return
      const { schemas, setSchema } = useSidebarStore.getState()
      setSchema(media, replaceEqualDeep(schemas[media], answeredSchema(media, response.data)))
    } catch (error) {
      if (!current()) return
      const refused = isAxiosError(error) && [403, 404].includes(error.response?.status ?? 0)
      useSidebarStore.getState().setReadFailed(media, refused ? 'refused' : 'failed')
      if (coordinator) throw error
    }
  }
  const unregister = coordinator?.registerAdapter({
    id: `sidebar:${media}`,
    family: 'preferences',
    isActive: () => true,
    read,
  })
  if (!coordinator) read(controller.signal).catch(() => undefined)

  return () => {
    controller.abort()
    unregister?.()
  }
}

function shareReader(media: MediaType, coordinator: LiveQueryCoordinator | null): () => void {
  const readers = readersOf(coordinator)
  const reader = readers.get(media) ?? { users: 0, stop: startReader(media, coordinator) }
  reader.users++
  readers.set(media, reader)

  return () => {
    reader.users--
    if (reader.users > 0) return
    readers.delete(media)
    reader.stop()
  }
}

/** Reads the sections of a media type and keeps them current while the caller is mounted. */
export function useSidebarConfig(media: MediaType) {
  const coordinator = useLiveCoordinator()
  const read = useSidebarStore((state) => state.reads[media])
  // The coordinator starts no read while the server cannot be reached.
  const unreachable = useLiveOutageStore((state) => state.since !== null)

  useEffect(() => shareReader(media, coordinator), [media, coordinator])

  /** A new reader starts at once, where the coordinator would let a failed one wait. */
  const retry = useCallback(() => {
    const reader = readersOf(coordinator).get(media)
    if (!reader) return
    reader.stop()
    useSidebarStore.getState().clearRead(media)
    reader.stop = startReader(media, coordinator)
  }, [media, coordinator])

  return {
    /** Whether the fallback sections might still give way to the member's own. */
    isLoading: read === undefined && !unreachable,
    read,
    retry,
  }
}
