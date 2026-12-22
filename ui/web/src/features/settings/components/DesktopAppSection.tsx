import { useEffect, useId, useState } from 'react'
import styled from 'styled-components'
import { Link } from 'react-router-dom'
import { Button } from '@/shared/components/ui/button'
import { Card, CardContent } from '@/shared/components/ui/card'
import { Switch } from '@/shared/components/ui/switch'
import { textRole } from '@/shared/theme'

type DesktopConfig = NonNullable<Window['BaanderElectron']>['config']

const Section = styled.section`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const SectionTitle = styled.h2`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const Content = styled(CardContent)`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm);

  & > div {
    min-width: 0;
    flex: 1 1 12rem;
  }
`

const Label = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const Description = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

function HardwareAccelerationSetting({ config }: { config: DesktopConfig }) {
  const labelId = useId()
  const descriptionId = useId()
  const [enabled, setEnabled] = useState<boolean>()
  const [failure, setFailure] = useState<'read' | 'save'>()

  useEffect(() => {
    let current = true
    config.getHardwareAcceleration().then(
      (stored) => {
        if (current) setEnabled(stored)
      },
      () => {
        if (current) setFailure('read')
      },
    )
    return () => {
      current = false
    }
  }, [config])

  const save = async (value: boolean) => {
    setFailure(undefined)
    try {
      if (!await config.setHardwareAcceleration(value)) throw new Error('The desktop app did not store the setting')
      setEnabled(value)
    } catch {
      setFailure('save')
    }
  }

  return (
    <Card size="sm">
      <Content>
        <div>
          <Label id={labelId}>Hardware acceleration</Label>
          <Description id={descriptionId}>
            Decode video and draw the window on the graphics card. Turn it off if video shows artefacts or
            the app crashes. HEVC video, downloads included, plays only with it on. A change applies the
            next time Bånder starts.
          </Description>
        </div>
        <Switch
          aria-labelledby={labelId}
          aria-describedby={descriptionId}
          checked={enabled === true}
          disabled={enabled === undefined}
          onCheckedChange={save}
        />
        {failure === 'read' ? (
          <Description role="alert">Unable to read the hardware acceleration setting.</Description>
        ) : null}
        {failure === 'save' ? (
          <Description role="alert">Unable to save the hardware acceleration setting. Try again.</Description>
        ) : null}
      </Content>
    </Card>
  )
}

function DownloadsLink() {
  if (!window.BaanderElectron?.downloads) return null
  return (
    <Card size="sm">
      <Content>
        <div>
          <Label>Downloads</Label>
          <Description>See your offline downloads, their folder and free space.</Description>
        </div>
        <Link to="/downloads">
          <Button size="sm" variant="outline">Open downloads</Button>
        </Link>
      </Content>
    </Card>
  )
}

export function DesktopAppSection() {
  const config = window.BaanderElectron?.config
  if (!config) return null

  return (
    <Section>
      <SectionTitle>Desktop app</SectionTitle>
      <HardwareAccelerationSetting config={config} />
      <DownloadsLink />
    </Section>
  )
}
