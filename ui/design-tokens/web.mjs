/** WCAG relative luminance contrast for opaque sRGB colors. */
export function contrast(first, second) {
  const luminance = hex => {
    const channels = hex.match(/[a-f\d]{2}/gi).map(value => {
      const channel = parseInt(value, 16) / 255;
      return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
    });
    return channels[0] * 0.2126 + channels[1] * 0.7152 + channels[2] * 0.0722;
  };
  const values = [luminance(first), luminance(second)].sort((a, b) => b - a);
  return (values[0] + 0.05) / (values[1] + 0.05);
}

export function mix(first, second, amount) {
  const channels = color => color.match(/[a-f\d]{2}/gi).map(value => parseInt(value, 16));
  const end = channels(second);
  return '#' + channels(first).map((value, i) =>
    Math.round(value + (end[i] - value) * amount).toString(16).padStart(2, '0')
  ).join('');
}

/** The first step from `color` towards `target` that contrasts with every surface by `ratio`. */
function distinct(color, target, surfaces, ratio) {
  for (let step = 0; step <= 1000; step++) {
    const candidate = mix(color, target, step / 1000);
    if (surfaces.every(surface => contrast(candidate, surface) >= ratio)) return candidate;
  }
  throw new Error(`Cannot resolve ${color} at ${ratio}:1 against ${surfaces.join(', ')}`);
}

const readable = (color, surfaces, ratio, dark) => distinct(color, dark ? '#ffffff' : '#000000', surfaces, ratio);

/** Whether a color is close enough to grey that no hue tells it apart from text. */
function neutral(color) {
  const channels = color.match(/[a-f\d]{2}/gi).map(value => parseInt(value, 16));
  return Math.max(...channels) - Math.min(...channels) < 16;
}

const values = tokens => Object.fromEntries(Object.entries(tokens).map(([key, token]) => [key, token.value]));
const cssName = name => name.replace(/([a-z])([A-Z])/g, '$1-$2').replace(/([a-z])(\d)/g, '$1-$2').toLowerCase();
const namespaces = { colors: 'color', radii: 'radius', spacing: 'space', typography: 'font', text: 'text', durations: 'duration' };

function declarations(theme, groups = Object.keys(namespaces)) {
  return groups.flatMap(group => Object.entries(theme[group]).map(([key, value]) =>
    `  --${namespaces[group]}-${cssName(key)}: ${value};`
  ));
}

/**
 * The papers of the reader. Warm and dimmed are colors that multiply the picture of a page. `invert` and a hue rotation by
 * half a turn are the inverted matrix as CSS functions, which every engine draws without an SVG filter.
 */
function readerPapers({ warm, dimmed }) {
  return [
    `  --reader-paper-warm: ${warm.multiply};`,
    `  --reader-paper-dimmed: ${dimmed.multiply};`,
    '  --reader-paper-inverted: invert(1) hue-rotate(180deg);',
  ];
}

/** The colors that lie over the page. A fill and its opacity are apart, so that lines that overlap can be faded as one. */
function readerMarks(marks) {
  const opacity = color => Number((parseInt(color.slice(7), 16) / 255).toFixed(2));
  return Object.entries(marks).flatMap(([paper, { find, edge, selection, cursor, ...highlights }]) => {
    const name = `--reader-marks-${paper}`;
    return [
      ...Object.entries(highlights).flatMap(([color, { fill, line }]) => [
        `  ${name}-${color}-fill: ${fill.slice(0, 7)};`,
        `  ${name}-${color}-line: ${line};`,
      ]),
      `  ${name}-fill-opacity: ${opacity(highlights.yellow.fill)};`,
      `  ${name}-find: ${find};`,
      `  ${name}-edge: ${edge};`,
      `  ${name}-selection: ${selection.slice(0, 7)};`,
      `  ${name}-selection-opacity: ${opacity(selection)};`,
      `  ${name}-cursor: ${cursor};`,
    ];
  });
}

