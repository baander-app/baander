#!/usr/bin/env node
/**
 * Generates the QML Lucide icon path table from the web client's installed
 * lucide-react package so the desktop client draws the same outline icons.
 *
 * Usage: node ui/qt/scripts/generate-lucide-icons.mjs [output.qml]
 */
import { readFileSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath, pathToFileURL } from 'node:url'

const scriptDir = dirname(fileURLToPath(import.meta.url))
const qtRoot = resolve(scriptDir, '..')
const repoRoot = resolve(qtRoot, '../..')
const lucideDir = resolve(repoRoot, 'ui/web/node_modules/lucide-react/dist/esm/icons')
const output = resolve(process.argv[2] || resolve(qtRoot, 'qml/desktop/components/LucideIcons.qml'))

/** Desktop icon keys mapped to Lucide icon module names. */
export const ICONS = {
  activity: 'activity',
  admin: 'shield',
  album: 'disc',
  albums: 'disc',
  audiobook: 'book-headphones',
  artists: 'user-round',
  'audio-lines': 'audio-lines',
  bell: 'bell',
  book: 'book',
  'book-open': 'book-open',
  bookmark: 'bookmark',
  browse: 'compass',
  check: 'check',
  'chevron-down': 'chevron-down',
  'chevron-left': 'chevron-left',
  'chevron-right': 'chevron-right',
  'chevron-up': 'chevron-up',
  clapperboard: 'clapperboard',
  clock: 'clock',
  close: 'x',
  compass: 'compass',
  collapse: 'panel-left-close',
  concerts: 'mic-vocal',
  disc: 'disc',
  download: 'download',
  ebooks: 'book-open',
  equalizer: 'sliders-horizontal',
  expand: 'panel-left-open',
  favorites: 'star',
  film: 'film',
  folder: 'folder',
  fullscreen: 'maximize-2',
  genres: 'tag',
  grid: 'layout-grid',
  grip: 'grip-vertical',
  home: 'house',
  layers: 'layers',
  'layout-grid': 'layout-grid',
  library: 'library',
  list: 'list',
  'list-music': 'list-music',
  lyrics: 'file-text',
  maximize: 'square',
  menu: 'menu',
  'mic-2': 'mic-vocal',
  minimize: 'minus',
  more: 'ellipsis',
  movies: 'film',
  music: 'music',
  mute: 'volume-x',
  next: 'skip-forward',
  notifications: 'bell',
  'panel-right': 'panel-right',
  party: 'users',
  pause: 'pause',
  pencil: 'pencil',
  play: 'play',
  playlists: 'list-music',
  plus: 'plus',
  podcast: 'podcast',
  podcasts: 'podcast',
  previous: 'skip-back',
  queue: 'list-music',
  radio: 'radio',
  recommended: 'sparkles',
  repeat: 'repeat',
  'repeat-one': 'repeat-1',
  restore: 'copy',
  search: 'search',
  settings: 'settings',
  settings2: 'settings-2',
  shield: 'shield',
  shuffle: 'shuffle',
  songs: 'audio-lines',
  sleep: 'moon',
  sparkles: 'sparkles',
  speed: 'gauge',
  star: 'star',
  trash: 'trash-2',
  'trending-up': 'trending-up',
  tv: 'tv',
  'user-round': 'user-round',
  'user-plus': 'user-plus',
  users: 'users',
  volume: 'volume-2',
  warning: 'triangle-alert',
  headphones: 'headphones',
  speakers: 'speaker',
  speaker: 'speaker',
  monitor: 'monitor',
  captions: 'captions',
  car: 'car',
  chapters: 'table-of-contents',
  disc3: 'disc-3',
  'map-pin': 'map-pin',
  tag: 'tag',
  'sliders-horizontal': 'sliders-horizontal',
  stop: 'square',
  avatar: 'circle-user',
  help: 'circle-help',
  loader: 'loader-circle',
  loader2: 'loader-circle',
  'check-circle': 'circle-check',
  'x-circle': 'circle-x',
  'alert-triangle': 'triangle-alert',
  lock: 'lock',
  key: 'key-round',
  copy: 'copy',
  eye: 'eye',
  arrows: 'arrow-up-down',
  filter: 'filter',
  terminal: 'terminal',
  undo: 'undo-2',
  'rotate-ccw': 'rotate-ccw',
  'rotate-cw': 'rotate-cw',
  'exit-fullscreen': 'minimize',
  save: 'save',
  logout: 'log-out',
}

function number(value) {
  return Number(value)
}

function pointsPath(points) {
  const nums = String(points).trim().split(/[\s,]+/).map(Number)
  if (nums.length < 2 || nums.length % 2 !== 0) return ''
  let path = `M${nums[0]} ${nums[1]}`
  for (let i = 2; i < nums.length; i += 2) path += ` L${nums[i]} ${nums[i + 1]}`
  return path
}

