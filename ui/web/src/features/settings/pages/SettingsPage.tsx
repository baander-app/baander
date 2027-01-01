import { MetadataAttribution } from '@/features/catalog/components/MetadataAttribution';
import { Switch } from '@/shared/components/ui/switch';
import { useEqProcessingStore } from '@/features/equalizer/stores/eq-processing-store';
import styled from 'styled-components';
import { Button } from '@/shared/components/ui/button';
import { Card, CardContent } from '@/shared/components/ui/card';
import { LoudnessTargetControl } from '@/features/equalizer/components/LoudnessTargetControl';
import { Link } from 'react-router-dom';
import { PasskeyManagement } from '../components/PasskeyManagement';
import { TwoFactorSetting } from '../components/TwoFactorSetting';
import { AccountManagement } from '../components/AccountManagement';
import { AppKeyManagement } from '../components/AppKeyManagement';
import { AppearanceSection } from '../components/AppearanceSection';
import { DesktopAppSection } from '../components/DesktopAppSection';
import { AutoSkipIntroSetting } from '../components/AutoSkipIntroSetting';
import { CrossfadeSetting } from '../components/CrossfadeSetting';
import { ListeningSpeedSetting } from '../components/ListeningSpeedSetting';
import { SubtitleDefaults } from '../components/SubtitleDefaults';
import { EpisodeAutoplaySetting } from '../components/EpisodeAutoplaySetting';
import { EmailLanguageSetting } from '../components/EmailLanguageSetting';
import { MessagesSection } from '../components/MessagesSection';
import { PartyHistorySetting } from '../components/PartyHistorySetting';
import { DeviceManagement } from '@/features/session/components/DeviceManagement';
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check';
import { useSidebarStore } from '@/features/layout/stores/sidebar-store';
import { useTranslation } from '@/shared/i18n';
import { textRole } from '@/shared/theme';

const PageContainer = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`

const PageHeader = styled.div`
  padding: 1rem 1.5rem;
`

const PageTitle = styled.h1`
  ${textRole('title')}
`

const ScrollArea = styled.div`
  flex: 1;
  position: relative;
  overflow-y: auto;
  padding: 0 1.5rem 1.5rem;
`

const ContentColumn = styled.div`
  max-width: 42rem;
  margin: 0 auto;
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
`

const Section = styled.section`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const SectionTitle = styled.h2`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const CardRow = styled(CardContent)`
  gap: 1rem;
  flex-wrap: wrap;
  & > div { min-width: 0; flex: 1 1 12rem; }
  display: flex;
  align-items: center;
  justify-content: space-between;
`

const CardStack = styled(CardContent)`
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const FieldHeading = styled.p`
  ${textRole('body')}
  font-weight: 500;
`

const FieldDescription = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const CardStackSmall = styled(CardContent)`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

export function SettingsPage() {
  const normalizationEnabled = useEqProcessingStore((s) => s.normalizationEnabled);
  const targetLufs = useEqProcessingStore((s) => s.targetLufs);
  const setNormalizationEnabled = useEqProcessingStore((s) => s.setNormalizationEnabled);
  const setTargetLufs = useEqProcessingStore((s) => s.setTargetLufs);
  const setSidebarEditorOpen = useSidebarStore((s) => s.setEditorOpen);
  const isAdmin = useIsAdmin();
  const { t } = useTranslation();

  return (
    <PageContainer>
      <PageHeader>
        <PageTitle>Settings</PageTitle>
      </PageHeader>

      <ScrollArea>
        <ContentColumn>
          {/* Audio Section */}
          <Section>
            <SectionTitle>
              Audio
            </SectionTitle>

            <Card size="sm">
              <CardRow>
                <div>
                  <FieldHeading>Volume Normalization</FieldHeading>
                  <FieldDescription>
                    Automatically adjust volume to maintain consistent loudness
                  </FieldDescription>
                </div>
                <Switch
                  checked={normalizationEnabled}
                  onCheckedChange={setNormalizationEnabled}
                  aria-label="Volume normalization"
                />
              </CardRow>
            </Card>

            <Card size="sm">
              <CardStack>
                <LoudnessTargetControl
                  value={targetLufs}
                  onChange={setTargetLufs}
                  disabled={!normalizationEnabled}
                />
              </CardStack>
            </Card>

            <CrossfadeSetting />

            <ListeningSpeedSetting />

            <Card size="sm">
              <CardRow>
                <div>
                  <FieldHeading>Equalizer</FieldHeading>
                  <FieldDescription>
                    Configure EQ bands, presets, and visualizer
                  </FieldDescription>
                </div>
                <Link to="/equalizer">
                  <Button size="sm" variant="outline">Open EQ</Button>
                </Link>
              </CardRow>
            </Card>
          </Section>

          <Section>
            <SectionTitle>Video</SectionTitle>
            <AutoSkipIntroSetting />
            <EpisodeAutoplaySetting />
            <SubtitleDefaults />
          </Section>

          <Section>
            <SectionTitle>{t('settings.party.section')}</SectionTitle>
            <PartyHistorySetting />
          </Section>

          {/* Appearance Section */}
          <AppearanceSection />

          <Section>
            <SectionTitle>Sidebar</SectionTitle>
            <Card size="sm">
              <CardRow>
                <div>
                  <FieldHeading>Customize sidebar</FieldHeading>
                  <FieldDescription>
                    Choose what the sidebar lists for each media type, and in which order
                  </FieldDescription>
                </div>
                <Button size="sm" variant="outline" onClick={() => setSidebarEditorOpen(true)}>
                  Edit sidebar
                </Button>
              </CardRow>
            </Card>
          </Section>

          <DesktopAppSection />

          <MessagesSection />

          {/* Account Section */}
          <Section>
            <SectionTitle>
              Account
            </SectionTitle>
            <AccountManagement/>
            <EmailLanguageSetting/>
          </Section>

          {/* Security Section */}
          <Section>
            <SectionTitle>
              Security
            </SectionTitle>
            <TwoFactorSetting/>
            <PasskeyManagement/>
          </Section>

          {/* Devices Section */}
          <Section>
            <SectionTitle>
              Devices
            </SectionTitle>
            <DeviceManagement />
          </Section>

          <Section>
            <SectionTitle>{t('settings.appKeys.section')}</SectionTitle>
            <AppKeyManagement />
          </Section>

          {/* About Section */}
          <Section>
            <SectionTitle>
              About
            </SectionTitle>
            <Card size="sm">
              <CardStackSmall>
                <FieldHeading>Bånder</FieldHeading>
                <FieldDescription>
                  Self-hosted media library server
                </FieldDescription>
                <FieldDescription>v0.1.0</FieldDescription>
                <MetadataAttribution provider="tmdb" />
                <MetadataAttribution provider="tvdb" />
              </CardStackSmall>
            </Card>
          </Section>

          {isAdmin && (
            <Section>
              <SectionTitle>Administration</SectionTitle>
              <Card size="sm">
                <CardRow>
                  <div>
                    <FieldHeading>Admin area</FieldHeading>
                    <FieldDescription>
                      System status, jobs, configuration
                    </FieldDescription>
                  </div>
                  <Link to="/admin">
                    <Button size="sm" variant="outline">
                      Admin
                    </Button>
                  </Link>
                </CardRow>
              </Card>
            </Section>
          )}
        </ContentColumn>
      </ScrollArea>
    </PageContainer>
  );
}
