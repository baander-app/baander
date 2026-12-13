// @vitest-environment node
import { Linter } from 'eslint'
import { describe, expect, it } from 'vitest'
import { assetImportInRoot } from '../../eslint/asset-import-in-root.js'

function findings(code: string, filename = 'src/features/party/pages/__tests__/refusal-messages.test.js'): string[] {
  const linter = new Linter({ configType: 'flat' })
  const messages = linter.verify(code, [
    {
      files: ['**/*.js'],
      plugins: {
        baander: {
          rules: {
            'asset-import-in-root': assetImportInRoot,
          },
        },
      },
      rules: {
        'baander/asset-import-in-root': 'error',
      },
    },
  ], { filename })

  return messages.map((message) => message.ruleId === null ? message.message : message.message.split(' ')[0])
}

describe('baander/asset-import-in-root', () => {
  it('reports a ?raw import of a server file outside ui/web', () => {
    expect(findings("import refusals from '../../../../../../../src/Party/Application/Exception/PartyRefusal.php?raw'"))
      .toEqual(['../../../../../../../src/Party/Application/Exception/PartyRefusal.php?raw'])
  })

  it('reports ?url, ?inline, SVG and WebAssembly imports outside ui/web, static or dynamic', () => {
    const filename = 'tests/party/server-contract.test.js'

    expect(findings("import fixture from '../../../../tests/Fixtures/LiveUpdates/protocol.json?url'", filename))
      .toEqual(['../../../../tests/Fixtures/LiveUpdates/protocol.json?url'])
    expect(findings("const logo = import('../../../site/public/logo.svg')", filename)).toEqual(['../../../site/public/logo.svg'])
    expect(findings("export { default } from '../../../shared/icon.svg?inline'", filename)).toEqual(['../../../shared/icon.svg?inline'])
    expect(findings("import decoder from '../../../../relay/decoder.wasm'", filename)).toEqual(['../../../../relay/decoder.wasm'])
  })

  it('reports an import.meta.glob that loads files outside ui/web', () => {
    const filename = 'tests/live-updates/server-census.test.js'

    expect(findings("import.meta.glob('../../../../src/Party/**/*.php', { query: '?raw', eager: true })", filename)).toEqual(['../../../../src/Party/'])
    expect(findings("import.meta.glob(['../../src/**/*.ts', '../../../../docs/**/*.md'], { query: '?raw' })", filename)).toEqual(['../../../../docs/'])
    expect(findings("import.meta.glob('../../../site/public/*.svg')", filename)).toEqual(['../../../site/public/'])
  })

  it('accepts access-checked imports that stay inside ui/web', () => {
    expect(findings("import correction from './__fixtures__/focal-clear-autoeq.txt?raw'", 'src/features/equalizer/profile-exchange.test.js')).toEqual([])
    expect(findings("import theme from '@/shared/theme/theme.css?inline'")).toEqual([])
    expect(findings("import.meta.glob(['../../src/**/*.{test,spec}.{ts,tsx}', '../../tests/**/*.ts'], { query: '?raw' })", 'tests/live-updates/coverage.test.js')).toEqual([])
    expect(findings("import worker from 'jassub/dist/jassub-worker.wasm?url'")).toEqual([])
  })

  it('leaves imports that Vite does not access-check to the module resolver', () => {
    expect(findings("import { refusals } from '../../../../../../../src/generated/refusals.js'")).toEqual([])
    expect(findings("import.meta.glob('../../../shared/src/**/*.ts')", 'tests/live-updates/shared-census.test.js')).toEqual([])
  })
})
