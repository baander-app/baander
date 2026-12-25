import { createElement, Fragment, type ReactElement } from 'react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { MemoryRouter, Route, Routes, useLocation } from 'react-router-dom'
import { render } from '../../../../../tests/test-utils'
import { PartyEntryPrompts } from '../../components/PartyEntryPrompts'
import { registerPartySocket, type PartySocket } from '../../services/party-socket'
import { usePartyStore } from '../../stores/party-store'

export { OTHER_PARTY_ID, PARTY_ID, fakeServer, preview, requestLapse } from './party-entry-server'

/** Registers the party socket as the entry flow reaches it, following a party as the real one does. */
export function registerFakeSocket(): () => void {
  const socket = {
    follow: (partyId: string) => usePartyStore.getState().follow(partyId),
    unfollow: () => usePartyStore.getState().unfollow(),
  }
  return registerPartySocket(socket as unknown as PartySocket)
}

/** Stubs `matchMedia` for a window of the width; only max-width queries are answered. */
export function setWindowWidth(width: number): void {
  window.matchMedia = ((query: string) => {
    const limit = /max-width:\s*(\d+)px/.exec(query)
    return {
      matches: limit !== null && width <= Number(limit[1]),
      media: query,
      onchange: null,
      addEventListener: () => undefined,
      removeEventListener: () => undefined,
      addListener: () => undefined,
      removeListener: () => undefined,
      dispatchEvent: () => false,
    }
  }) as typeof window.matchMedia
}

function LocationProbe() {
  const location = useLocation()
  return createElement('output', { 'aria-label': 'Location' }, location.pathname)
}

/**
 * Renders the routes at the entry, with the app's entry prompts beside them as the app shell
 * mounts them, and a probe of where the router stands.
 */
export function renderRoutes(routes: { path: string; element: ReactElement }[], entry: string) {
  const client = new QueryClient({
    defaultOptions: {
      // The app's client keeps an answer for five minutes too.
      queries: { retry: false, staleTime: 5 * 60_000 },
      mutations: { retry: false },
    },
  })
  const page = (element: ReactElement) => createElement(Fragment, null, element, createElement(LocationProbe), createElement(PartyEntryPrompts))
  const result = render(createElement(QueryClientProvider, { client },
    createElement(MemoryRouter, { initialEntries: [entry] },
      createElement(Routes, null,
        ...routes.map(route => createElement(Route, {
          key: route.path,
          path: route.path,
          element: page(route.element),
        }))))))
  return {
    ...result,
    client,
  }
}
