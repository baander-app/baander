/**
 * Renders the PNG icons of the installed web app and of its push notifications from `public/logo.svg` and
 * `public/icon.svg` at the root of the repository: `node scripts/render-app-icons.mjs`, in `ui/web`.
 */
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { chromium } from '@playwright/test';

const PUBLIC = new URL('../../../public/', import.meta.url);
/** The background of the Android launcher icon. */
const BACKGROUND = '#0a0a0b';

/**
 * `scale` is the share of the picture that the logo's canvas takes. A maskable icon keeps the logo inside the circle
 * of 80 percent that every launcher shows; iOS fills transparent parts with black, so its icon has a background.
 */
const ICONS = [
  { name: 'icon-192.png', source: 'icon.svg', size: 192, scale: 1 },
  { name: 'icon-512.png', source: 'logo.svg', size: 512, scale: 1 },
  { name: 'icon-maskable-512.png', source: 'logo.svg', size: 512, scale: 0.78, background: BACKGROUND },
  { name: 'apple-touch-icon.png', source: 'logo.svg', size: 180, scale: 0.9, background: BACKGROUND },
  { name: 'notification.png', source: 'icon.svg', size: 192, scale: 1 },
];

const browser = await chromium.launch();
try {
  // The logo has colours of its own for a dark scheme, which would vanish on a white notification.
  const page = await browser.newPage({ colorScheme: 'light' });
  await mkdir(new URL('icons/', PUBLIC), { recursive: true });
  for (const { name, source, size, scale, background = 'transparent' } of ICONS) {
    const logo = (await readFile(new URL(source, PUBLIC))).toString('base64');
    await page.setViewportSize({ width: size, height: size });
    await page.setContent(`<style>
      body { display: grid; height: 100vh; margin: 0; place-items: center; background: ${background} }
      img { width: ${scale * 100}%; height: ${scale * 100}% }
    </style><img src="data:image/svg+xml;base64,${logo}">`);
    await page.locator('img').evaluate(image => image.decode());
    await writeFile(new URL(`icons/${name}`, PUBLIC), await page.screenshot({ omitBackground: true }));
    console.log(`icons/${name}: ${size} x ${size}`);
  }
} finally {
  await browser.close();
}
