/** The longest query that the server takes. */
export const MAX_QUERY_LENGTH = 200

/** Words from a page as a search takes them: in one line, and no more than it accepts. */
export const searchable = (text: string) => text.replaceAll(/\s+/g, ' ').trim().slice(0, MAX_QUERY_LENGTH)
