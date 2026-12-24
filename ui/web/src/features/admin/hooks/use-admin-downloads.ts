import { useInfiniteQuery, useMutation } from '@tanstack/react-query'
import {
  deleteAdminDownloadsDiscard,
  getAdminDownloadsList,
  getGetAdminDownloadsListQueryKey,
} from '@/shared/api-client/gen/endpoints'
import { useAdminMutationTools } from './use-admin-mutation'

/** The live family whose sampler refreshes the admin download list while it is visible. */
const DOWNLOAD_OVERVIEW_FAMILIES = ['admin-media'] as const

/** Every member's downloads, a page at a time, with their storage use, as administrators see them. */
export function useAdminDownloads() {
  return useInfiniteQuery({
    queryKey: getGetAdminDownloadsListQueryKey(),
    initialPageParam: undefined as string | undefined,
    queryFn: ({ pageParam, signal }) => getAdminDownloadsList({ cursor: pageParam }, { signal }),
    getNextPageParam: (page) => page.meta?.nextCursor ?? undefined,
    select: ({ pages }) => ({
      downloads: pages.flatMap((page) => page.data ?? []),
      meta: pages.at(-1)?.meta,
    }),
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
