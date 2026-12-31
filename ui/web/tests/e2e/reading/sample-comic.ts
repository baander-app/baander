import type { PageSize } from './sample-page'

const EDGE = 60
const GUTTER = 30

interface Panel {
  x: number
  y: number
  width: number
  height: number
}

/** Three rows of panels, whose cut changes from page to page. */
function panelsOf(page: number, [width, height]: PageSize): Panel[] {
  const inner = width - 2 * EDGE
  const row = (height - 2 * EDGE - 2 * GUTTER) / 3

  return [0, 1, 2].flatMap(index => {
    const y = EDGE + index * (row + GUTTER)
    if ((page + index) % 3 === 0) return [{ x: EDGE, y, width: inner, height: row }]
    const first = (inner - GUTTER) * ((page + index) % 2 === 0 ? 0.6 : 0.4)

    return [
      { x: EDGE, y, width: first, height: row },
      { x: EDGE + first + GUTTER, y, width: inner - GUTTER - first, height: row },
    ]
  })
}

/** A night at the harbour: a sky, the moon, the water, and somebody with a lantern. */
function drawPanel({ x, y, width, height }: Panel, page: number, index: number): string {
  const hue = (page * 31 + index * 23) % 360
  const shore = height * 0.68
  const stands = width * (0.25 + ((page + index) % 4) * 0.15)

  return `<svg x="${x}" y="${y}" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}">
    <rect width="${width}" height="${height}" fill="hsl(${hue} 45% 26%)"/>
    <circle cx="${width * 0.78}" cy="${height * 0.24}" r="${height * 0.11}" fill="hsl(${hue} 70% 88%)"/>
    <rect y="${shore}" width="${width}" height="${height - shore}" fill="hsl(${hue} 50% 16%)"/>
    <path d="M0 ${shore} L${width * 0.3} ${height * 0.5} L${width * 0.55} ${shore} Z" fill="hsl(${hue} 40% 12%)"/>
    <circle cx="${stands}" cy="${shore - 150}" r="34" fill="#f3d9b8"/>
    <path d="M${stands - 46} ${shore} L${stands - 26} ${shore - 116} H${stands + 26} L${stands + 46} ${shore} Z" fill="hsl(${(hue + 180) % 360} 65% 52%)"/>
    <circle cx="${stands + 70}" cy="${shore - 70}" r="16" fill="#ffe27a"/>
    <rect x="24" y="24" rx="30" width="${width * 0.42}" height="86" fill="#fff" stroke="#111" stroke-width="5"/>
    <path d="M50 58 H${width * 0.42 - 20} M50 80 H${width * 0.3}" stroke="#111" stroke-width="7" stroke-linecap="round"/>
    <rect width="${width}" height="${height}" fill="none" stroke="#111" stroke-width="8"/>
  </svg>`
}

/** A page of the invented Sample Tales. From right to left its panels are drawn from the other side. */
export function sampleComicPage(page: number, size: PageSize, rightToLeft: boolean): string {
  const [width, height] = size
  const panels = panelsOf(page, size)
    .map(panel => rightToLeft ? { ...panel, x: width - panel.x - panel.width } : panel)
    .map((panel, index) => drawPanel(panel, page, index))

  return `<svg xmlns="http://www.w3.org/2000/svg" width="${width}" height="${height}" viewBox="0 0 ${width} ${height}">
    <rect width="${width}" height="${height}" fill="#fff"/>
    ${panels.join('')}
    <text x="${width / 2}" y="${height - 18}" text-anchor="middle" font-family="sans-serif" font-size="34" font-weight="700" fill="#111">${page}</text>
  </svg>`
}
