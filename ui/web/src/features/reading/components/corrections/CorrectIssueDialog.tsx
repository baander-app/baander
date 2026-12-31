import { useId, useState } from 'react'
import styled from 'styled-components'
import { Field, Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { Input } from '@/shared/components/ui/input'
import { useCorrectIssue } from '../../api/hooks'
import type { IssueDesignation, IssueSummary } from '../../api/types'
import { changedDesignation, designationFields, fieldProblems } from '../../lib/designation-form'
import { issueFullName } from '../../lib/issue-label'

const Problem = styled(Hint)`
  color: var(--color-destructive);
`

const Numbers = styled.div`
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  align-items: start;
  gap: var(--space-sm);

  &[data-columns='2'] { grid-template-columns: repeat(2, minmax(0, 1fr)); }
`

/** The longest name that the server takes. */
const MAX_NAME_LENGTH = 500

interface DesignationFieldProps {
  label: string
  value: string
  problem?: string
  placeholder?: string
  onChange: (value: string) => void
}

function DesignationField({ label, value, problem, placeholder, onChange }: DesignationFieldProps) {
  const problemId = useId()

  return (
    <Field>
      {label}
      <Input
        inputMode="numeric"
        autoComplete="off"
        value={value}
        placeholder={placeholder}
        aria-invalid={problem !== undefined}
        aria-describedby={problem ? problemId : undefined}
        onChange={event => onChange(event.target.value.trim())}
      />
      {problem && <Problem id={problemId}>{problem}</Problem>}
    </Field>
  )
}

/** A magazine is named by its date, week or number, and a comic by its number and its story. */
export function CorrectIssueDialog({ issue, ...dialog }: CorrectionProps & { issue: IssueSummary }) {
  const [fields, setFields] = useState(() => designationFields(issue.designation))
  const correct = useCorrectIssue()
  const isComic = issue.kind === 'comic'
  const problems = fieldProblems(fields)
  const correction = changedDesignation(issue.designation, fields)
  const change = (field: keyof IssueDesignation) => (value: string) => setFields(current => ({ ...current, [field]: value }))

  const date = (
    <DesignationField
      label="Date"
      placeholder="2026-12-17"
      value={fields.date}
      problem={problems.date}
      onChange={change('date')}
    />
  )
  const number = (
    <DesignationField label="Number" value={fields.number} problem={problems.number} onChange={change('number')} />
  )
  const year = <DesignationField label="Year" value={fields.year} problem={problems.year} onChange={change('year')} />

  return (
    <CorrectionDialog
      {...dialog}
      title="Correct issue"
      description={`${issueFullName(issue)}. The issue is named and sorted by what you enter here.`}
      submitLabel="Save"
      ready={Object.keys(problems).length === 0 && Object.keys(correction).length > 0}
      save={() => correct.mutateAsync({ issueId: issue.publicId, correction })}
    >
      {isComic ? (
        <>
          <Field>
            Name
            <Input
              autoComplete="off"
              maxLength={MAX_NAME_LENGTH}
              value={fields.name}
              onChange={event => change('name')(event.target.value)}
            />
          </Field>
          <Numbers data-columns="2">
            {number}
            {year}
          </Numbers>
          {date}
        </>
      ) : (
        <>
          {date}
          <Numbers>
            <DesignationField label="Week" value={fields.week} problem={problems.week} onChange={change('week')} />
            {number}
            {year}
          </Numbers>
        </>
      )}
      <Hint>Leave a field empty when it is not known. A month without a day is written 2026-12.</Hint>
    </CorrectionDialog>
  )
}
