import { open, type FileHandle } from 'node:fs/promises';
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

const MAX_MOOV_BYTES = 64 * 1024 * 1024;
const MAX_BOXES = 4096;
/** Limits for the subtitle and chapter samples of one file together. */
const MAX_TEXT_SAMPLES = 200_000;
const MAX_TEXT_BYTES = 32 * 1024 * 1024;
const TEXT_HANDLERS = new Set(['sbtl', 'subt', 'text']);
const TEXT_CODECS = new Set(['tx3g', 'text']);

/** A box's payload, as offsets into the `moov` buffer. */
interface Box {
  type: string;
  start: number;
  end: number;
}

interface Track {
  id: number;
  enabled: boolean;
  handler: string;
  language: string;
  title: string;
  codec: string;
  timescale: number;
  /** Seconds the edit list moves the track's media against the presentation. */
  shift: number;
  chapterIds: number[];
  samples: Box | null;
}

interface Sample {
  offset: number;
  size: number;
  /** Seconds from the start of the presentation. */
  start: number;
  end: number;
}

interface TextCue {
  text: string;
  start: number;
  end: number;
}

/**
 * Reads the audio tracks, mov_text subtitles and chapter track of a finished download by position:
 * the `moov` box, and the samples of its text tracks. Sizes and counts come from the file, so each
 * is checked against the box that holds it before it sizes a loop or an allocation.
 */
export class Mp4TrackReader {
  async read(path: string, hints: readonly DownloadTrackHint[] = []): Promise<Mp4Tracks> {
    const file = await open(path, 'r');
    try {
      const moov = await readMoov(file);
      const movieTimescale = readMovieTimescale(moov);
      const tracks = children(moov, whole(moov))
        .filter((box) => box.type === 'trak')
        .map((box) => readTrack(moov, box, movieTimescale));
      const chapterIds = new Set(tracks.flatMap((track) => track.chapterIds));
      const texts = tracks.filter((track) => TEXT_HANDLERS.has(track.handler) && TEXT_CODECS.has(track.codec));
      const budget = { samples: MAX_TEXT_SAMPLES, bytes: MAX_TEXT_BYTES };
      const cues = new Map<Track, TextCue[]>();
      for (const track of texts) cues.set(track, await readCues(file, moov, track, budget));

      const audio = tracks.filter((track) => track.handler === 'soun');
      const subtitles = texts.filter((track) => !chapterIds.has(track.id));
      return {
        audioTracks: describe(audio, hints, 'audio'),
        subtitleTracks: describe(subtitles, hints, 'subtitle')
          .map((track, index) => ({ ...track, cues: webVtt(cues.get(subtitles[index]!) ?? []) })),
        chapters: texts
          .filter((track) => chapterIds.has(track.id))
          .flatMap((track) => cues.get(track) ?? [])
          .map(({ text, start, end }) => ({ title: text, start, end }))
          .sort((left, right) => left.start - right.start),
      };
    } finally {
      await file.close();
    }
  }
}

/** The track names to show when the file itself cannot be read. */
export function tracksFromHints(hints: readonly DownloadTrackHint[]): Mp4Tracks {
  const named = (kind: DownloadTrackHint['kind']) => hints
    .filter((hint) => hint.kind === kind)
    .map((hint, index) => ({
      language: normalizeLanguage(hint.language) || 'und',
      label: labelFor('', hint, normalizeLanguage(hint.language), kind, index),
      default: hint.default ?? index === 0,
    }));
  return {
    audioTracks: named('audio'),
    subtitleTracks: named('subtitle').map((track) => ({ ...track, cues: webVtt([]) })),
    chapters: [],
  };
}

function describe(tracks: readonly Track[], hints: readonly DownloadTrackHint[], kind: DownloadTrackHint['kind']): DownloadAudioTrack[] {
  const ofKind = hints.filter((hint) => hint.kind === kind);
  const firstEnabled = tracks.findIndex((track) => track.enabled);
  return tracks.map((track, index) => {
    const hint = ofKind[index];
    const language = track.language || normalizeLanguage(hint?.language);
    return {
      language: language || 'und',
      label: labelFor(track.title, hint, language, kind, index),
      default: index === Math.max(0, firstEnabled),
    };
  });
}

