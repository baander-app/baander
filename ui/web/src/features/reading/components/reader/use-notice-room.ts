import { useEffect } from 'react'

/** Lifts the application's notices above the lower bar of the reader and the buttons over it. */
export function useNoticeRoom(): void {
  useEffect(() => {
    const { style } = document.documentElement
    style.setProperty('--notice-lift', '6.75rem')

    return () => { style.removeProperty('--notice-lift') }
  }, [])
}
