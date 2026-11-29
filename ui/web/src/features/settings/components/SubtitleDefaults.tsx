import { useId, useState, type FormEvent } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Card, CardContent } from '@/shared/components/ui/card'
import { Input } from '@/shared/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/shared/components/ui/select'
import { textRole } from '@/shared/theme'
import { useResetUserSetting, useSetUserSetting, useUserSetting } from '../hooks/use-user-settings'
import { VideoBooleanSetting } from './VideoBooleanSetting'

const LANGUAGE_KEY = 'video.subtitle_language'
const Content = styled(CardContent)`
  display: flex;
  flex-direction: column;
  gap: var(--space-sm);
`
const Label = styled.label`
  ${textRole('body')}
`
const Description = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`
const Controls = styled.form`
  display: flex;
  flex-wrap: wrap;
  align-items: end;
  gap: var(--space-sm);
`
const LanguageInput = styled(Input)`
  flex: 1 1 10rem;
`

export function SubtitleDefaults() {
  const language = useUserSetting(LANGUAGE_KEY)
  const save = useSetUserSetting()
  const reset = useResetUserSetting()
  const [draft, setDraft] = useState<string | null>(null)
  const inputId = useId()
  const descriptionId = useId()
  const languageId = useId()
  const busy = language.isPending || save.isPending || reset.isPending
  const unavailable = language.isError || !language.data
  const value = draft ?? String(language.data?.value ?? 'source')
  const mode = value === 'source' || value === 'off' ? value : 'language'

  function submit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    save.reset()
    reset.reset()
    save.mutate({ key: LANGUAGE_KEY, data: { value } }, { onSuccess: () => setDraft(null) })
  }

  return (
    <>
      <Card size="sm">
        <Content aria-busy={busy}>
          <Label htmlFor={inputId}>Subtitle preference</Label>
          <Description id={descriptionId}>
            Follow the video default, turn subtitles off, or choose a preferred language.
            Your saved choice for a series takes precedence.
          </Description>
          <Controls onSubmit={submit}>
            <Select
              value={mode}
              disabled={busy || unavailable}
              onValueChange={selection => setDraft(selection === 'language' ? 'en' : selection)}
            >
              <SelectTrigger id={inputId} aria-describedby={descriptionId}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                <SelectItem value="source">Follow video default</SelectItem>
                <SelectItem value="off">Off</SelectItem>
                <SelectItem value="language">Preferred language</SelectItem>
              </SelectContent>
            </Select>
            {mode === 'language' ? (
              <>
                <Label htmlFor={languageId}>Subtitle language</Label>
                <LanguageInput
                  id={languageId}
                  aria-describedby={descriptionId}
                  placeholder="en or en-GB"
                  value={value}
                  maxLength={63}
                  autoCapitalize="none"
                  spellCheck={false}
                  disabled={busy || unavailable}
                  onChange={event => setDraft(event.target.value)}
                />
              </>
            ) : null}
            <Button type="submit" size="sm" disabled={busy || unavailable || draft === null}>Save</Button>
            {language.data?.choice != null ? (
              <Button
                type="button"
                variant="ghost"
                size="sm"
                disabled={busy}
                onClick={() => {
                  save.reset()
                  reset.reset()
                  reset.mutate({ key: LANGUAGE_KEY }, { onSuccess: () => setDraft(null) })
                }}
              >
                Reset to source default
              </Button>
            ) : null}
          </Controls>
          {unavailable ? (
            <>
              <Description role="alert">Unable to load subtitle defaults.</Description>
              <Button variant="ghost" size="sm" onClick={async () => { await language.refetch() }}>Retry</Button>
            </>
          ) : null}
          {save.isError || reset.isError ? <Description role="alert">Unable to save. Use a language tag, source, or off, then try again.</Description> : null}
        </Content>
      </Card>
      <VideoBooleanSetting
        settingKey="video.subtitle_forced_only"
        label="Forced subtitles only"
        description="Show only a matching forced track. If none exists, leave subtitles off."
        failureLabel="forced subtitles"
      />
    </>
  )
}
