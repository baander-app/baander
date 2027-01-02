/** The languages that a title can be given, those that the server cannot find included, by their codes of two letters. */
const CODES = `
  af ar be bg bn bs ca cs cy da de el en es et eu fa fi fo fr ga gl he hi hr hu hy id is it ja ka kk kl ko lb lt lv mk
  mn ms mt ne nl nn no pl pt ro ru se sk sl sq sr sv sw ta th tr uk ur uz vi zh
`.trim().split(/\s+/)

const names = new Intl.DisplayNames(['en'], { type: 'language' })

export interface NamedLanguage {
  code: string
  name: string
}

/** The languages by name, with the one that a title has already, which the console may have taken from a longer list. */
export function languagesWith(current: string | null): NamedLanguage[] {
  return [...new Set(current === null ? CODES : [...CODES, current])]
    .map(code => ({ code, name: names.of(code) ?? code }))
    .sort((one, other) => one.name.localeCompare(other.name, 'en'))
}
