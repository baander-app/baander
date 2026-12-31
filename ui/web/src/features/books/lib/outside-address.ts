export interface OutsideAddress {
  /** What the question names, such as "baander.app". */
  name: string
  href: string
}

/** Where a link out of a book leads. A book can hold any address, and only those of the web and of mail are opened. */
export function outsideAddress(address: string): OutsideAddress | null {
  if (!URL.canParse(address)) return null
  const { protocol, host, pathname, href } = new URL(address)
  if (protocol === 'https:' || protocol === 'http:') return { name: host, href }

  return protocol === 'mailto:' ? { name: pathname, href } : null
}
