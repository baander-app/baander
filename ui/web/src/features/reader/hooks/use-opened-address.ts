import { useState } from 'react'
import { useLocation, useNavigate, useSearchParams, type Location } from 'react-router-dom'

/** What the entry of the history keeps when another address takes its place. */
export interface OpenedEntry {
  /** Whether nothing of the application lies behind it. */
  startsVisit: boolean
}

function openedEntry({ key, state }: Location): OpenedEntry {
  return { startsVisit: key === 'default' || (state as OpenedEntry | null)?.startsVisit === true }
}

/**
 * What the address of the reader asks for. The place goes from it as soon as the member turns to another
 * page, so that a reload opens where they stopped. The searched words stay, with the finds that they mark.
 *
 * @param placeNames the parameters that name the place
 * @param readPlace reads it from them, or null where the member stopped
 */
export function useOpenedAddress<Place>(
  placeNames: readonly [string, ...string[]],
  readPlace: (params: URLSearchParams) => Place | null,
) {
  const [params, setParams] = useSearchParams()
  const navigate = useNavigate()
  const location = useLocation()
  // Both are taken once: a change of the address gives the same entry another key, and the place goes.
  const [entry] = useState(() => openedEntry(location))
  const [asked] = useState(() => readPlace(params))
  const replace = (changes: Record<string, string>) => {
    const next = new URLSearchParams(params)
    for (const [name, value] of Object.entries(changes)) {
      if (value === '') next.delete(name)
      else next.set(name, value)
    }
    setParams(next, { replace: true, state: entry })
  }

  return {
    asked,
    forgetPlace: () => {
      if (params.has(placeNames[0])) replace(Object.fromEntries(placeNames.map(name => [name, ''])))
    },
    searched: params.get('q') ?? '',
    search: (words: string) => replace({ q: words }),
    /** @param home where a visit goes that began in the reader */
    leave: (home: string) => {
      if (entry.startsVisit) navigate(home)
      else navigate(-1)
    },
    /** Opens another address in the place of this one. */
    openInPlace: (route: string) => { navigate(route, { replace: true, state: entry }) },
  }
}
