/** The code of a page did not load, for example because an update replaced the files an open page names. */
export class PageCodeError extends Error {
  constructor(cause: unknown) {
    super('The code of the page did not load.', { cause })
    this.name = 'PageCodeError'
  }
}
