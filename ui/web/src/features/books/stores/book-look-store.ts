import { useMemo } from 'react'
import { create } from 'zustand'
import { persist } from 'zustand/middleware'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import type { PageLayout } from '@/features/reader/lib/page-layouts'
import type { PagePaper } from '@/features/reader/lib/paper'
import { withStoreDebug } from '@/shared/stores/debug'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

/** The sizes of the text, in percent of what the publisher set. */
export const TEXT_SIZES = [70, 80, 90, 100, 110, 125, 150, 175, 200, 250, 300] as const

export type TextSize = (typeof TEXT_SIZES)[number]

/** How a member reads on this device, in every book. */
export interface BookLook {
  pages: PageLayout
  size: TextSize
  margins: 'narrow' | 'normal' | 'wide'
  lines: 'printed' | 'wide' | 'wider'
  /** Leaves out the fonts and colors of the publisher, for one of the other typefaces. */
  simple: boolean
  /** What simple text is set in. It stays while the text stands as printed. */
  typeface: 'sans' | 'serif' | 'readable'
  paper: PagePaper
  /** The list that the panel showed last. */
  list: 'contents' | 'bookmarks'
}

/** What 100 % is where the publisher keeps the browser's size, in CSS pixels. */
const ORDINARY_SIZE = 18

export function textSizeInPx(size: TextSize): number {
  return ORDINARY_SIZE * size / 100
}

export const DEFAULT_LOOK: BookLook = {
  pages: 'fitting',
  size: 100,
  margins: 'normal',
  lines: 'printed',
  simple: false,
  typeface: 'sans',
  paper: 'printed',
  list: 'contents',
}

/** The size after or before `size`, or the same at the end of the row. */
export function nextSize(size: TextSize, step: 1 | -1): TextSize {
  return TEXT_SIZES[TEXT_SIZES.indexOf(size) + step] ?? size
}

interface BookLookState {
  /** The choices of each account that reads on this device. One that an earlier version stored lacks the later fields. */
  looks: Readonly<Record<string, Partial<BookLook>>>
  choose: (account: string, choice: Partial<BookLook>) => void
}

export const useBookLookStore = create<BookLookState>()(
  withStoreDebug('books.book-look', persist(
    withNoopGuard((set, get) => ({
      looks: {},

      choose: (account, choice) => {
        const { looks } = get()
        set({ looks: { ...looks, [account]: { ...DEFAULT_LOOK, ...looks[account], ...choice } } })
      },
    })),
    {
      name: 'baander-book-look',
      storage: createSelectiveJSONStorage(),
      version: 1,
      partialize: ({ looks }) => ({ looks }),
    },
  )),
)

/** The look of the member who is signed in, and how they change it. */
export function useBookLook() {
  const account = useAuthStore(({ user }) => user?.publicId ?? '')
  const stored = useBookLookStore(({ looks }) => looks[account])
  const look = useMemo<BookLook>(() => ({ ...DEFAULT_LOOK, ...stored }), [stored])
  const choose = useBookLookStore(state => state.choose)

  return { look, chooseLook: (choice: Partial<BookLook>) => choose(account, choice) }
}
