import { describe, it, expect, vi, beforeEach } from 'vitest';
import { act, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { ThemeProvider as SCTypedThemeProvider } from 'styled-components';
import { resolveTheme } from '@/shared/theme/resolve-theme';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';

const testTheme = resolveTheme('dark', 'violet');

// Mock react-router-dom
vi.mock('react-router-dom', () => ({
  Link: ({ children, to }: { children: React.ReactNode; to: string }) => (
    <a href={to}>{children}</a>
  ),
  useNavigate: () => vi.fn(),
}));

// Mock the equalizer store
const mockSetNormalizationEnabled = vi.fn();
const mockSetTargetLufs = vi.fn();

vi.mock('@/features/equalizer/stores/eq-processing-store', () => ({
  useEqProcessingStore: (selector: (s: Record<string, unknown>) => unknown) =>
    selector({
      normalizationEnabled: false,
      targetLufs: -14,
      setNormalizationEnabled: mockSetNormalizationEnabled,
      setTargetLufs: mockSetTargetLufs,
    }),
}));

// Mock PasskeyManagement to avoid WebAuthn setup
vi.mock('../../components/PasskeyManagement', () => ({
  PasskeyManagement: () => <div data-testid="passkey-management">Passkey Mock</div>,
}));

// The email language control has its own tests; here only its placement matters
vi.mock('../../components/EmailLanguageSetting', () => ({
  EmailLanguageSetting: () => <div data-testid="email-language-setting">Email language Mock</div>,
}));

// The notifications have tests of their own
vi.mock('../../components/MessagesSection', () => ({
  MessagesSection: () => <div data-testid="messages-section">Notifications Mock</div>,
}));

import { useAuthStore } from '@/features/auth/stores/auth-store';
import { useSidebarStore } from '@/features/layout/stores/sidebar-store';
import { SettingsPage } from '../SettingsPage';

function renderWithTheme(ui: React.ReactElement) {
  const qc = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(
    <QueryClientProvider client={qc}>
      <SCTypedThemeProvider theme={testTheme}>{ui}</SCTypedThemeProvider>
    </QueryClientProvider>,
  );
}

// Mock matchMedia for useThemeMood
beforeEach(() => {
  Object.defineProperty(window, 'matchMedia', {
    writable: true,
    value: vi.fn().mockImplementation((query: string) => ({
      matches: false,
      media: query,
      onchange: null,
      addListener: vi.fn(),
      removeListener: vi.fn(),
      addEventListener: vi.fn(),
      removeEventListener: vi.fn(),
      dispatchEvent: vi.fn(),
    })),
  });
});

describe('SettingsPage', () => {
  beforeEach(() => {
    vi.clearAllMocks();
  });

  it('renders the page title', () => {
    renderWithTheme(<SettingsPage />);
    expect(screen.getByText('Settings')).toBeInTheDocument();
  });

  it('renders all section headings', () => {
    renderWithTheme(<SettingsPage />);
    expect(screen.getByText('Audio')).toBeInTheDocument();
    expect(screen.getByText('Security')).toBeInTheDocument();
    expect(screen.getByText('About')).toBeInTheDocument();
  });

  it('renders the volume normalization toggle', () => {
    renderWithTheme(<SettingsPage />);
    expect(screen.getByRole('switch', { name: /volume normalization/i })).toBeInTheDocument();
  });

  it('calls setNormalizationEnabled when toggle is clicked', async () => {
    const user = userEvent.setup();
    renderWithTheme(<SettingsPage />);

    await user.click(screen.getByRole('switch', { name: /volume normalization/i }));
    expect(mockSetNormalizationEnabled).toHaveBeenCalledWith(true);
  });

  it('renders the Baander target and preserves the default', () => {
    renderWithTheme(<SettingsPage />);
    expect(screen.getByText('Loudness target')).toBeInTheDocument();
    expect(screen.getByText('Louder (−14 LUFS)')).toBeInTheDocument();
  });

  it('disables LUFS select when normalization is off', () => {
    renderWithTheme(<SettingsPage />);
    // When normalization is off, the select should not be interactable
    // Verify the trigger element exists and has disabled attribute
    const trigger = screen.getByRole('combobox', { name: 'Loudness target' });
    expect(trigger).toBeDisabled();
  });

  it('renders the EQ link', () => {
    renderWithTheme(<SettingsPage />);
    const link = screen.getByRole('link', { name: /open eq/i });
    expect(link).toHaveAttribute('href', '/equalizer');
  });

  it('opens the sidebar editor from its own section', async () => {
    const user = userEvent.setup();
    renderWithTheme(<SettingsPage />);
    const section = screen.getByRole('heading', { name: 'Sidebar' }).closest('section');
    const open = screen.getByRole('button', { name: 'Edit sidebar' });
    expect(section).toContainElement(open);

    await user.click(open);

    expect(useSidebarStore.getState().isEditorOpen).toBe(true);
    act(() => useSidebarStore.getState().setEditorOpen(false));
  });

  it('links an administrator to the admin area under a heading, and nobody else', () => {
    renderWithTheme(<SettingsPage />);
    expect(screen.queryByRole('heading', { name: 'Administration' })).toBeNull();

    act(() => useAuthStore.setState({
      user: { publicId: 'admin', roles: ['ROLE_ADMIN'] } as unknown as ReturnType<typeof useAuthStore.getState>['user'],
    }));

    const section = screen.getByRole('heading', { name: 'Administration' }).closest('section');
    expect(section).toContainElement(screen.getByRole('link', { name: 'Admin' }));
    act(() => useAuthStore.setState({ user: null }));
  });

  it('renders the PasskeyManagement component', () => {
    renderWithTheme(<SettingsPage />);
    expect(screen.getByTestId('passkey-management')).toBeInTheDocument();
  });

  it('renders the email language setting in the Account section', () => {
    renderWithTheme(<SettingsPage />);
    const account = screen.getByRole('heading', { name: 'Account' }).closest('section');
    expect(account).not.toBeNull();
    expect(account).toContainElement(screen.getByTestId('email-language-setting'));
  });

  it('renders the party history setting in its own Party section', () => {
    renderWithTheme(<SettingsPage />);
    const party = screen.getByRole('heading', { name: 'Party' }).closest('section');
    expect(party).not.toBeNull();
    expect(party).toContainElement(screen.getByRole('switch', { name: 'Count party playback in history' }));
  });

  it('renders the About section with version', () => {
    renderWithTheme(<SettingsPage />);
    expect(screen.getByText('Bånder')).toBeInTheDocument();
    expect(screen.getByText('v0.1.0')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'TheTVDB.com' })).toHaveAttribute('href', 'https://thetvdb.com');
    expect(screen.getByRole('img', { name: 'TMDB' })).toBeInTheDocument();
    expect(screen.getByText('This product uses the TMDB API but is not endorsed or certified by TMDB.')).toBeInTheDocument();
  });
});
