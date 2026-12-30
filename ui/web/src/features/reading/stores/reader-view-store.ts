import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { withStoreDebug } from '@/shared/stores/debug'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import type { PageFit } from '../components/reader/page-geometry'
import type { PageLayout } from '../components/reader/page-spreads'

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

interface ReaderViewState {
  /** The choices of each account that reads on this device. */
  views: Readonly<Record<string, ReaderView>>
  choose: (account: string, choice: Partial<ReaderView>) => void
}

export const useReaderViewStore = create<ReaderViewState>()(
  withStoreDebug('reading.reader-view', persist(
    withNoopGuard((set, get) => ({
      views: {},

      choose: (account, choice) => {
        const { views } = get()
        set({ views: { ...views, [account]: { ...DEFAULT_VIEW, ...views[account], ...choice } } })
      },
    })),
    {
      name: 'baander-reader-view',
      storage: createSelectiveJSONStorage(),
      version: 1,
      partialize: ({ views }) => ({ views }),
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
