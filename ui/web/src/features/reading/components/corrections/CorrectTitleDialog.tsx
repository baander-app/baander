import { useId, useState } from 'react'
import { Choice, Choices } from '@/shared/components/corrections/Choices'
import { Field } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { Input } from '@/shared/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/shared/components/ui/select'
import { useCorrectPublication, type TitleCorrection } from '../../api/hooks'
import type { IssueSummary } from '../../api/types'
import { languagesWith } from '../../lib/languages'

/** Gives the title back to the server, which then reads its pages again. */
const SERVER_FINDS = 'server'
/** What a title without a language shows until somebody chooses. */
const NONE = 'none'

interface LanguageChoiceProps {
  /** The language that the title has. */
  current: string | null
  chosen: string
  onChoose: (language: string) => void
}

function LanguageChoice({ current, chosen, onChoose }: LanguageChoiceProps) {
  const id = useId()

  return (
    <Field as="div">
      <label htmlFor={id}>Language</label>
      <Select value={chosen} onValueChange={onChoose}>
        <SelectTrigger id={id}><SelectValue /></SelectTrigger>
        <SelectContent>
          <SelectItem value={SERVER_FINDS}>Let the server find it</SelectItem>
          {current === null && <SelectItem value={NONE}>No language</SelectItem>}
          {languagesWith(current).map(({ code, name }) => <SelectItem key={code} value={code}>{name}</SelectItem>)}
        </SelectContent>
      </Select>
    </Field>
  )
}

export function CorrectTitleDialog({ issue, ...dialog }: CorrectionProps & { issue: IssueSummary }) {
  const { publication } = issue
  const group = useId()
  const [title, setTitle] = useState(publication.title)
  const [rightToLeft, setRightToLeft] = useState(publication.rightToLeft)
  // One that the server finds while the dialog is open is no change that somebody made here.
  const [hadLanguage] = useState(publication.language)
  const [language, setLanguage] = useState(hadLanguage ?? NONE)
  const correct = useCorrectPublication()
  const entered = title.trim()
  const correction: TitleCorrection = {
    ...(entered === publication.title ? {} : { title: entered }),
    ...(rightToLeft === publication.rightToLeft ? {} : { rightToLeft }),
    ...(language === (hadLanguage ?? NONE) ? {} : { language: language === SERVER_FINDS ? '' : language }),
  }
  const isComic = issue.kind === 'comic'

  return (
    <CorrectionDialog
      {...dialog}
      title="Correct title"
      description={`${isComic ? 'The title and the direction' : 'The title, the direction and the language'} count for all its issues. The files keep their names, and a scan does not change this back.`}
      submitLabel="Save"
      ready={entered !== '' && Object.keys(correction).length > 0}
      save={() => correct.mutateAsync({ publicationId: publication.publicId, correction })}
    >
      <Field>
        Title
        <Input value={title} onChange={event => setTitle(event.target.value)} />
      </Field>
      <Choices legend="Reading direction">
        <Choice name={group} chosen={!rightToLeft} onChoose={() => setRightToLeft(false)}>Left to right</Choice>
        <Choice name={group} chosen={rightToLeft} onChoose={() => setRightToLeft(true)}>Right to left</Choice>
      </Choices>
      {/* The pictures of a comic have no words that somebody could hear. */}
      {!isComic && <LanguageChoice current={hadLanguage} chosen={language} onChoose={setLanguage} />}
    </CorrectionDialog>
  )
}
