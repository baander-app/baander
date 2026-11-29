import React, { useSyncExternalStore } from 'react';
import { ThemeProvider as SCTypedThemeProvider } from 'styled-components';
import type { ThemeMood, AccentColor } from './theme.types';
import { resolveTheme } from './resolve-theme';
import { GlobalStyles } from './GlobalStyles';

export function ThemeProvider({ children }: { children: React.ReactNode }) {
  const theme = useSyncExternalStore(subscribeToTheme, readThemeFromDOM);

  return (
    <SCTypedThemeProvider theme={theme}>
      <GlobalStyles />
      {children}
    </SCTypedThemeProvider>
  );
}

function subscribeToTheme(onChange: () => void): () => void {
  const observer = new MutationObserver(onChange);
  observer.observe(document.documentElement, {
    attributes: true,
    attributeFilter: ['data-theme', 'data-accent'],
  });
  return () => observer.disconnect();
}

function readThemeFromDOM() {
  const mood = (document.documentElement.getAttribute('data-theme') as ThemeMood) ?? 'dark';
  const accent = (document.documentElement.getAttribute('data-accent') as AccentColor) ?? 'violet';
  return resolveTheme(mood, accent);
}
