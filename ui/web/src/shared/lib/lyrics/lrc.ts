export interface Lyric {
  timestamp: number
  content: string
}

export interface Info {
  [key: string]: string
}

const TAG_REGEXP = /^\s*\[([^\]]*)\]/
const INFO_REGEXP = /^\s*(\w+)\s*:(.*)$/
const TIME_REGEXP = /^\s*(\d+)\s*:\s*(\d+(\s*[.:]\s*\d+)?)\s*$/

interface ParsedLine { timestamps: number[]; info: [string, string][]; content: string }

function parseTime(tag: string): number | null {
  const matches = TIME_REGEXP.exec(tag)
  if (!matches) return null
  return parseFloat(matches[1]) * 60 + parseFloat(matches[2].replace(/\s+/g, '').replace(':', '.'))
}

/** The tags at the start of the line. A bracket that is no time or `key:value`, such as `[Chorus]`, is text. */
function parseLine(line: string): ParsedLine {
  const parsed: ParsedLine = { timestamps: [], info: [], content: line }
  for (let tag = TAG_REGEXP.exec(parsed.content); tag; tag = TAG_REGEXP.exec(parsed.content)) {
    const timestamp = parseTime(tag[1])
    const info = timestamp === null && parsed.timestamps.length === 0 ? INFO_REGEXP.exec(tag[1]) : null
    if (timestamp !== null) parsed.timestamps.push(timestamp)
    else if (info) parsed.info.push([info[1], info[2].trim()])
    else break
    parsed.content = parsed.content.slice(tag[0].length)
  }
  parsed.content = parsed.content.trim()
  return parsed
}

/** `mm:ss`, with more digits for the minutes of a time that has them. */
export function timestampToString(timestamp: number): string {
  return [timestamp / 60, timestamp % 60].map((part) => Math.floor(part).toString().padStart(2, '0')).join(':')
}

export class Lrc {
  info: Info = {}
  lyrics: Lyric[] = []

  static parse(text: string): Lrc {
    const lyrics: Lyric[] = []
    const info: Info = {}

    for (const line of text.split(/\r\n|[\n\r]/)) {
      const parsed = parseLine(line)
      Object.assign(info, Object.fromEntries(parsed.info))
      for (const timestamp of parsed.timestamps) lyrics.push({ timestamp, content: parsed.content })
    }

    const lrc = new Lrc()
    lrc.lyrics = lyrics
    lrc.info = info
    return lrc
  }

  offset(offsetTime: number): void {
    for (const lyric of this.lyrics) {
      lyric.timestamp += offsetTime
      if (lyric.timestamp < 0) lyric.timestamp = 0
    }
  }

  clone(): Lrc {
    const c = new Lrc()
    c.info = { ...this.info }
    c.lyrics = this.lyrics.map((l) => ({ ...l }))
    return c
  }
}
