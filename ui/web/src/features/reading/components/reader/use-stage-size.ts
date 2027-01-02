import { useLayoutEffect, type RefObject } from 'react'
import { resizeStage, type ReaderChange } from './reader-state'

/** Tells the reader how much room its pages have. */
export function useStageSize(stage: RefObject<HTMLElement | null>, change: (change: ReaderChange) => void): void {
  useLayoutEffect(() => {
    const element = stage.current
    if (!element) return
    const measure = () => change(resizeStage({ width: element.clientWidth, height: element.clientHeight }))
    const observer = new ResizeObserver(measure)
    measure()
    observer.observe(element)

    return () => observer.disconnect()
  }, [stage, change])
}
