/** The class name of a job's message as words: `ScanLibraryCommand` is "Scan library". */
export function jobNameText(className: string): string {
  const words = className
    .replace(/(.)(?:Command|Message)$/, '$1')
    .match(/OAuth|[A-Z]{2,}(?![a-z])|[A-Z]?[^A-Z]+|[A-Z]/g) ?? []

  return words
    .map((word, index) => (index === 0 || word === 'OAuth' || /^[A-Z]{2}/.test(word) ? word : word.toLowerCase()))
    .join(' ')
}
