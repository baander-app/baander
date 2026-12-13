import { AxiosError } from 'axios'
import { describe, expect, it } from 'vitest'
import i18n from 'i18next'
import '@/shared/i18n'
import serverRefusals from '../../../../../../../src/Party/Application/Exception/PartyRefusal.php?raw'
import {
  OWN_PARTY_NOTICES,
  PARTY_REFUSAL_CODES,
  ownPartyNoticeMessage,
  partyFailureMessage,
  partyRefusal,
  partyRefusalMessage,
} from '../../refusal-messages'

const t = i18n.t.bind(i18n)

function answered(status: number, data: unknown): AxiosError {
  return new AxiosError('Failed', 'ERR_BAD_REQUEST', undefined, undefined, {
    status,
    statusText: '',
    headers: {},
    config: {} as never,
    data,
  })
}

describe('party refusal messages', () => {
  it('knows every refusal code the server sends', () => {
    const codes = [...serverRefusals.matchAll(/^\s*case \w+ = '([a-z_]+)';$/gm)].map(match => match[1])

    expect(codes.length).toBeGreaterThan(0)
    expect([...PARTY_REFUSAL_CODES].sort()).toEqual(codes.sort())
  })

  it.each([
    ['refusal code', PARTY_REFUSAL_CODES.map(code => partyRefusalMessage(code, t))],
    ['notice about the user', OWN_PARTY_NOTICES.map(notice => ownPartyNoticeMessage(notice, t))],
  ])('gives every %s its own message', (_, messages) => {
    for (const message of messages) {
      expect(message).not.toMatch(/^party\./)
      expect(message.length).toBeGreaterThan(10)
    }
    expect(new Set(messages).size).toBe(messages.length)
  })

  it.each(PARTY_REFUSAL_CODES)('reads %s from a refused request and says what happened', code => {
    const error = answered(409, {
      error: {
        code: 409,
        message: 'Refused',
        details: { reason: code },
      },
    })

    expect(partyRefusal(error)).toBe(code)
    expect(partyFailureMessage(error, t)).toBe(partyRefusalMessage(code, t))
  })

  it('tells a missing party and any other failure apart from a refusal', () => {
    expect(partyRefusal(answered(409, { error: { code: 409, message: 'Refused', details: { reason: 'another_rule' } } }))).toBeNull()
    expect(partyFailureMessage(answered(404, null), t)).toBe('This party link does not work. Ask the host to send it again.')
    expect(partyFailureMessage(new Error('offline'), t)).toBe(t('party.entry.failed'))
  })
})
