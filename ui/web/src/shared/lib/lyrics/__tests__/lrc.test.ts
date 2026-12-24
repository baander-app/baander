import { describe, expect, it } from 'vitest'
import { lineAt, Lrc, timedLines, timestampToString } from '..'

const linesOf = (text: string) => Lrc.parse(text).lyrics.map(({ timestamp, content }) => [timestamp, content])

describe('Lrc', () => {
  it('reads the times of each line, and the tags of the file', () => {
    const lrc = Lrc.parse('[ti: Waterloo]\r\n[offset:500]\r[00:20.00] Second line \n[00:10.50][ 1 : 02 : 50 ]Repeated\nno time\n[00:40]')

    expect(lrc.info).toEqual({ ti: 'Waterloo', offset: '500' })
    expect(lrc.lyrics.map(({ timestamp, content }) => [timestamp, content])).toEqual([
      [20, 'Second line'], [10.5, 'Repeated'], [62.5, 'Repeated'], [40, ''],
    ])
  })

  it('keeps brackets in the text of a line', () => {
    expect(linesOf('[00:10.00]Hey [hey]')).toEqual([[10, 'Hey [hey]']])
    expect(linesOf('[00:10.00][Chorus] Hey')).toEqual([[10, '[Chorus] Hey']])
    expect(linesOf('[00:10.00] [Agnetha: solo]')).toEqual([[10, '[Agnetha: solo]']])
  })

  it('shows the lines sooner by the offset of the file, or by a moment without one', () => {
    const timesOf = (text: string) => timedLines(Lrc.parse(text)).map(({ timestamp }) => timestamp)

    expect(timesOf('[offset:+500]\n[00:20]b\n[00:10]a')).toEqual([9.5, 19.5])
    expect(timesOf('[offset:-500]\n[00:10]a')).toEqual([10.5])
    expect(timesOf('[Offset: 0]\n[00:10]a')).toEqual([10])
    expect(timesOf('[00:10]a\n[00:00.10]b')).toEqual([0, 9.85])
  })

  it('finds the line that is sung at a position', () => {
    const lines = timedLines(Lrc.parse('[offset:0]\n[00:10]a\n[00:20]b\n[00:20]c'))

    expect([0, 9.99, 10, 19.99, 20, 90].map((seconds) => lineAt(lines, seconds))).toEqual([-1, -1, 0, 0, 2, 2])
    expect(lineAt([], 5)).toBe(-1)
  })

  it('says a time in minutes and whole seconds', () => {
    expect([0, 9.99, 62.5, 7205].map(timestampToString)).toEqual(['00:00', '00:09', '01:02', '120:05'])
  })
})
