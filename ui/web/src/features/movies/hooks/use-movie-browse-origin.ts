import { useLayoutEffect, useRef, type RefObject } from 'react'
import { useLocation } from 'react-router-dom'
import { useSelectionStore } from '@/features/catalog/stores/selection-store'
import { captureOwnership, isCurrentOwnership, type OwnershipStamp } from '@/shared/live/ownership'

interface MovieBrowsePosition {
  scrollTop: number
  selectedId: string
  movie: boolean
  ownership: OwnershipStamp
}

const positions = new Map<string, MovieBrowsePosition>()
let positionOwner = captureOwnership()

function currentPositions() {
  if (!isCurrentOwnership(positionOwner)) {
    positions.clear()
    positionOwner = captureOwnership()
  }
  return positions
}

function resultElement(container: HTMLElement, publicId: string) {
  const escaped = CSS.escape(publicId)
  return container.querySelector<HTMLElement>(`[data-movie-id="${escaped}"], [data-result-id="${escaped}"]`)
}

export function useMovieBrowseOrigin(
  container: RefObject<HTMLElement | null>,
  ready: boolean,
) {
  const location = useLocation()
  const restored = useRef<string | null>(null)
  const explicitNavigation = useRef(false)

  function remember(publicId: string, movie: boolean) {
    explicitNavigation.current = true
    currentPositions().set(location.key, {
      scrollTop: container.current?.scrollTop ?? 0,
      selectedId: publicId,
      movie,
      ownership: captureOwnership(),
    })
  }

  useLayoutEffect(() => {
    const element = container.current
    if (!element) return
    const scrollContainer = element
    const ownership = captureOwnership()
    explicitNavigation.current = false

    function rememberSelection() {
      const { selectedId, selectedType } = useSelectionStore.getState()
      if (!isCurrentOwnership(ownership) || explicitNavigation.current || selectedType !== 'movie' || !selectedId || !resultElement(scrollContainer, selectedId)) {
        return
      }
      currentPositions().set(location.key, {
        scrollTop: scrollContainer.scrollTop,
        selectedId,
        movie: true,
        ownership,
      })
    }

    element.addEventListener('scroll', rememberSelection, { passive: true })
    const unsubscribe = useSelectionStore.subscribe(rememberSelection)
    return () => {
      rememberSelection()
      element.removeEventListener('scroll', rememberSelection)
      unsubscribe()
    }
  }, [container, location.key])

  useLayoutEffect(() => {
    const position = currentPositions().get(location.key)
    if (!ready || !position || restored.current === location.key || !isCurrentOwnership(position.ownership)) {
      return
    }
    const element = container.current
    if (!element) return

    if (position.movie) {
      useSelectionStore.getState().select(position.selectedId, 'movie')
    }
    resultElement(element, position.selectedId)?.focus({ preventScroll: true })
    element.scrollTo({ top: position.scrollTop })
    restored.current = location.key
  }, [container, location.key, ready])

  return {
    rememberMovie: (publicId: string) => remember(publicId, true),
    rememberResult: (publicId: string) => remember(publicId, false),
  }
}
