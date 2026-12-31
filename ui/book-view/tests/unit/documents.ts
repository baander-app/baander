export function parse(source: string): Document {
  const document = new DOMParser().parseFromString(source, 'application/xhtml+xml')
  if (document.querySelector('parsererror')) throw new Error(`No XML: ${source}`)

  return document
}

/** A section with this in its body. */
export function sectionOf(body: string): Document {
  return parse(
    '<html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" xmlns:xlink="http://www.w3.org/1999/xlink">'
    + `<head><title>Never counted</title></head><body>${body}</body></html>`,
  )
}
