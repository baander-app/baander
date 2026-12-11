import { describe, expect, it } from 'vitest';
import {
  waitingLine,
  WAITING_LINE_DELAY_MS,
  WAITING_LONG_DELAY_MS,
  WAITING_SPINNER_DELAY_MS,
  type PreparationStageName,
  type WaitingLineInput,
} from '../playback-waiting-text';
import translation from '@/shared/i18n/locales/en/translation.json';

const stages: PreparationStageName[] = ['awaiting_video_slot', 'starting', 'producing', 'preparing_subtitles'];

function text(key: string, time?: string): string {
  const value = key.split('.').reduce<unknown>((node, part) => (node as Record<string, unknown>)[part], translation);

  return (value as string).replace('{{time}}', time ?? '');
}

function rendered(input: WaitingLineInput, elapsedMs = 5000): string {
  const line = waitingLine(input, elapsedMs)!;

  return text(line.key, line.time);
}

const skip: WaitingLineInput = { cause: 'skip', target: 5025, stage: null };

describe('waitingLine', () => {
  it('uses the agreed thresholds', () => {
    expect([WAITING_SPINNER_DELAY_MS, WAITING_LINE_DELAY_MS, WAITING_LONG_DELAY_MS]).toEqual([500, 3000, 30000]);
  });

  it('maps each stage to its line, and the slot line names no member', () => {
    expect(rendered({ ...skip, stage: 'awaiting_video_slot' })).toBe('Waiting for a free video slot…');
    expect(rendered({ ...skip, stage: 'preparing_subtitles' })).toBe('Preparing subtitles…');
    expect(rendered({ ...skip, stage: 'starting' })).toBe('Starting the video at 1:23:45…');
    expect(rendered({ ...skip, stage: 'producing' })).toBe('Preparing the video from 1:23:45…');
  });

  it('drops the time from stage lines when the target is the beginning', () => {
    expect(rendered({ cause: 'start', target: null, stage: 'starting' })).toBe('Starting the video…');
    expect(rendered({ cause: 'start', target: null, stage: 'producing' })).toBe('Preparing the video…');
  });

  it('names what the player knows when no stage has arrived', () => {
    expect(rendered({ cause: 'start', target: null, stage: null })).toBe('Starting the video…');
    expect(rendered({ cause: 'start', target: 90, stage: null })).toBe('Starting the video at 1:30…');
    expect(rendered(skip)).toBe('Preparing the video from 1:23:45…');
    expect(rendered({ cause: 'change', change: 'quality', target: 10, stage: null })).toBe('Switching quality…');
    expect(rendered({ cause: 'change', change: 'subtitles', target: 10, stage: null })).toBe('Preparing subtitles…');
    expect(rendered({ cause: 'change', change: 'audio', target: 10, stage: null })).toBe('Switching audio…');
    expect(rendered({ cause: 'stall', target: 10, stage: null })).toBe('Waiting for the server…');
  });

  it('shows nothing before 3 s, a line from 3 s, and the long-wait line from 30 s', () => {
    expect(waitingLine(skip, 2900)).toBeNull();
    expect(waitingLine(skip, 3000)).not.toBeNull();
    expect(rendered({ ...skip, stage: 'producing' }, 29999)).toBe('Preparing the video from 1:23:45…');
    expect(rendered({ ...skip, stage: 'producing' }, 30000)).toBe('This is taking longer than usual…');
    expect(rendered(skip, 60000)).toBe('This is taking longer than usual…');
  });

  it('ends every line with the ellipsis character and uses no exclamation mark', () => {
    const inputs: WaitingLineInput[] = [
      ...stages.flatMap(stage => [{ ...skip, stage }, { cause: 'start' as const, target: null, stage }]),
      { cause: 'start', target: null, stage: null },
      { cause: 'start', target: 5, stage: null },
      skip,
      { cause: 'change', change: 'quality', target: 5, stage: null },
      { cause: 'change', change: 'subtitles', target: 5, stage: null },
      { cause: 'stall', target: 5, stage: null },
    ];

    for (const input of inputs) {
      for (const elapsed of [3000, 30000]) {
        const line = rendered(input, elapsed);

        expect(line.endsWith('…')).toBe(true);
        expect(line).not.toContain('!');
        expect(line).not.toContain('...');
      }
    }
  });
});
