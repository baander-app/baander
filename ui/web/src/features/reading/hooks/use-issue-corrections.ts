import type { RefObject } from 'react'
import { useCorrections } from '@/shared/hooks/use-corrections'
import type { OpenCorrection } from '../lib/issue-corrections'

/** The open correction of an issue. `fallback` takes the focus when the opening control is gone. */
export function useIssueCorrections(fallback: RefObject<HTMLElement | null>) {
  return useCorrections<OpenCorrection>(() => fallback.current)
}
