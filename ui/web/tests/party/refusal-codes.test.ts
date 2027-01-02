import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'
import { PARTY_REFUSAL_CODES } from '@/features/party/refusal-messages'

// Read from disk, not as a `?raw` import: Vite's fs.allow covers only ui/web, and once Vitest's
// module cache holds the importer, a changed server file outside it fails the check with "Denied ID".
const server = (path: string) => readFileSync(resolve(process.cwd(), '../../src', path), 'utf8')
const serverRefusals = server('Party/Application/Exception/PartyRefusal.php')
const socketReasons = server('Shared/Interface/WebSocket/WebSocketErrorReason.php')

describe('party refusal codes', () => {
  it('knows every refusal code the server sends, and the one with which a busy socket drops a command', () => {
    const codes = [...serverRefusals.matchAll(/^\s*case \w+ = '([a-z_]+)';$/gm)].map(match => match[1])
    const busy = socketReasons.match(/^\s*case RateLimited = '([a-z_]+)';$/m)?.[1]

    expect(codes.length).toBeGreaterThan(0)
    expect(busy).toBeDefined()
    expect([...PARTY_REFUSAL_CODES].sort()).toEqual([...codes, busy].sort())
  })
})
