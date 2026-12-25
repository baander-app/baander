import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'
import type { AccentColor, ThemeMood } from '@/shared/theme/theme.types'

/**
 * The account's stored choice of one appearance setting. A choice the server did not store stays in
 * force while the server still holds the value it held before, is sent again with each read, and
 * gives way once another page has changed the value.
 */
class AppearanceChoice<T extends string> {
  private readonly put: (value: T) => Promise<unknown>
  private server: T | undefined
  private unstored: T | undefined

  constructor(put: (value: T) => Promise<unknown>) {
    this.put = put
  }

  /** Never rejects: a refused choice is kept for the next read. */
  async save(value: T): Promise<void> {
    const owner = captureOwnership()
    try {
      await this.put(value)
      if (!isCurrentOwnership(owner)) return
      this.server = value
      this.unstored = undefined
    } catch {
      if (isCurrentOwnership(owner)) this.unstored = value
    }
  }

  /** Takes the value the server holds, and returns the one to show. */
  read(server: T): T {
    if (server !== this.server) this.unstored = undefined
    this.server = server
    if (this.unstored === undefined) return server
    const choice = this.unstored
    this.save(choice)
    return choice
  }

  forget(): void {
    this.server = undefined
    this.unstored = undefined
  }
}

export const moodChoice = new AppearanceChoice<ThemeMood>((mood) => AXIOS_INSTANCE.put('/api/user/theme-mood/', { mood }))
export const accentChoice = new AppearanceChoice<AccentColor>((color) => AXIOS_INSTANCE.put('/api/user/accent-color/', { color }))
