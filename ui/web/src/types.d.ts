interface BaanderWindow {
  minimize: () => Promise<void>;
  maximize: () => Promise<void>;
  close: () => Promise<void>;
  isMaximized: () => Promise<boolean>;
  onMaximizedChange: (cb: (maximized: boolean) => void) => () => void;
  /** Whether the desktop window is shown and not minimised. */
  isVisible: () => Promise<boolean>;
  onVisibilityChange: (cb: (visible: boolean) => void) => () => void;
}


interface BaanderDownloadAudioTrack {
  language: string
  label: string
  default: boolean
}

interface BaanderDownloadSubtitleTrack {
  language: string
  label: string
  default: boolean
  cues: string
}

interface BaanderDownloadChapter {
  title: string
  start: number
  end: number
}

interface BaanderDownloadTrackHint {
  kind: 'audio' | 'subtitle'
  language?: string | null
  label?: string | null
  default?: boolean
}

interface BaanderDownloadAccount {
  serverOrigin: string
  userId: string
}

type BaanderDownloadTitleKind = 'movie' | 'episode' | 'extra'

type BaanderDownloadFailure =
  | 'checksum_mismatch'
  | 'http_error'
  | 'network_error'
  | 'size_exceeded'
  | 'folder_unavailable'

interface BaanderDownloadEntry {
  downloadId: string
  videoPublicId: string
  titleKind?: BaanderDownloadTitleKind
  titleId?: string
  title: string
  fileName: string
  folder: string
  path: string
  url: string
  extension: string
  original: boolean
  sha256: string
  status: 'transferring' | 'paused' | 'ready' | 'missing' | 'failed'
  pauseReason: 'user' | 'low_space' | 'interrupted' | null
  failure: BaanderDownloadFailure | null
  /** Zero while the size is unknown. */
  sizeBytes: number
  receivedBytes: number
  etag: string | null
  audioTracks: BaanderDownloadAudioTrack[]
  subtitleTracks: BaanderDownloadSubtitleTrack[]
  chapters: BaanderDownloadChapter[]
  trackHints: BaanderDownloadTrackHint[]
  /** Seconds at which offline viewing stopped; absent when not started or watched to the end. */
  resumePosition?: number
  createdAt: string
  updatedAt: string
}

interface BaanderDownloadList {
  folder: string
  downloads: BaanderDownloadEntry[]
  folderTotalBytes: number
  freeBytes: number | null
}

interface BaanderStartDownloadTransferRequest {
  account: BaanderDownloadAccount
  downloadId: string
  videoPublicId: string
  titleKind?: BaanderDownloadTitleKind
  titleId?: string
  url: string
  sha256: string
  title: string
  extension?: string
  original?: boolean
  sizeBytes?: number | null
  tracks?: BaanderDownloadTrackHint[]
}

interface BaanderDownloadMedia {
  downloadId: string
  url: string
  audioTracks: BaanderDownloadAudioTrack[]
  subtitleTracks: BaanderDownloadSubtitleTrack[]
  chapters: BaanderDownloadChapter[]
  /** Seconds at which offline viewing stopped, or null to start at the beginning. */
  resumePosition: number | null
}

interface BaanderDownloadChange {
  account: BaanderDownloadAccount
  downloadId: string | null
  downloads: BaanderDownloadEntry[]
}

interface BaanderOfflineProgressReport {
  videoPublicId: string
  titleKind: 'movie' | 'episode' | 'extra'
  titleId: string
  positionSeconds: number
  action: 'pause' | 'end'
  reportedAt: string
}

interface BaanderElectron {
  config: {
    getServerUrl: () => Promise<string>;
    setServerUrl: (url: string) => Promise<boolean>;
    setUser: (username: string, password: string) => Promise<boolean>;
    clearUser: (username: string) => Promise<boolean>;
    finishSetup: () => Promise<boolean>;
    /** Opens the server configuration window and closes the main window. */
    openSetup: () => Promise<boolean>;
    getThemeMood: () => Promise<string>;
    setThemeMood: (mood: string) => Promise<boolean>;
    getHardwareAcceleration: () => Promise<boolean>;
    /** Stores the setting; Chromium applies it at the next start of the app. */
    setHardwareAcceleration: (enabled: boolean) => Promise<boolean>;
  };
  downloads?: {
    claimDeviceId: (legacyId?: string) => string;
    accounts: () => Promise<BaanderDownloadAccount[]>;
    list: (account: BaanderDownloadAccount) => Promise<BaanderDownloadList>;
    startTransfer: (request: BaanderStartDownloadTransferRequest) => Promise<BaanderDownloadEntry>;
    pauseTransfer: (account: BaanderDownloadAccount, downloadId: string) => Promise<BaanderDownloadEntry | null>;
    resumeTransfer: (account: BaanderDownloadAccount, downloadId: string) => Promise<BaanderDownloadEntry | null>;
    deleteDownload: (account: BaanderDownloadAccount, downloadId: string) => Promise<boolean>;
    revealDownload: (account: BaanderDownloadAccount, downloadId: string) => Promise<boolean>;
    readTracks: (account: BaanderDownloadAccount, downloadId: string) => Promise<BaanderDownloadMedia | null>;
    enqueueProgress: (account: BaanderDownloadAccount, report: BaanderOfflineProgressReport) => Promise<BaanderOfflineProgressReport[]>;
    drainProgress: (account: BaanderDownloadAccount) => Promise<BaanderOfflineProgressReport[]>;
    ackProgress: (account: BaanderDownloadAccount, videoPublicId: string, reportedAt: string) => Promise<boolean>;
    discardProgress: (account: BaanderDownloadAccount, videoPublicId: string, reportedAt?: string) => Promise<boolean>;
    getFolder: () => Promise<string>;
    /** Opens the system's folder dialog; answers the new downloads folder, or null when the member cancels. */
    chooseFolder: () => Promise<string | null>;
    onChanged: (callback: (change: BaanderDownloadChange) => void) => () => void;
  };
}

interface Window {
  __BAANDER_API_URL__: string;
  BaanderWindow?: BaanderWindow;
  BaanderElectron?: BaanderElectron;
}
