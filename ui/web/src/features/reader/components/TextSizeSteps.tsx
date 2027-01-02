import { Steps } from './ViewPanel'

interface TextSizeStepsProps<Size extends number> {
  /** In percent. */
  size: Size
  /** The size that is offered as the way back. */
  ordinary: Size
  /** The size after or before one, or the same at the end of the row. */
  nextSize: (size: Size, step: 1 | -1) => Size
  onChoose: (size: Size) => void
}

/** Makes the text larger or smaller by one step. */
export function TextSizeSteps<Size extends number>({ size, ordinary, nextSize, onChoose }: TextSizeStepsProps<Size>) {
  const steps = [
    { name: 'Larger', next: nextSize(size, 1) },
    { name: 'Smaller', next: nextSize(size, -1) },
    { name: `Back to ${ordinary}\u00a0%`, next: ordinary },
  ]

  return (
    <Steps
      label={`Text size, ${size}\u00a0%`}
      steps={steps.map(({ name, next }) => ({
        name,
        disabled: next === size,
        press: () => onChoose(next),
      }))}
    />
  )
}
