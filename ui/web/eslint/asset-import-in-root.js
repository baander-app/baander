import { dirname, isAbsolute, relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const webRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const accessChecked = /[?&](?:raw|url|inline)\b|\.svg\b|\.wasm(?:$|\?)/
const accessCheckedQuery = /^\??(?:raw|url|inline)\b/

/**
 * Reports an import that Vite access-checks when it resolves outside `ui/web`: `?raw`, `?url` and
 * `?inline` imports, SVG and WebAssembly files, and `import.meta.glob` calls that load them. Under
 * `server.fs.strict`, Vite serves such a file from outside its `fs.allow` root (`ui/web`, the
 * nearest package root, since no workspace marker sits above it) only after the importer's import
 * analysis has added it to `safeModulePaths`. Vitest's `fsModuleCache` serves a cached importer
 * without that analysis, so once the imported file changes, loading it fails with "Denied ID" and
 * the test file collects no tests, while a fresh checkout still passes.
 *
 * @type {import('eslint').Rule.RuleModule}
 */
export const assetImportInRoot = {
  meta: {
    type: 'problem',
    docs: {
      description: 'Keep imports that Vite access-checks inside ui/web',
    },
    messages: {
      outside: '{{source}} reaches outside ui/web, where Vite denies it once Vitest has cached the importer. Read the file with readFileSync from node:fs in a test under ui/web/tests, resolving its path from process.cwd().',
    },
    schema: [],
  },
  create(context) {
    const importerDirectory = dirname(resolve(context.cwd, context.filename))

    const check = (node, path) => {
      const target = resolvedPath(path, importerDirectory)
      if (target !== null && isOutsideWebRoot(target)) {
        context.report({ node, messageId: 'outside', data: { source: path } })
      }
    }
    const checkSource = (source) => {
      if (source?.type === 'Literal' && typeof source.value === 'string' && accessChecked.test(source.value)) {
        check(source, source.value)
      }
    }

    return {
      ImportDeclaration: (node) => checkSource(node.source),
      ImportExpression: (node) => checkSource(node.source),
      ExportAllDeclaration: (node) => checkSource(node.source),
      ExportNamedDeclaration: (node) => checkSource(node.source),
      CallExpression(node) {
        if (!isImportMetaGlob(node.callee)) return

        const loadsCheckedFiles = loadsAccessCheckedQuery(node.arguments[1])
        for (const pattern of globPatterns(node.arguments[0])) {
          if (loadsCheckedFiles || accessChecked.test(pattern.value)) check(pattern, globBase(pattern.value))
        }
      },
    }
  },
}

function resolvedPath(path, importerDirectory) {
  const file = path.replace(/[?#].*$/, '')
  if (file.startsWith('.')) return resolve(importerDirectory, file)
  if (file.startsWith('@/')) return resolve(webRoot, 'src', file.slice(2))

  return null
}

function isOutsideWebRoot(path) {
  const fromRoot = relative(webRoot, path)

  return fromRoot.startsWith('..') || isAbsolute(fromRoot)
}

function isImportMetaGlob(callee) {
  return callee.type === 'MemberExpression'
    && callee.property.type === 'Identifier'
    && callee.property.name === 'glob'
    && callee.object.type === 'MetaProperty'
    && callee.object.meta.name === 'import'
    && callee.object.property.name === 'meta'
}

function globPatterns(argument) {
  const elements = argument?.type === 'ArrayExpression' ? argument.elements : [argument]

  return elements.filter((element) => element?.type === 'Literal'
    && typeof element.value === 'string'
    && !element.value.startsWith('!'))
}

function loadsAccessCheckedQuery(options) {
  if (options?.type !== 'ObjectExpression') return false

  return options.properties.some((property) => property.type === 'Property'
    && property.key.type === 'Identifier'
    && (property.key.name === 'query' || property.key.name === 'as')
    && property.value.type === 'Literal'
    && typeof property.value.value === 'string'
    && accessCheckedQuery.test(property.value.value))
}

/** The directory part of a glob before its first wildcard, which every match lies under. */
function globBase(pattern) {
  const wildcard = pattern.search(/[*?{[]/)
  if (wildcard === -1) return pattern

  return pattern.slice(0, pattern.lastIndexOf('/', wildcard) + 1) || './'
}
