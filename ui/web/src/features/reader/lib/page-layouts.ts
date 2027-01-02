/** One page, two pages, or two where they fit, which turn; or all of them one below the other. */
export type PageLayout = 'one' | 'two' | 'fitting' | 'scroll'

export const PAGE_LAYOUTS: readonly { value: PageLayout; name: string }[] = [
  { value: 'fitting', name: 'Two where they fit' },
  { value: 'one', name: 'One page' },
  { value: 'two', name: 'Two pages' },
  { value: 'scroll', name: 'Scroll' },
]