function labelFor(title: string, hint: DownloadTrackHint | undefined, language: string, kind: DownloadTrackHint['kind'], index: number): string {
  const label = title || (hint?.label?.trim() ?? '');
  if (label !== '' || language !== '') return label;
  return `${kind === 'audio' ? 'Audio' : 'Subtitles'} ${index + 1}`;
}

async function readMoov(file: FileHandle): Promise<Buffer> {
  const fileSize = (await file.stat()).size;
  const signature = await readAt(file, 0, 12);
  if (signature.toString('latin1', 4, 8) !== 'ftyp') throw new Error('The file is not an MP4 media file');
  let position = 0;
  for (let count = 0; count < MAX_BOXES && position + 8 <= fileSize; count += 1) {
    const header = await readAt(file, position, Math.min(16, fileSize - position));
    const { size, headerSize } = boxSize(header, 0, fileSize - position);
    if (header.toString('latin1', 4, 8) === 'moov') {
      if (size > MAX_MOOV_BYTES) throw new Error('The MP4 index is too large');
      return readAt(file, position + headerSize, size - headerSize);
    }
    position += size;
  }
  throw new Error('The MP4 file has no index');
}

async function readAt(file: FileHandle, position: number, length: number): Promise<Buffer> {
  const buffer = Buffer.alloc(length);
  let filled = 0;
  while (filled < length) {
    const { bytesRead } = await file.read(buffer, filled, length - filled, position + filled);
    if (bytesRead === 0) throw new Error('The MP4 file ends early');
    filled += bytesRead;
  }
  return buffer;
}

/** The whole size of the box at `at`, header included; it lies within `available`. */
function boxSize(data: Buffer, at: number, available: number): { size: number; headerSize: number } {
  let size = data.readUInt32BE(at);
  let headerSize = 8;
  if (size === 1) {
    size = Number(data.readBigUInt64BE(at + 8));
    headerSize = 16;
  } else if (size === 0) {
    size = available;
  }
  if (size < headerSize || size > available) throw new Error('The MP4 file has a damaged box');
  return { size, headerSize };
}

function whole(data: Buffer): Box {
  return { type: 'moov', start: 0, end: data.length };
}

function children(data: Buffer, parent: Box): Box[] {
  const found: Box[] = [];
  let at = parent.start;
  while (at + 8 <= parent.end) {
    const { size, headerSize } = boxSize(data, at, parent.end - at);
    if (found.length === MAX_BOXES) throw new Error('The MP4 file has too many boxes');
    found.push({ type: data.toString('latin1', at + 4, at + 8), start: at + headerSize, end: at + size });
    at += size;
  }
  return found;
}

/** The first box at the path below `parent`, or null. */
function descend(data: Buffer, parent: Box, ...path: string[]): Box | null {
  let box: Box | null = parent;
  for (const type of path) {
    box = box === null ? null : children(data, box).find((child) => child.type === type) ?? null;
  }
  return box;
}

/** A view of the box's payload; a read past its end throws. */
function payload(data: Buffer, box: Box): Buffer {
  return data.subarray(box.start, box.end);
}

function readMovieTimescale(moov: Buffer): number {
  const mvhd = descend(moov, whole(moov), 'mvhd');
  if (mvhd === null) return 0;
  const data = payload(moov, mvhd);
  return data.readUInt32BE(data.readUInt8(0) === 1 ? 20 : 12);
}

