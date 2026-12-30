import { useSearchParams, type To } from 'react-router-dom'
import type { PageResponse } from '@/shared/api-client/answers'

/** The page of a list, kept in the address so that Back returns to it. */
export function usePageParam() {
  const [params, setParams] = useSearchParams()
  const requested = Number(params.get('page') ?? 1)
  const page = Number.isSafeInteger(requested) && requested > 0 ? requested : 1

  function at(value: number): URLSearchParams {
    const next = new URLSearchParams(params)
    next.set('page', String(value))
    return next
  }

  return {
    page,
    changePage: (value: number) => setParams(at(value)),
    /** The address of the last page, for a list that became shorter than the page asked for. */
    beyond: (meta?: PageResponse<unknown>['meta']): To | null => (
      meta && meta.last_page > 0 && meta.current_page === page && page > meta.last_page
        ? { search: at(meta.last_page).toString() }
        : null
    ),
  }
}
