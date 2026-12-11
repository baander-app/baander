import type { PostStreamSigningSign200PreparationStage } from '@/shared/api-client/gen/endpoints';
import { formatVideoTime } from '../utils/video-time';

export type PreparationStageName = NonNullable<PostStreamSigningSign200PreparationStage>;

export type WaitingCause = 'skip' | 'start' | 'change' | 'stall';

export interface WaitingLineInput {
  cause: WaitingCause;
  change?: 'quality' | 'subtitles' | 'audio';
  /** Seconds into the title; null is a start from the beginning. */
  target: number | null;
  stage: PreparationStageName | null;
}

export const WAITING_SPINNER_DELAY_MS = 500;
export const WAITING_LINE_DELAY_MS = 3000;
export const WAITING_LONG_DELAY_MS = 30000;

export interface WaitingLine {
  /** Full i18n key under `player.waiting`. */
  key: string;
  /** Formatted target time, present when the line names it. */
  time?: string;
}

const PREFIX = 'player.waiting.';

const CHANGE_KEYS = { quality: 'switchingQuality', subtitles: 'preparingSubtitles', audio: 'switchingAudio' } as const;

function startingLine(target: number | null): WaitingLine {
  return target === null
    ? { key: `${PREFIX}starting` }
    : { key: `${PREFIX}startingAt`, time: formatVideoTime(target) };
}

function producingLine(target: number | null): WaitingLine {
  return target === null
    ? { key: `${PREFIX}producing` }
    : { key: `${PREFIX}producingFrom`, time: formatVideoTime(target) };
}

function stageLine(stage: PreparationStageName, target: number | null): WaitingLine {
  switch (stage) {
    case 'awaiting_video_slot':
      return { key: `${PREFIX}awaitingVideoSlot` };
    case 'preparing_subtitles':
      return { key: `${PREFIX}preparingSubtitles` };
    case 'starting':
      return startingLine(target);
    case 'producing':
      return producingLine(target);
  }
}

function causeLine({ cause, change, target }: WaitingLineInput): WaitingLine {
  switch (cause) {
    case 'start':
      return startingLine(target);
    case 'skip':
      return producingLine(target);
    case 'change':
      return { key: `${PREFIX}${CHANGE_KEYS[change ?? 'quality']}` };
    case 'stall':
      return { key: `${PREFIX}waitingForServer` };
  }
}

/** The waiting line for a wait that has lasted elapsedMs, or null while it is too short to name. */
export function waitingLine(input: WaitingLineInput, elapsedMs: number): WaitingLine | null {
  if (elapsedMs < WAITING_LINE_DELAY_MS) {
    return null;
  }

  if (elapsedMs >= WAITING_LONG_DELAY_MS) {
    return { key: `${PREFIX}longer` };
  }

  return input.stage === null ? causeLine(input) : stageLine(input.stage, input.target);
}
