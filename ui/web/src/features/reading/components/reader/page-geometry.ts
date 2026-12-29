import { MAX_ZOOM } from './reader-thresholds'

export interface Point {
  x: number
  y: number
}

export interface Size {
  width: number
  height: number
}

export type PageFit = 'page' | 'width'

/**
 * Where a sheet stands on the stage, the area that shows it. `across` and `down` say how far a sheet larger than the stage
 * is moved: 0 shows its start, 1 its end. As shares they stay true when the stage or the sheet changes.
 */
export interface PageView {
  zoom: number
  across: number
  down: number
}

export interface SheetPlace extends Size {
  left: number
  top: number
}

export const FITTED: PageView = { zoom: 1, across: 0, down: 0 }

/** Less than this many px beyond the stage count as none. */
const REST = 0.5

function clamp(value: number, low: number, high: number): number {
  return Math.min(high, Math.max(low, value))
}

function overflow(sheet: number, stage: number): number {
  return Math.max(0, sheet - stage)
}

function shareOf(moved: number, over: number): number {
  return over > 0 ? clamp(moved / over, 0, 1) : 0
}

/** The size at which a sheet of this `aspect` fits the stage. */
export function fittedSize(stage: Size, aspect: number, fit: PageFit): Size {
  const height = stage.width / aspect

  return fit === 'width' || height <= stage.height
    ? { width: stage.width, height }
    : { width: stage.height * aspect, height: stage.height }
}

export function placeSheet(stage: Size, fitted: Size, view: PageView): SheetPlace {
  const width = fitted.width * view.zoom
  const height = fitted.height * view.zoom

  return {
    width,
    height,
    left: width > stage.width ? -overflow(width, stage.width) * view.across : (stage.width - width) / 2,
    top: height > stage.height ? -overflow(height, stage.height) * view.down : (stage.height - height) / 2,
  }
}

/** Zooms so that what lay under `from` lies under `to`, as far as the sheet reaches. */
export function zoomSheet(stage: Size, fitted: Size, view: PageView, wanted: number, from: Point, to = from): PageView {
  const zoom = clamp(wanted, 1, MAX_ZOOM)
  const before = placeSheet(stage, fitted, view)
  const grown = zoom / view.zoom
  const left = to.x - (from.x - before.left) * grown
  const top = to.y - (from.y - before.top) * grown

  return {
    zoom,
    across: shareOf(-left, overflow(before.width * grown, stage.width)),
    down: shareOf(-top, overflow(before.height * grown, stage.height)),
  }
}

/** Moves the sheet with a hand that went `by` px, and stops at the edges. */
export function moveSheet(stage: Size, fitted: Size, view: PageView, by: Point): PageView {
  const overX = overflow(fitted.width * view.zoom, stage.width)
  const overY = overflow(fitted.height * view.zoom, stage.height)

  return {
    zoom: view.zoom,
    across: shareOf(overX * view.across - by.x, overX),
    down: shareOf(overY * view.down - by.y, overY),
  }
}

export interface SheetRoom {
  left: boolean
  right: boolean
  up: boolean
  down: boolean
}

/** On which sides more of the sheet lies outside the stage. */
export function sheetRoom(stage: Size, fitted: Size, view: PageView): SheetRoom {
  const overX = overflow(fitted.width * view.zoom, stage.width)
  const overY = overflow(fitted.height * view.zoom, stage.height)

  return {
    left: overX * view.across > REST,
    right: overX * (1 - view.across) > REST,
    up: overY * view.down > REST,
    down: overY * (1 - view.down) > REST,
  }
}

export function hasRoom(room: SheetRoom): boolean {
  return room.left || room.right || room.up || room.down
}
