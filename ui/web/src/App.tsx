import { createBrowserRouter, createHashRouter, RouterProvider } from 'react-router-dom';
import { AuthenticatedClientProvider } from './shared/live/provider';
import { appRoutes } from './features/layout/routes';
import { onPressedMessage } from './features/player/services/service-worker-bridge';
import { PreferenceSyncProvider } from './features/settings/hooks/use-preference-bootstrap';
import { Toaster } from './shared/components/ui/sonner';
import { createLogger } from './shared/lib/logger';
import { ThemeProvider } from './shared/theme';

const createRouter = window.location.protocol === 'file:' ? createHashRouter : createBrowserRouter;
const router = createRouter(appRoutes);
const logger = createLogger('App');

// The router changes the page alone, so the player goes on.
onPressedMessage((path) => {
  Promise.resolve(router.navigate(path)).catch((error) => {
    logger.warn('Opening a pressed message failed:', error);
  });
});

function App() {
  return (
    <AuthenticatedClientProvider freshnessEnabled>
      <ThemeProvider>
        <PreferenceSyncProvider>
          {/* The only Toaster: mounted at the root so toasts show on every route, including admin and OAuth pages. */}
          <Toaster />
          <RouterProvider router={router}/>
        </PreferenceSyncProvider>
      </ThemeProvider>
    </AuthenticatedClientProvider>
  );
}

export default App;
