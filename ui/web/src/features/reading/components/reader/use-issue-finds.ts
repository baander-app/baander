import { useFindSteps } from '@/features/reader/hooks/use-find-steps'
import { useIssueSearch } from '../../services/use-reader-queries'

interface IssueFindsOptions {
  issueId: string
  /** The searched words, which are empty where the issue has none. */
  query: string
  firstShown: number
  /** Whether nobody has turned or jumped elsewhere since the last step. */
  isStepping: boolean
  /** Leads to a page with finds. */
  onGo: (page: number) => void
}

/** The pages that hold the searched words, and the way from one to the next. */
export function useIssueFinds({ issueId, query, firstShown, isStepping, onGo }: IssueFindsOptions) {
  const { data: search } = useIssueSearch(issueId, query)
  const pages = search?.pages.map(({ page }) => page).sort((one, other) => one - other) ?? []
  const steps = useFindSteps({
    query,
    count: pages.length,
    isStepping,
    nextInSight: pages.findIndex(page => page >= firstShown),
    onGo: index => onGo(pages[index]),
  })

  return { pages, steps, chosenPage: steps.chosen === null ? null : pages[steps.chosen] }
}
