import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { withStoreDebug } from '@/shared/stores/debug'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import type { PageFit } from '../components/reader/page-geometry'
import type { PageLayout } from '../components/reader/page-spreads'
import type { Publication } from '../api/types'

export type PagePaper = 'printed' | 'warm' | 'dimmed' | 'inverted'

/** How a member reads on this device, in every issue. */
export interface ReaderView {
  layout: PageLayout
  fit: PageFit
  paper: PagePaper
  /** The list that the panel showed last. */
  list: 'pages' | 'bookmarks'
}

export const DEFAULT_VIEW: ReaderView = { layout: 'fitting', fit: 'page', paper: 'printed', list: 'pages' }

export type ReadingDirection = 'leftToRight' | 'rightToLeft'

interface ReaderViewState {
  /** The choices of each account that reads on this device. */
  views: Readonly<Record<string, ReaderView>>
  /** The direction that an account chose for single titles, by the title's id. The others are read in their own. */
  directions: Readonly<Record<string, Readonly<Record<string, ReadingDirection>>>>
  choose: (account: string, choice: Partial<ReaderView>) => void
  /** @param direction null for the title's own */
  chooseDirection: (account: string, titleId: string, direction: ReadingDirection | null) => void
}

export const useReaderViewStore = create<ReaderViewState>()(
  withStoreDebug('reading.reader-view', persist(
    withNoopGuard((set, get) => ({
      views: {},
      directions: {},

      choose: (account, choice) => {
        const { views } = get()
        set({ views: { ...views, [account]: { ...DEFAULT_VIEW, ...views[account], ...choice } } })
      },

      chooseDirection: (account, titleId, direction) => {
        const { directions } = get()
        const others = Object.entries(directions[account] ?? {}).filter(([id]) => id !== titleId)
        const chosen = direction === null ? others : [...others, [titleId, direction]]
        set({ directions: { ...directions, [account]: Object.fromEntries(chosen) } })
      },
    })),
    {
      name: 'baander-reader-view',
      storage: createSelectiveJSONStorage(),
      version: 1,
      partialize: ({ views, directions }) => ({ views, directions }),
    },
  )),
)

/** The view of the member who is signed in, and how they change it. */
export function useReaderView() {
  const account = useAuthStore(({ user }) => user?.publicId ?? '')
  const view = useReaderViewStore(({ views }) => views[account]) ?? DEFAULT_VIEW
  const choose = useReaderViewStore(state => state.choose)

  return { view, chooseView: (choice: Partial<ReaderView>) => choose(account, choice) }
}

/** The direction in which the member reads a title: the one they chose for it on this device, else its own. */
export function useReadingDirection(title: Pick<Publication, 'publicId' | 'rightToLeft'>) {
  const { publicId, rightToLeft: isTitleRightToLeft } = title
  const account = useAuthStore(({ user }) => user?.publicId ?? '')
  const chosen = useReaderViewStore(({ directions }) => directions[account]?.[publicId])
  const choose = useReaderViewStore(state => state.chooseDirection)

  return {
    rightToLeft: chosen === undefined ? isTitleRightToLeft : chosen === 'rightToLeft',
    chooseDirection: (rightToLeft: boolean) => {
      const direction = rightToLeft ? 'rightToLeft' : 'leftToRight'
      choose(account, publicId, rightToLeft === isTitleRightToLeft ? null : direction)
    },
  }
}
