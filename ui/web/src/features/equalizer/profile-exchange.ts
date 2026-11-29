import { decodeEqSettings, defaultEqSettings, validateAudioPreferencePayload } from '@/features/settings/audio-preference-payload'
import type { ParametricEqFilter } from '@/features/settings/settings-actions'
import { EQ_PROFILE_ICONS, type EqProfile, type EqProfileIcon } from './stores/eq-profiles-store'

export const PROFILE_FILE_MAX_BYTES = 64 * 1024
export const PROFILE_PAYLOAD_MAX_BYTES = 16 * 1024
const NUMBER = '[+-]?(?:\\d+(?:\\.\\d*)?|\\.\\d+)'
const PREAMP = new RegExp(`^Preamp:\\s*(${NUMBER})\\s+dB$`, 'i')
const FILTER = new RegExp(`^Filter(?:\\s+\\d+)?:\\s*(ON|OFF)\\s+(PK|PEQ|LS|LSC|HS|HSC)\\s+Fc\\s+(${NUMBER})\\s+Hz\\s+Gain\\s+(${NUMBER})\\s+dB\\s+Q\\s+(${NUMBER})$`, 'i')

export type ExchangeEqPayload = Record<string, unknown> | []

export interface ImportedEqProfile {
  name: string
  icon: EqProfileIcon
  payload: ExchangeEqPayload
}

function object(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
}

function byteLength(text: string): number {
  return new TextEncoder().encode(text).length
}

function validateName(name: unknown): string {
  if (typeof name !== 'string' || !name.trim() || [...name].length > 255) {
    throw new Error('Profile name must contain 1–255 characters.')
  }
  return name
}

function validatePayload(payload: unknown): ExchangeEqPayload {
  if (Array.isArray(payload) && payload.length === 0) return payload as []
  if (!object(payload)) throw new Error('Profile settings must be an object.')
  if (byteLength(JSON.stringify(payload)) > PROFILE_PAYLOAD_MAX_BYTES) throw new Error('Profile settings exceed 16 KiB.')
  if (Object.hasOwn(payload, 'schemaVersion')) validateAudioPreferencePayload(payload)
  return payload
}

/** Preserve opaque historical settings without manufacturing a current snapshot. */
export function exportBaanderProfile(profile: ImportedEqProfile): string {
  const document = {
    format: 'baander-eq-profile',
    schemaVersion: 1,
    name: validateName(profile.name),
    icon: profile.icon,
    settings: validatePayload(profile.payload),
  }
  return JSON.stringify(document) + '\n'
}

export function importEqProfile(text: string, fallbackName: string): ImportedEqProfile {
  if (byteLength(text) > PROFILE_FILE_MAX_BYTES) throw new Error('Profile file exceeds 64 KiB.')
  const source = text.replace(/^\uFEFF/, '')
  if (!source.trim()) throw new Error('Profile file is empty.')
  if (source.trimStart().startsWith('{') || source.trimStart().startsWith('[')) {
    const document: unknown = JSON.parse(source)
    if (!object(document) || document.format !== 'baander-eq-profile' || document.schemaVersion !== 1) {
      throw new Error('Unsupported Bånder profile document version.')
    }
    if (Object.keys(document).some((key) => !['format', 'schemaVersion', 'name', 'icon', 'settings'].includes(key))) {
      throw new Error('Unsupported Bånder profile document fields.')
    }
    if (!EQ_PROFILE_ICONS.includes(document.icon as EqProfileIcon)) throw new Error('Invalid profile icon.')
    return { name: validateName(document.name), icon: document.icon as EqProfileIcon, payload: validatePayload(document.settings) }
  }
  return { name: validateName(fallbackName), icon: 'custom', payload: parseCorrection(source) }
}

function parseCorrection(source: string): Record<string, unknown> {
  let preampDb = 0
  let foundPreamp = false
  const filters: ParametricEqFilter[] = []
  for (const [index, raw] of source.split(/\r?\n/).entries()) {
    const line = raw.split('#', 1)[0].trim()
    if (!line) continue
    const fail = (message: string): never => { throw new Error(`Line ${index + 1}: ${message}`) }
    const preamp = PREAMP.exec(line)
    if (preamp) {
      if (foundPreamp) fail('Multiple preamps are not supported.')
      preampDb = Number(preamp[1])
      if (preampDb < -24 || preampDb > 24) fail('Preamp must be between -24 and 24 dB.')
      foundPreamp = true
      continue
    }
    const match = FILTER.exec(line)
    if (!match) fail('Unsupported correction command. Use PK/PEQ, LS/LSC or HS/HSC with Fc, Gain and Q.')
    const [, state, alias, frequency, gain, q] = match!
    const filter: ParametricEqFilter = {
      enabled: state.toUpperCase() === 'ON',
      type: /^(PK|PEQ)$/i.test(alias) ? 'peaking' : /^LS/i.test(alias) ? 'lowshelf' : 'highshelf',
      frequency: Number(frequency),
      gain: Number(gain),
      q: Number(q),
    }
    if (filter.frequency < 20 || filter.frequency > 20000) fail('Frequency must be between 20 and 20000 Hz.')
    if (filter.gain < -24 || filter.gain > 24) fail('Gain must be between -24 and 24 dB.')
    if (filter.q < 0.1 || filter.q > 20) fail('Q must be between 0.1 and 20.')
    if (filters.length === 15) fail('At most 15 filters are supported.')
    filters.push(filter)
  }
  if (!foundPreamp && filters.length === 0) throw new Error('The file contains no correction commands.')
  return { ...defaultEqSettings(), eqMode: 'parametric', preampDb, filters }
}

/** Text carries only input preamp and the parametric filters, in stored order. */
export function exportApoCorrection(profile: Pick<EqProfile, 'name' | 'payload'>): string {
  const decoded = decodeEqSettings(profile.payload)
  if (decoded.kind !== 'supported' || decoded.patch.eqMode !== 'parametric' || !decoded.patch.filters) {
    throw new Error('Text export requires a saved parametric correction. Use Bånder export for this profile.')
  }
  const aliases = { peaking: 'PK', lowshelf: 'LSC', highshelf: 'HSC' }
  return [
    `# ${profile.name.replace(/[\r\n]/g, ' ')}`,
    '# Input preamp and parametric filters only. Use Bånder format for the complete processing chain.',
    `Preamp: ${decoded.patch.preampDb ?? 0} dB`,
    ...decoded.patch.filters.map((filter, index) =>
      `Filter ${index + 1}: ${filter.enabled ? 'ON' : 'OFF'} ${aliases[filter.type]} Fc ${filter.frequency} Hz Gain ${filter.gain} dB Q ${filter.q}`),
    '',
  ].join('\n')
}