function readTrack(moov: Buffer, trak: Box, movieTimescale: number): Track {
  const tkhd = descend(moov, trak, 'tkhd');
  const mdia = descend(moov, trak, 'mdia');
  const mdhd = mdia === null ? null : descend(moov, mdia, 'mdhd');
  const hdlr = mdia === null ? null : descend(moov, mdia, 'hdlr');
  if (tkhd === null || mdia === null || mdhd === null || hdlr === null) throw new Error('The MP4 file has an incomplete track');
  const header = payload(moov, tkhd);
  const media = payload(moov, mdhd);
  const long = media.readUInt8(0) === 1;
  const timescale = media.readUInt32BE(long ? 20 : 12);
  const stbl = descend(moov, mdia, 'minf', 'stbl');
  const stsd = stbl === null ? null : descend(moov, stbl, 'stsd');
  const name = descend(moov, trak, 'udta', 'name');
  const chap = descend(moov, trak, 'tref', 'chap');
  return {
    id: header.readUInt32BE(header.readUInt8(0) === 1 ? 20 : 12),
    enabled: (header.readUInt8(3) & 1) === 1,
    handler: payload(moov, hdlr).toString('latin1', 8, 12),
    language: extendedLanguage(moov, mdia) || packedLanguage(media.readUInt16BE(long ? 32 : 20)),
    title: name === null ? '' : printable(payload(moov, name).toString('utf8')).slice(0, 200),
    codec: stsd === null || stsd.end - stsd.start < 16 ? '' : payload(moov, stsd).toString('latin1', 12, 16),
    timescale,
    shift: editShift(moov, trak, timescale, movieTimescale),
    chapterIds: chap === null ? [] : uint32s(payload(moov, chap)),
    samples: stbl,
  };
}

function uint32s(data: Buffer): number[] {
  return Array.from({ length: Math.min(64, Math.floor(data.length / 4)) }, (_, index) => data.readUInt32BE(index * 4));
}

function printable(value: string): string {
  // eslint-disable-next-line no-control-regex
  return value.replace(/[\u0000-\u001f\u007f\ufffd]+/g, ' ').trim();
}

function extendedLanguage(moov: Buffer, mdia: Box): string {
  const elng = descend(moov, mdia, 'elng');
  return elng === null ? '' : normalizeLanguage(printable(payload(moov, elng).toString('latin1', 4)));
}

/** ISO 639-2 as three 5-bit letters; smaller values are QuickTime's own language codes. */
function packedLanguage(value: number): string {
  if (value < 0x400 || value === 0x7fff) return '';
  return normalizeLanguage(String.fromCharCode(...[10, 5, 0].map((shift) => ((value >> shift) & 0x1f) + 0x60)));
}

function normalizeLanguage(value: unknown): string {
  if (typeof value !== 'string' || !/^[A-Za-z0-9-]{2,16}$/.test(value.trim())) return '';
  const language = value.trim().toLowerCase();
  return language === 'und' ? '' : language;
}

/** Leading empty edits delay a track; the first real edit names the media time it starts at. */
function editShift(moov: Buffer, trak: Box, timescale: number, movieTimescale: number): number {
  const elst = descend(moov, trak, 'edts', 'elst');
  if (elst === null || timescale === 0 || movieTimescale === 0) return 0;
  const data = payload(moov, elst);
  const long = data.readUInt8(0) === 1;
  const entrySize = long ? 20 : 12;
  const count = tableLength(data, 4, 8, entrySize);
  let delay = 0;
  for (let index = 0; index < count; index += 1) {
    const at = 8 + index * entrySize;
    const mediaTime = long ? Number(data.readBigInt64BE(at + 8)) : data.readInt32BE(at + 4);
    if (mediaTime >= 0) return delay / movieTimescale - mediaTime / timescale;
    delay += long ? Number(data.readBigUInt64BE(at)) : data.readUInt32BE(at);
  }
  return 0;
}

/** The entry count at `countAt`, which the table that starts at `tableAt` must be able to hold. */
function tableLength(data: Buffer, countAt: number, tableAt: number, entrySize: number): number {
  const count = data.readUInt32BE(countAt);
  if (count * entrySize > data.length - tableAt) throw new Error('The MP4 file has a damaged table');
  return count;
}

async function readCues(
  file: FileHandle,
  moov: Buffer,
  track: Track,
  budget: { samples: number; bytes: number },
): Promise<TextCue[]> {
  if (track.samples === null || track.timescale === 0) return [];
  const cues: TextCue[] = [];
  for (const sample of sampleTable(moov, track.samples, track, budget)) {
    // Two bytes hold only a text length of 0, which fills the time between two cues.
    if (sample.size <= 2) continue;
    const text = sampleText(await readAt(file, sample.offset, sample.size));
    if (text !== '') cues.push({ text, start: sample.start, end: sample.end });
  }
  return cues;
}

