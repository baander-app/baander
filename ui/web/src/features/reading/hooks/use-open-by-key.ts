import type { KeyboardEvent } from 'react'
import { useNavigate } from 'react-router-dom'

/** Enter and Space open the route of a cover whose click only previews it. */
export function useOpenByKey(route: string) {
  const navigate = useNavigate()

  return (event: KeyboardEvent<HTMLButtonElement>) => {
    if (event.key !== 'Enter' && event.key !== ' ') return
    event.preventDefault()
    navigate(route)
  }
}
