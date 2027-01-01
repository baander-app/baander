import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { withStoreDebug } from '@/shared/stores/debug'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

const KEPT = 10
const NONE: readonly string[] = []

interface LastSearchesState {
  /** What each account searched for in issues and books on this device, the last words first. */
  searches: Readonly<Record<string, readonly string[]>>
  remember: (account: string, words: string) => void
  forget: (account: string) => void
}

export const useLastSearchesStore = create<LastSearchesState>()(
  withStoreDebug('reader.last-searches', persist(
    withNoopGuard((set, get) => ({
      searches: {},

      remember: (account, words) => {
        const { searches } = get()
        const others = (searches[account] ?? NONE).filter(other => other !== words)
        set({ searches: { ...searches, [account]: [words, ...others].slice(0, KEPT) } })
      },

      forget: account => {
        set({ searches: Object.fromEntries(Object.entries(get().searches).filter(([other]) => other !== account)) })
      },
    })),
    {
      name: 'baander-reader-searches',
      storage: createSelectiveJSONStorage(),
      version: 1,
      partialize: ({ searches }) => ({ searches }),
    },
  )),
)

/** The last searches of the member who is signed in. */
export function useLastSearches() {
  const account = useAuthStore(({ user }) => user?.publicId ?? '')
  const searches = useLastSearchesStore(state => state.searches[account]) ?? NONE
  const { remember, forget } = useLastSearchesStore.getState()

  return { searches, remember: (words: string) => remember(account, words), forget: () => forget(account) }
}
