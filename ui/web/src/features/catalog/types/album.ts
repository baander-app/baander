/** Shared song entry type used by catalog components and player store. */
export interface SongEntry {
  publicId: string
  title: string
  available?: boolean
  artistName?: string
  albumName?: string
  /** Release language stored on the album, unchanged. */
  albumLanguage?: string
  albumPublicId?: string
  duration?: number
  year?: number
}

export interface CoverImage {
  url: string
  blurhash: string | null
}

export interface ArtistCredit {
  publicId: string
  name: string
  role: string | null
}

export interface AlbumSummary {
  publicId: string
  title: string
  type: string
  year: number | null
  label: string | null
  barcode: string | null
  country: string | null
  catalogNumber: string | null
  language: string | null
  disambiguation: string | null
  annotation: string | null
  /** The MusicBrainz release group. */
  mbid: string | null
  /** The MusicBrainz release (edition) a match chose; null until a match is applied. */
  releaseMbid: string | null
  discogsId: string | null
  spotifyId: string | null
  createdAt: string
  coverImage: CoverImage | null
  artists: ArtistCredit[]
  /** Fields locked from automatic updates. */
  lockedFields: string[]
}

export interface SongSummary {
  publicId: string
  albumId: string
  title: string
  available?: boolean
  /** File path; only administrators receive it. */
  path?: string
  length: number | null
  track: number | null
  disc: number | null
  bitrate: number | null
  explicit: boolean
  year: number | null
  lyrics: string | null
  artistName: string | null
  albumName: string | null
  /** Release language stored on the song's album, unchanged. */
  albumLanguage: string | null
  createdAt: string
  /** Free-text comment (present on detail responses). */
  comment?: string | null
  /** File MIME type (present on detail responses). */
  mimeType?: string | null
  /** MusicBrainz ID (present on detail responses). */
  mbid?: string | null
  /** Discogs ID (present on detail responses). */
  discogsId?: string | null
  /** Spotify ID (present on detail responses). */
  spotifyId?: string | null
  /** Fields locked from automatic updates (present on detail responses). */
  lockedFields?: string[]
}

export interface AlbumDetail extends AlbumSummary {
  songs: SongSummary[]
}
