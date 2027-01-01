import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/shared/components/ui/tabs'
import { useTabParam } from '@/shared/hooks/use-tab-search-params'
import { useAdminCheck } from '@/features/auth/hooks/use-admin-check'
import { useTranslation } from '@/shared/i18n'
import { AdministratorActionsPage } from './AdministratorActionsPage'
import { AdminUsersPage } from './AdminUsersPage'
import { LoginBlocksPage } from './LoginBlocksPage'
import { OAuthClientsPage } from './OAuthClientsPage'

const ADMIN_TABS = ['users', 'login-blocks', 'oauth-clients'] as const
const SUPER_ADMIN_TABS = [...ADMIN_TABS, 'actions'] as const

const Container = styled.div`
  display: flex;
  height: 100%;
  flex-direction: column;
`

const Header = styled.div`
  border-bottom: 1px solid var(--color-border);
  padding: 1rem 1.5rem;
`

const Title = styled.h1`
  ${textRole('title')}
`

const TabBar = styled.div`
  border-bottom: 1px solid var(--color-border);
  padding: 0 1.5rem;
`

const StyledTabs = styled(Tabs)`
  display: flex;
  flex: 1 1 0;
  flex-direction: column;
`

const StyledTabsContent = styled(TabsContent)`
  flex: 1 1 0;
  position: relative;
  overflow-y: auto;
`

export function AdminSecurityPage() {
  const { t } = useTranslation()
  const { isSuperAdmin } = useAdminCheck()
  const [tab, setTab] = useTabParam('users', isSuperAdmin ? SUPER_ADMIN_TABS : ADMIN_TABS)

  return (
    <Container>
      <Header>
        <Title>Security</Title>
      </Header>

      <StyledTabs value={tab} onValueChange={setTab}>
        <TabBar>
          <TabsList variant="line">
            <TabsTrigger value="users">Users</TabsTrigger>
            <TabsTrigger value="login-blocks">Login Blocks</TabsTrigger>
            <TabsTrigger value="oauth-clients">OAuth Clients</TabsTrigger>
            {isSuperAdmin && <TabsTrigger value="actions">{t('admin.actions.title')}</TabsTrigger>}
          </TabsList>
        </TabBar>

        <StyledTabsContent value="users">
          <AdminUsersPage />
        </StyledTabsContent>
        <StyledTabsContent value="login-blocks">
          <LoginBlocksPage />
        </StyledTabsContent>
        <StyledTabsContent value="oauth-clients">
          <OAuthClientsPage />
        </StyledTabsContent>
        {isSuperAdmin && (
          <StyledTabsContent value="actions">
            <AdministratorActionsPage />
          </StyledTabsContent>
        )}
      </StyledTabs>
    </Container>
  )
}