export function generateWeb(base, moods, palette, semantics, reader) {
  const moodNames = Object.keys(semantics.moods);
  const accentPalette = values(palette.accent);
  const accents = Object.keys(accentPalette);
  const staticTokens = {
    radii: values(base.radius),
    spacing: values(base.space),
    typography: values(base.font),
    text: values(base.text),
    durations: values(base.duration),
  };
  const mobileText = Object.fromEntries(Object.entries(base.text)
    .filter(([, token]) => token.mobile !== undefined)
    .map(([key, token]) => [key, token.mobile]));
  const themes = {};
  for (const mood of moodNames) {
    const dark = mood === 'dark';
    themes[mood] = {};
    for (const accent of accents) {
      const colors = { ...values(base.color), ...values(moods[mood].color) };
      const surfaces = [colors.background, colors.card, colors.popover, colors.sidebar,
        colors.secondary, colors.muted, colors.highlight];
      const identity = accentPalette[accent];
      const textColor = color => readable(color, surfaces, semantics.normalTextContrast, dark);
      const actionColor = color => readable(color, surfaces, semantics.actionContrast, dark);
      const stateTarget = dark ? '#ffffff' : '#000000';
      colors.primary = actionColor(identity);
      colors.primaryForeground = dark ? '#000000' : '#ffffff';
      colors.primaryHover = mix(colors.primary, stateTarget, semantics.hoverMix);
      colors.primaryPressed = mix(colors.primary, stateTarget, semantics.pressedMix);
      colors.accentText = textColor(identity);
      colors.ring = readable(identity, surfaces, semantics.indicatorContrast, dark);
      colors.inputBoundary = readable(colors.input, surfaces, semantics.indicatorContrast, dark);
      colors.input = colors.inputBoundary;
      colors.mutedForeground = textColor(colors.mutedForeground);
      for (const [status, color] of Object.entries(semantics.status)) {
        colors[status] = actionColor(color);
        colors[`${status}Foreground`] = dark ? '#000000' : '#ffffff';
      }
      colors.destructiveHover = mix(colors.destructive, stateTarget, semantics.hoverMix);
      colors.destructivePressed = mix(colors.destructive, stateTarget, semantics.pressedMix);
      // Fills of a control's states. The text roles beside them stay readable on all three.
      colors.hover = distinct(colors.highlight, colors.foreground, surfaces, semantics.hoverSurfaceContrast);
      colors.pressed = distinct(colors.highlight, colors.foreground, surfaces, semantics.pressedSurfaceContrast);
      colors.selected = distinct(colors.highlight, colors.primary, surfaces, semantics.selectedSurfaceContrast);
      const stateFills = [colors.hover, colors.pressed, colors.selected];
      const stateText = color => readable(color, stateFills, semantics.normalTextContrast, dark);
      // A neutral accent would only make an active icon greyer than the inactive ones beside it.
      colors.stateAccentText = stateText(neutral(identity) ? colors.foreground : colors.accentText);
      colors.stateMutedForeground = stateText(colors.mutedForeground);
      colors.stateDestructive = stateText(colors.destructive);
      themes[mood][accent] = {
        colors,
        ...staticTokens,
        _meta: { mood, accent, isDark: dark },
      };
    }
  }
  const defaults = themes.dark.violet;
  const css = ['/* Auto-generated by design-tokens build. Do not edit. */', ':root {', '  color-scheme: dark;',
    ...declarations(defaults), ...readerPapers(reader.paper), ...readerMarks(reader.marks), '}', '',
    '@media (max-width: 767px) {', '  :root {', ...declarations({ text: mobileText }, ['text']).map(line => `  ${line}`), '  }', '}', ''];
  for (const mood of moodNames) {
    for (const accent of accents) {
      const selectors = [`:root[data-theme="${mood}"][data-accent="${accent}"]`];
      if (accent === 'violet') selectors.push(`:root[data-theme="${mood}"]:not([data-accent])`);
      if (mood === 'dark') selectors.push(`:root:not([data-theme])[data-accent="${accent}"]`);
      css.push(`${selectors.join(',\n')} {`, `  color-scheme: ${mood === 'dark' ? 'dark' : 'light'};`, ...declarations(themes[mood][accent], ['colors']), '}', '');
    }
  }
  const typescript = [
    '// Auto-generated by design-tokens build. Do not edit.',
    `export const VALID_MOODS = ${JSON.stringify(moodNames)} as const;`,
    `export const VALID_ACCENTS = ${JSON.stringify(accents)} as const;`,
    'export type ThemeMood = typeof VALID_MOODS[number];',
    'export type AccentColor = typeof VALID_ACCENTS[number];',
    '',
  ];
  for (const [group, type] of Object.entries({ colors: 'ThemeColors', radii: 'ThemeRadii', spacing: 'ThemeSpacing', typography: 'ThemeTypography', text: 'ThemeText', durations: 'ThemeDurations' })) {
    typescript.push(`export interface ${type} {`, ...Object.keys(defaults[group]).map(key => `  readonly ${JSON.stringify(key)}: string;`), '}', '');
  }
  typescript.push(
    'export interface ThemeMeta { readonly mood: ThemeMood; readonly accent: AccentColor; readonly isDark: boolean; }',
    'export interface Theme {',
    '  readonly colors: ThemeColors;',
    '  readonly radii: ThemeRadii;',
    '  readonly spacing: ThemeSpacing;',
    '  readonly typography: ThemeTypography;',
    '  readonly text: ThemeText;',
    '  readonly durations: ThemeDurations;',
    '  readonly _meta: ThemeMeta;',
    '}',
    `export const ACCENT_PALETTE: Readonly<Record<AccentColor, string>> = ${JSON.stringify(accentPalette, null, 2)};`,
    'export const ACCENT_OPTIONS = VALID_ACCENTS.map(value => ({ value, hex: ACCENT_PALETTE[value] }));',
    `export const THEMES: Readonly<Record<ThemeMood, Readonly<Record<AccentColor, Theme>>>> = ${JSON.stringify(themes, null, 2)};`,
    `const MOOD_LABELS: Record<ThemeMood, string> = ${JSON.stringify(semantics.moods)};`,
    'export const MOOD_OPTIONS = VALID_MOODS.map(value => ({',
    '  value, label: MOOD_LABELS[value],',
    '  preview: { bg: THEMES[value].violet.colors.background, fg: THEMES[value].violet.colors.foreground, card: THEMES[value].violet.colors.card },',
    '}));',
    '',
  );
  return { themes, css: css.join('\n'), typescript: typescript.join('\n') };
}