function sampleTable(moov: Buffer, stbl: Box, track: Track, budget: { samples: number; bytes: number }): Sample[] {
  const table = (type: string) => {
    const box = descend(moov, stbl, type);
    return box === null ? null : payload(moov, box);
  };
  const stsz = table('stsz');
  const stts = table('stts');
  const stsc = table('stsc');
  const stco = table('stco');
  const co64 = table('co64');
  const chunkOffsets = co64 ?? stco;
  if (stsz === null || stts === null || stsc === null || chunkOffsets === null) return [];

  const fixedSize = stsz.readUInt32BE(4);
  const count = fixedSize === 0 ? tableLength(stsz, 8, 12, 4) : stsz.readUInt32BE(8);
  budget.samples -= count;
  if (budget.samples < 0) throw new Error('The MP4 file has too many text samples');

  const chunkSize = co64 === null ? 4 : 8;
  const chunkCount = tableLength(chunkOffsets, 4, 8, chunkSize);
  const runCount = tableLength(stsc, 4, 8, 12);
  const timeCount = tableLength(stts, 4, 8, 8);

  const samples: Sample[] = [];
  let time = 0;
  let timeEntry = -1;
  let timeLeft = 0;
  let duration = 0;
  const nextTime = () => {
    while (timeLeft === 0 && timeEntry + 1 < timeCount) {
      timeEntry += 1;
      timeLeft = stts.readUInt32BE(8 + timeEntry * 8);
      duration = stts.readUInt32BE(12 + timeEntry * 8);
    }
    const start = time;
    if (timeLeft > 0) {
      timeLeft -= 1;
      time += duration;
    }
    return start;
  };

  let run = 0;
  for (let chunk = 0; chunk < chunkCount && samples.length < count; chunk += 1) {
    while (run + 1 < runCount && stsc.readUInt32BE(8 + (run + 1) * 12) <= chunk + 1) run += 1;
    const perChunk = runCount === 0 ? 0 : stsc.readUInt32BE(12 + run * 12);
    let offset = co64 === null
      ? chunkOffsets.readUInt32BE(8 + chunk * 4)
      : Number(chunkOffsets.readBigUInt64BE(8 + chunk * 8));
    for (let index = 0; index < perChunk && samples.length < count; index += 1) {
      const size = fixedSize === 0 ? stsz.readUInt32BE(12 + samples.length * 4) : fixedSize;
      budget.bytes -= size;
      if (budget.bytes < 0) throw new Error('The MP4 file has too much text');
      const start = Math.max(0, nextTime() / track.timescale + track.shift);
      samples.push({ offset, size, start, end: Math.max(start, time / track.timescale + track.shift) });
      offset += size;
    }
  }
  return samples;
}

/** A 3GPP timed text sample: a 16-bit length, the text, then style boxes that WebVTT cannot carry. */
function sampleText(sample: Buffer): string {
  const text = sample.subarray(2, 2 + Math.min(sample.readUInt16BE(0), sample.length - 2));
  const encoding = text.length < 2 ? 'utf-8' : { 0xfeff: 'utf-16be', 0xfffe: 'utf-16le' }[text.readUInt16BE(0)] ?? 'utf-8';
  return new TextDecoder(encoding).decode(text).replace(/\r\n?/g, '\n').trim();
}

function webVtt(cues: readonly TextCue[]): string {
  const blocks = cues.map(({ text, start, end }) => `${timestamp(start)} --> ${timestamp(end)}\n${cueText(text)}\n`);
  return `WEBVTT\n\n${blocks.join('\n')}`;
}

/** Markup characters are literal in a sample, and an empty line would end the cue. */
function cueText(text: string): string {
  return text
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replace(/\n\s*\n/g, '\n');
}

function timestamp(seconds: number): string {
  const totalMs = Math.max(0, Math.round(seconds * 1000));
  const totalSeconds = Math.floor(totalMs / 1000);
  const totalMinutes = Math.floor(totalSeconds / 60);
  const pad = (value: number, width: number) => String(value).padStart(width, '0');
  return `${pad(Math.floor(totalMinutes / 60), 2)}:${pad(totalMinutes % 60, 2)}:${pad(totalSeconds % 60, 2)}.${pad(totalMs % 1000, 3)}`;
}
