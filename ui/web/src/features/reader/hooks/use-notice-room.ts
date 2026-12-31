import { useEffect } from 'react'

/** Lifts the application's notices above the lower bar of the reader and the buttons over it. */
export function useNoticeRoom(lift = '6.75rem'): void {
  useEffect(() => {
    const { style } = document.documentElement
    style.setProperty('--notice-lift', lift)

    return () => { style.removeProperty('--notice-lift') }
  }, [lift])
}
