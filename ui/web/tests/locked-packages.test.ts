import { describe, expect, it } from 'vitest'
import { packagesOutsideLock } from './locked-packages'

const lock = `__metadata:
  version: 8

"@baander/web@workspace:.":
  version: 0.0.0-use.local
  resolution: "@baander/web@workspace:."
  dependencies:
    react-slider: "npm:^1.6.0"

"@esbuild/aix-ppc64@npm:0.28.2":
  version: 0.28.2
  resolution: "@esbuild/aix-ppc64@npm:0.28.2"

"react-slider@npm:^1.6.0":
  version: 1.6.3
  resolution: "react-slider@npm:1.6.3"
`

const installed = (slider: string) => `__metadata:
  version: 1

"@baander/web@workspace:.":
  locations:
    - ""
  bin:
    ".":
      "slider": "react-slider/cli.js"

"react-slider@virtual:473c8e9e#npm:${slider}":
  locations:
    - "node_modules/react-slider"
`

describe('packagesOutsideLock', () => {
  it('accepts an install that leaves out the packages of other platforms', () => {
    expect(packagesOutsideLock(lock, installed('1.6.3'))).toEqual([])
  })

  it('names a package installed at a version the lock no longer holds', () => {
    expect(packagesOutsideLock(lock, installed('1.6.1'))).toEqual(['react-slider@npm:1.6.1'])
  })
})