function shapeToPath(tag, attrs) {
  switch (tag) {
    case 'path': {
      // Each Lucide node is a separate SVG element, so a relative moveto starts
      // from the element origin rather than the previous element's endpoint.
      const d = attrs.d || ''
      return /^\s*m/.test(d) ? `M0 0 ${d.trim()}` : d
    }
    case 'line':
      return `M${attrs.x1} ${attrs.y1} L${attrs.x2} ${attrs.y2}`
    case 'polyline':
    case 'polygon': {
      const path = pointsPath(attrs.points)
      return tag === 'polygon' && path ? `${path} Z` : path
    }
    case 'circle': {
      const cx = number(attrs.cx), cy = number(attrs.cy), r = number(attrs.r)
      return `M${cx - r} ${cy} a${r} ${r} 0 1 0 ${2 * r} 0 a${r} ${r} 0 1 0 ${-2 * r} 0 Z`
    }
    case 'ellipse': {
      const cx = number(attrs.cx), cy = number(attrs.cy), rx = number(attrs.rx), ry = number(attrs.ry)
      return `M${cx - rx} ${cy} a${rx} ${ry} 0 1 0 ${2 * rx} 0 a${rx} ${ry} 0 1 0 ${-2 * rx} 0 Z`
    }
    case 'rect': {
      const x = number(attrs.x), y = number(attrs.y), w = number(attrs.width), h = number(attrs.height)
      let rx = attrs.rx === undefined ? 0 : number(attrs.rx)
      let ry = attrs.ry === undefined ? rx : number(attrs.ry)
      if (rx > w / 2) rx = w / 2
      if (ry > h / 2) ry = h / 2
      if (rx === 0 || ry === 0) return `M${x} ${y} H${x + w} V${y + h} H${x} Z`
      return `M${x + rx} ${y} H${x + w - rx} A${rx} ${ry} 0 0 1 ${x + w} ${y + ry}`
        + ` V${y + h - ry} A${rx} ${ry} 0 0 1 ${x + w - rx} ${y + h}`
        + ` H${x + rx} A${rx} ${ry} 0 0 1 ${x} ${y + h - ry}`
        + ` V${y + ry} A${rx} ${ry} 0 0 1 ${x + rx} ${y} Z`
    }
    default:
      return ''
  }
}

async function loadIcon(moduleName) {
  let current = moduleName
  for (let depth = 0; depth < 8; ++depth) {
    const file = resolve(lucideDir, `${current}.mjs`)
    const source = readFileSync(file, 'utf8')
    const alias = /^export \{ default \} from '\.\/([^']+)\.mjs';?$/m.exec(source)
    if (alias) {
      current = alias[1]
      continue
    }
    const url = pathToFileURL(file).href
    const loaded = await import(url)
    if (!loaded.__iconData) throw new Error(`Lucide icon ${moduleName} (${current}) has no __iconData`)
    return loaded.__iconData
  }
  throw new Error(`Lucide icon ${moduleName} alias chain is too deep`)
}

const packages = new Map()
const generated = {}
for (const [key, moduleName] of Object.entries(ICONS).sort(([a], [b]) => a.localeCompare(b))) {
  let data = packages.get(moduleName)
  if (!data) {
    data = await loadIcon(moduleName)
    packages.set(moduleName, data)
  }
  const path = data.node.map(([tag, attrs]) => shapeToPath(tag, attrs)).filter(Boolean).join(' ')
  if (!path) throw new Error(`Lucide icon ${moduleName} produced no path`)
  generated[key] = path
}

const license = readFileSync(resolve(repoRoot, 'ui/web/node_modules/lucide-react/LICENSE'), 'utf8').trim()
const lines = [
  '// Auto-generated by ui/qt/scripts/generate-lucide-icons.mjs from lucide-react.',
  '// Lucide ISC license; see ui/qt/icons/Lucide-LICENSE.txt.',
  `// Source license metadata: ${license.split('\n')[0]}`,
  'pragma Singleton',
  'import QtQuick',
  '',
  'QtObject {',
  '    readonly property var paths: ({',
  ...Object.entries(generated).map(([key, path]) => `        ${JSON.stringify(key)}: ${JSON.stringify(path)},`),
  '    })',
  '',
  '    function pathFor(iconName) {',
  '        const key = String(iconName || "").toLowerCase()',
  '        return paths[key] !== undefined ? paths[key] : paths.disc',
  '    }',
  '',
  '    function has(iconName) {',
  '        return paths[String(iconName || "").toLowerCase()] !== undefined',
  '    }',
  '}',
  '',
]
writeFileSync(output, lines.join('\n'))
console.log(`Wrote ${Object.keys(generated).length} Lucide icons to ${output}`)
