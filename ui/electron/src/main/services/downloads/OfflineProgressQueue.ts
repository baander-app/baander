import type { DownloadAccount, OfflineProgressReport } from './types';
import type { DownloadManifest } from './DownloadManifest';
import { validId } from './paths';

const TITLE_KINDS = new Set(['movie', 'episode', 'extra']);
const ACTIONS = new Set(['pause', 'end']);
const INSTANT = /^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/;

/** Keeps the latest offline observation per video for each account, for replay when that account is signed in. */
export class OfflineProgressQueue {
  constructor(private readonly manifest: DownloadManifest) {}

  enqueue(account: DownloadAccount, value: unknown): OfflineProgressReport[] {
    const report = normalizeReport(value);
    const existing = this.manifest.progress(account).find((item) => item.videoPublicId === report.videoPublicId);
    if (existing !== undefined && Date.parse(existing.reportedAt) > Date.parse(report.reportedAt)) {
      return this.drain(account);
    }
    this.manifest.setProgress(account, report.videoPublicId, report);
    return this.drain(account);
  }

  /** Pending reports for one account, oldest observation first: one report per video, the latest observation. */
  drain(account: DownloadAccount): OfflineProgressReport[] {
    return this.manifest.progress(account)
      .sort((left, right) => Date.parse(left.reportedAt) - Date.parse(right.reportedAt));
  }

  ack(account: DownloadAccount, videoPublicId: unknown, reportedAt: unknown): void {
    const video = validId(videoPublicId, 'progress video');
    const reported = typeof reportedAt === 'string' ? reportedAt : '';
    const existing = this.manifest.progress(account).find((item) => item.videoPublicId === video);
    if (existing === undefined || existing.reportedAt !== reported) return;
    this.manifest.setProgress(account, video, null);
  }

  discard(account: DownloadAccount, videoPublicId: unknown, reportedAt?: unknown): void {
    const video = validId(videoPublicId, 'progress video');
    const existing = this.manifest.progress(account).find((item) => item.videoPublicId === video);
    if (existing === undefined) return;
    if (typeof reportedAt === 'string' && existing.reportedAt !== reportedAt) return;
    this.manifest.setProgress(account, video, null);
  }
}

function normalizeReport(value: unknown): OfflineProgressReport {
  if (typeof value !== 'object' || value === null || Array.isArray(value)) throw new Error('Invalid progress report');
  const raw = value as Record<string, unknown>;
  const videoPublicId = validId(raw.videoPublicId, 'progress video');
  const titleKind = raw.titleKind;
  if (typeof titleKind !== 'string' || !TITLE_KINDS.has(titleKind)) throw new Error('Invalid progress report');
  const titleId = validId(raw.titleId, 'progress title');
  if (typeof raw.positionSeconds !== 'number' || !Number.isFinite(raw.positionSeconds) || raw.positionSeconds < 0) {
    throw new Error('Invalid progress report');
  }
  const action = raw.action;
  if (typeof action !== 'string' || !ACTIONS.has(action)) throw new Error('Invalid progress report');
  const reportedAt = raw.reportedAt;
  if (typeof reportedAt !== 'string' || !INSTANT.test(reportedAt) || Number.isNaN(Date.parse(reportedAt))) {
    throw new Error('Invalid progress report');
  }
  return {
    videoPublicId,
    titleKind: titleKind as OfflineProgressReport['titleKind'],
    titleId,
    positionSeconds: raw.positionSeconds,
    action: action as OfflineProgressReport['action'],
    reportedAt,
  };
}
