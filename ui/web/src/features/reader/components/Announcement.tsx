import { VisuallyHidden } from 'radix-ui'

export interface Spoken {
  count: number
  text: string
}

/** Tells a screen reader what a sighted reader sees. */
export function Announcement({ text }: { text: string }) {
  return <VisuallyHidden.Root role="status" aria-live="polite">{text}</VisuallyHidden.Root>
}

/** What was said last. A space more makes another text of a word that comes twice, so that it is announced again. */
export function SpokenText({ spoken: { text, count } }: { spoken: Spoken }) {
  return <Announcement text={text && text + (count % 2 === 0 ? '' : '\u00a0')} />
}
