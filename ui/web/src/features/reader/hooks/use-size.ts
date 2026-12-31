import { useLayoutEffect, useState, type RefObject } from 'react'
import type { Size } from '../lib/geometry'

/** The size of an element, and nothing before it is measured. */
export function useSize(element: RefObject<HTMLElement | null>): Size {
  const [size, setSize] = useState<Size>({ width: 0, height: 0 })

  useLayoutEffect(() => {
    const measured = element.current
    if (!measured) return
    const measure = () => {
      const { clientWidth: width, clientHeight: height } = measured
      setSize(known => known.width === width && known.height === height ? known : { width, height })
    }
    const observer = new ResizeObserver(measure)
    measure()
    observer.observe(measured)

    return () => observer.disconnect()
  }, [element])

  return size
}
