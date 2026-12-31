export interface Point {
  x: number
  y: number
}

export interface Size {
  width: number
  height: number
}

/** A part of the stage, the area that shows the pages. */
export interface Area extends Size {
  left: number
  top: number
}
