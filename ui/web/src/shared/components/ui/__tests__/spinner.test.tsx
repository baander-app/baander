import { describe, expect, it } from 'vitest';
import { renderWithCss } from '@/shared/theme/__tests__/css-text';
import { Spinner } from '../spinner';

describe('Spinner', () => {
  it('is hidden from assistive technology', () => {
    const { container } = renderWithCss(<Spinner />);

    expect(container.querySelector('svg')?.getAttribute('aria-hidden')).toBe('true');
  });

  it('rotates linearly and stands still under reduced motion', () => {
    const { cssText } = renderWithCss(<Spinner />);

    expect(cssText).toMatch(/animation:[^;]*linear infinite/);
    expect(cssText).toMatch(/@media \(prefers-reduced-motion: ?reduce\)\s*\{[^{}]*\{[^{}]*animation:\s*none/);
  });

  it('takes its size from a prop', () => {
    const { container } = renderWithCss(<Spinner size={40} />);
    const svg = container.querySelector('svg')!;

    expect(svg.getAttribute('width')).toBe('40');
    expect(svg.getAttribute('height')).toBe('40');
  });
});
