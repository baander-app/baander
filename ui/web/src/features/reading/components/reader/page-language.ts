import { createContext, use } from 'react'

/** The language of the words on the pages of the open issue; null while it is not known. */
export const PageLanguage = createContext<string | null>(null)

/** The `lang` of such words. An empty one keeps a screen reader from taking them for the language of the application. */
export function usePageLang(): string {
  return use(PageLanguage) ?? ''
}
