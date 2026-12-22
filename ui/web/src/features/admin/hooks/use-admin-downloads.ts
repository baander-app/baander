import { useMutation } from '@tanstack/react-query'
import {
  deleteAdminDownloadsDiscard,
  getGetAdminDownloadsListQueryKey,
  useGetAdminDownloadsList,
} from '@/shared/api-client/gen/endpoints'
import { useAdminMutationTools } from './use-admin-mutation'

/** The live family whose sampler refreshes the admin download list while it is visible. */
const DOWNLOAD_OVERVIEW_FAMILIES = ['admin-media'] as const

/** Every member's downloads with their storage use, as administrators see them. */
export function useAdminDownloads() {
  return useGetAdminDownloadsList({
    query: {
      select: (response) => ({
        downloads: response.data ?? [],
        meta: response.meta,
      }),
    },
  })
}

/** Discards any member's download; the list refreshes whether or not the discard succeeds. */
export function useDiscardDownload() {
  const live = useAdminMutationTools(DOWNLOAD_OVERVIEW_FAMILIES)

  return useMutation({
    mutationFn: (download: string) => live.run(() => deleteAdminDownloadsDiscard(download)),
    onSettled: () => live.invalidate(getGetAdminDownloadsListQueryKey()),
  })
}
