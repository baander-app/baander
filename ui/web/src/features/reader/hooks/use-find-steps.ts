import { useState } from 'react'

interface FindStepsOptions {
  /** The searched words. Others begin without a chosen find. */
  query: string
  /** The finds in the order of the pages. */
  count: number
  /** Whether nobody has turned or jumped elsewhere since the last step. */
  isStepping: boolean
  /** The first find in sight or behind it, or -1 when all of them lie before. */
  nextInSight: number
  /** Leads to a find. */
  onGo: (index: number) => void
}

/** Leads from find to find: from the chosen one on, or from what is in sight once somebody has read on. */
export function useFindSteps({ query, count, isStepping, nextInSight, onGo }: FindStepsOptions) {
  const [last, setLast] = useState({ query: '', index: 0 })
  const chosen = isStepping && last.query === query && last.index < count ? last.index : null
  const neighbour = (step: 1 | -1) => {
    if (chosen !== null) return chosen + step

    const next = nextInSight === -1 ? count : nextInSight

    return step > 0 ? next : next - 1
  }
  const hasNext = (step: 1 | -1) => neighbour(step) >= 0 && neighbour(step) < count
  const choose = (index: number) => {
    setLast({ query, index })
    onGo(index)
  }

  return {
    chosen,
    hasPrevious: hasNext(-1),
    hasNext: hasNext(1),
    choose,
    step: (step: 1 | -1) => { if (hasNext(step)) choose(neighbour(step)) },
  }
}

export type FindSteps = ReturnType<typeof useFindSteps>
