import { createBrowserRouter, createHashRouter, RouterProvider } from 'react-router-dom';
import { AuthenticatedClientProvider } from './shared/live/provider';
import { appRoutes } from './features/layout/routes';
import { PreferenceSyncProvider } from './features/settings/hooks/use-preference-bootstrap';
import { Toaster } from './shared/components/ui/sonner';
import { ThemeProvider } from './shared/theme';

const createRouter = window.location.protocol === 'file:' ? createHashRouter : createBrowserRouter;
const router = createRouter(appRoutes);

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
