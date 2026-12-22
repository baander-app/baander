import { readFile } from 'node:fs/promises';
import {
  MP4BoxBuffer,
  TX3GParser,
  createFile,
  type ISOFile,
  type Movie,
  type Sample,
  type Track,
} from 'mp4box';
import type {
  DownloadAudioTrack,
  DownloadChapter,
  DownloadSubtitleTrack,
  DownloadTrackHint,
} from './types';

export interface Mp4Tracks {
  audioTracks: DownloadAudioTrack[];
  subtitleTracks: DownloadSubtitleTrack[];
  chapters: DownloadChapter[];
}

interface SampleBatch {
  user: string;
  samples: Sample[];
}

interface ChapterReference {
  references?: Array<{ type: string; track_ids: ArrayLike<number> }>;
}

/** Reads the audio tracks, mov_text subtitles and chapter track of a finished download. */
export class Mp4TrackReader {
  async read(path: string, hints: readonly DownloadTrackHint[] = []): Promise<Mp4Tracks> {
    const bytes = await readFile(path);
    if (bytes.length < 12 || bytes.toString('latin1', 4, 8) !== 'ftyp') {
      throw new Error('The file is not an MP4 media file.');
    }
    const parser = new TX3GParser();
    const batches = new Map<string, Sample[]>();
    let info: Movie | null = null;
    let parseError: Error | null = null;

    const file: ISOFile = createFile();
    file.onError = (module, message) => {
      parseError = new Error(`MP4 reading failed in ${module}: ${message}`);
    };
    file.onSamples = (id, user, samples) => {
      const key = typeof user === 'string' ? user : String(user);
      batches.set(key, [...(batches.get(key) ?? []), ...samples]);
    };
    file.onReady = (movie) => {
      info = movie;
      const chapterIds = chapterTrackIds(file);
      for (const track of movie.subtitleTracks) {
        file.setExtractionOptions(track.id, `subtitle:${track.id}`, { nbSamples: Number.MAX_SAFE_INTEGER });
      }
      for (const id of chapterIds) {
        file.setExtractionOptions(id, `chapter:${id}`, { nbSamples: Number.MAX_SAFE_INTEGER });
      }
      file.start();
    };

    const buffer = MP4BoxBuffer.fromArrayBuffer(
      bytes.buffer.slice(bytes.byteOffset, bytes.byteOffset + bytes.byteLength) as ArrayBuffer,
      0,
    );
    file.appendBuffer(buffer, true);
    if (parseError !== null) throw parseError;
    if (info === null) throw new Error('The file is not an MP4 media file.');
    file.flush();

    const movie: Movie = info;
    const audioHints = hints.filter((hint) => hint.kind === 'audio');
    const subtitleHints = hints.filter((hint) => hint.kind === 'subtitle');

    const audioTracks = movie.audioTracks.map((track, index): DownloadAudioTrack => {
      const hint = hintFor(audioHints, track, index);
      const language = languageFor(track, hint);
      return {
        language,
        label: labelFor(hint, track, language, index, 'Audio'),
        default: hint?.default ?? index === 0,
      };
    });

    const subtitleTracks = movie.subtitleTracks.map((track, index): DownloadSubtitleTrack => {
      const hint = hintFor(subtitleHints, track, index);
      const language = languageFor(track, hint);
      const samples = batches.get(`subtitle:${track.id}`) ?? [];
      return {
        language,
        label: labelFor(hint, track, language, index, 'Subtitles'),
        default: hint?.default ?? index === 0,
        cues: cuesFor(samples, parser),
      };
    });

    const chapterIds = chapterTrackIds(file);
    const chapters: DownloadChapter[] = [];
    for (const id of chapterIds) {
      for (const sample of batches.get(`chapter:${id}`) ?? []) {
        const title = parser.parseSample(sample)?.trim() ?? '';
        if (title === '') continue;
        const start = sample.cts / sample.timescale;
        const end = (sample.cts + sample.duration) / sample.timescale;
        chapters.push({ title, start, end: Math.max(start, end) });
      }
    }
    chapters.sort((left, right) => left.start - right.start);

    return { audioTracks, subtitleTracks, chapters };
  }
}

function chapterTrackIds(file: ISOFile): number[] {
  const ids = new Set<number>();
  const traks = (file.moov as unknown as { traks?: ChapterReference[] } | undefined)?.traks ?? [];
  for (const trak of traks) {
    for (const reference of trak.references ?? (trak as unknown as { tref?: { references?: ChapterReference['references'] } }).tref?.references ?? []) {
      if (reference?.type !== 'chap') continue;
      for (const id of Array.from(reference.track_ids ?? [])) ids.add(id);
    }
  }
  return [...ids];
}

function hintFor(hints: readonly DownloadTrackHint[], track: Track, index: number): DownloadTrackHint | undefined {
  const language = normalizeLanguage(track.language);
  return hints.find((hint) => language !== '' && normalizeLanguage(hint.language) === language)
    ?? hints[index];
}

function normalizeLanguage(value: unknown): string {
  return typeof value === 'string' && /^[A-Za-z0-9-]{1,16}$/.test(value.trim()) ? value.trim().toLowerCase() : '';
}

function languageFor(track: Track, hint: DownloadTrackHint | undefined): string {
  return normalizeLanguage(hint?.language) || normalizeLanguage(track.language) || 'und';
}

function labelFor(hint: DownloadTrackHint | undefined, track: Track, language: string, index: number, fallback: string): string {
  const label = typeof hint?.label === 'string' ? hint.label.trim() : '';
  if (label !== '') return label;
  return language !== 'und' && language !== '' ? language.toUpperCase() : `${fallback} ${index + 1}`;
}

function cuesFor(samples: readonly Sample[], parser: TX3GParser): string {
  const cues: string[] = [];
  for (const sample of samples) {
    if (!(sample.data instanceof Uint8Array) || sample.data.length === 0) continue;
    const text = parser.parseSample(sample)?.replace(/\r\n?/g, '\n').trim() ?? '';
    if (text === '') continue;
    const start = sample.cts / sample.timescale;
    const end = (sample.cts + sample.duration) / sample.timescale;
    cues.push(`${timestamp(start)} --> ${timestamp(Math.max(start, end))}\n${text}`);
  }
  return `WEBVTT\n\n${cues.join('\n\n')}${cues.length > 0 ? '\n' : ''}`;
}

function timestamp(seconds: number): string {
  const totalMs = Math.max(0, Math.round(seconds * 1000));
  const ms = totalMs % 1000;
  const totalSeconds = Math.floor(totalMs / 1000);
  const s = totalSeconds % 60;
  const totalMinutes = Math.floor(totalSeconds / 60);
  const m = totalMinutes % 60;
  const h = Math.floor(totalMinutes / 60);
  return `${pad(h, 2)}:${pad(m, 2)}:${pad(s, 2)}.${pad(ms, 3)}`;
}

function pad(value: number, width: number): string {
  return String(value).padStart(width, '0');
}
