/** An instant as a date and time in the interface language, such as "Dec 14, 2026, 6:00 PM" in English. */
export function formatDateTime(instant: string, language: string): string {
  return new Intl.DateTimeFormat(language, { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(instant))
}
