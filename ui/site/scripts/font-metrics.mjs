// Extracts the per-codepoint advance widths the site's manual tables need from the
// bundled Fontsource faces, and writes them to font-metrics.json beside this script.
// The build reads that file to fix each manual table's column widths, so a paint that
// lands while the document still streams cannot renegotiate them, and the webfont's
// late arrival cannot move their boundaries.
//
// The woff2 container follows the W3C WOFF File Format 2.0: a 48-byte header, a table
// directory whose lengths are UIntBase128 varints, then one brotli stream holding every
// table's bytes in directory order. 'glyf' and 'loca' invert the usual transform
// encoding — version 3 is their null transform — and the transformed 'hmtx' stores its
// advance stream after a flags byte. Advance widths vary with weight in these variable
// faces, so the HVAR table's deltas are resolved at the weights the tables' own text
// uses: the body's 400, strong emphasis at 600 and header cells at 700.
import { readFileSync, writeFileSync } from 'node:fs';
import { brotliDecompressSync } from 'node:zlib';

const KNOWN_TAGS = [
  'cmap', 'head', 'hhea', 'hmtx', 'maxp', 'name', 'OS/2', 'post', 'cvt ', 'fpgm', 'glyf', 'loca',
  'prep', 'CFF ', 'VORG', 'EBDT', 'EBLC', 'gasp', 'hdmx', 'kern', 'LTSH', 'PCLT', 'VDMX', 'vhea',
  'vmtx', 'BASE', 'GDEF', 'GPOS', 'GSUB', 'EBSC', 'JSTF', 'MATH', 'CBDT', 'CBLC', 'COLR', 'CPAL',
  'SVG ', 'sbix', 'acnt', 'avar', 'bdat', 'bloc', 'bsln', 'cvar', 'fdsc', 'feat', 'fmtx', 'fvar',
  'gvar', 'hsty', 'just', 'lcar', 'mort', 'morx', 'opbd', 'prop', 'trak', 'Zapf', 'Silf', 'Glat',
  'Gloc', 'Feat', 'Sill',
];

const uintBase128 = (buf, at) => {
  let value = 0;
  for (let i = 0; i < 5; i++) {
    const byte = buf[at + i];
    if (i === 0 && byte === 0x80) throw new Error('UIntBase128 with a leading zero');
    if (value & 0xfe000000) throw new Error('UIntBase128 overflow');
    value = (value << 7) | (byte & 0x7f);
    if ((byte & 0x80) === 0) return [value, at + i + 1];
  }
  throw new Error('UIntBase128 longer than five bytes');
};

/** Returns each table's bytes and directory entry, keyed by tag. */
export const readTables = (buf) => {
  if (buf.toString('latin1', 0, 4) !== 'wOF2') throw new Error('Not a woff2 file');
  const numTables = buf.readUInt16BE(12);
  const compressedSize = buf.readUInt32BE(20);
  let at = 48;
  const entries = [];
  for (let i = 0; i < numTables; i++) {
    const flags = buf.readUInt8(at);
    const tagIndex = flags & 0x3f;
    let pos = at + 1;
    const tag = tagIndex === 0x3f ? buf.toString('latin1', pos, pos + 4) : KNOWN_TAGS[tagIndex];
    if (tagIndex === 0x3f) pos += 4;
    const transformVersion = (flags & 0xc0) >> 6;
    let origLength;
    [origLength, pos] = uintBase128(buf, pos);
    let transformLength = origLength;
    const nullVersion = tag === 'glyf' || tag === 'loca' ? 3 : 0;
    if (transformVersion !== nullVersion) {
      [transformLength, pos] = uintBase128(buf, pos);
    }
    entries.push({ tag, transformVersion, origLength, transformLength });
    at = pos;
  }
  const font = brotliDecompressSync(buf.subarray(at, at + compressedSize));
  const tables = {};
  let offset = 0;
  for (const entry of entries) {
    const transformed = entry.transformVersion !== (entry.tag === 'glyf' || entry.tag === 'loca' ? 3 : 0);
    const length = transformed ? entry.transformLength : entry.origLength;
    tables[entry.tag] = { bytes: font.subarray(offset, offset + length), transformed };
    offset += length;
  }
  if (offset !== font.length) throw new Error('Table lengths disagree with the decompressed stream');
  return tables;
};

/** Maps every encoded codepoint to its glyph index through the unicode cmap subtable. */
const cmapGlyphs = (cmap) => {
  const bytes = cmap.bytes;
  const count = bytes.readUInt16BE(2);
  for (let i = 0; i < count; i++) {
    const at = 4 + i * 8;
    const platform = bytes.readUInt16BE(at);
    const encoding = bytes.readUInt16BE(at + 2);
    const offset = bytes.readUInt32BE(at + 4);
    const format = bytes.readUInt16BE(offset);
    if ((platform === 3 && [1, 10].includes(encoding)) || (platform === 0 && [4, 5, 6].includes(encoding))) {
      if (format === 4) return glyphsFormat4(bytes, offset);
      if (format === 12) return glyphsFormat12(bytes, offset);
    }
  }
  throw new Error('No unicode cmap subtable');
};

const glyphsFormat4 = (bytes, offset) => {
  const glyphs = new Map();
  const segCount = bytes.readUInt16BE(offset + 6) / 2;
  const endAt = offset + 14;
  const startAt = endAt + segCount * 2 + 2;
  const deltaAt = startAt + segCount * 2;
  const rangeAt = deltaAt + segCount * 2;
  for (let segment = 0; segment < segCount; segment++) {
    const end = bytes.readUInt16BE(endAt + segment * 2);
    const start = bytes.readUInt16BE(startAt + segment * 2);
    const delta = bytes.readInt16BE(deltaAt + segment * 2);
    const rangeOffset = bytes.readUInt16BE(rangeAt + segment * 2);
    for (let code = start; code <= end; code++) {
      if (code === 0xffff) continue;
      let glyph;
      if (rangeOffset === 0) {
        glyph = (code + delta) & 0xffff;
      } else {
        const indexAt = rangeAt + segment * 2 + rangeOffset + (code - start) * 2;
        glyph = bytes.readUInt16BE(indexAt);
        if (glyph !== 0) glyph = (glyph + delta) & 0xffff;
      }
      if (glyph !== 0) glyphs.set(code, glyph);
    }
  }
  return glyphs;
};

const glyphsFormat12 = (bytes, offset) => {
  const glyphs = new Map();
  const groups = bytes.readUInt32BE(offset + 12);
  for (let group = 0; group < groups; group++) {
    const at = offset + 16 + group * 12;
    const start = bytes.readUInt32BE(at);
    const end = bytes.readUInt32BE(at + 4);
    const first = bytes.readUInt32BE(at + 8);
    for (let code = start; code <= end; code++) glyphs.set(code, first + code - start);
  }
  return glyphs;
};

/** Advance width per glyph, in font units, from the null or transformed hmtx layout. */
const advances = (hmtx, numberOfHMetrics) => {
  const bytes = hmtx.bytes;
  const perGlyph = [];
  if (hmtx.transformed) {
    // The transform drops the left-side-bearing arrays; the advances follow the flags byte.
    for (let metric = 0; metric < numberOfHMetrics; metric++) {
      perGlyph.push(bytes.readUInt16BE(1 + metric * 2));
    }
  } else {
    for (let metric = 0; metric < numberOfHMetrics; metric++) {
      perGlyph.push(bytes.readUInt16BE(metric * 4));
    }
  }
  if (perGlyph.length === 0) throw new Error('An empty hmtx table');
  const last = perGlyph[perGlyph.length - 1];
  return (glyph) => (glyph < numberOfHMetrics ? perGlyph[glyph] : last);
};

const f2dot14 = (bytes, at) => bytes.readInt16BE(at) / 16384;

/** fvar's axes: each axis tag with its minimum, default and maximum. */
const fvarAxes = (fvar) => {
  const bytes = fvar.bytes;
  const axisCount = bytes.readUInt16BE(8);
  const at = bytes.readUInt16BE(4);
  const axes = {};
  for (let i = 0; i < axisCount; i++) {
    const record = at + i * 20;
    const fixed = (from) => bytes.readInt16BE(record + from) + bytes.readUInt16BE(record + from + 2) / 65536;
    axes[bytes.toString('latin1', record, record + 4)] = { min: fixed(4), default: fixed(8), max: fixed(12) };
  }
  return axes;
};

/** Normalized axis position per the OpenType variation spec: the default maps to zero. */
const normalized = (axes, tag, value) => {
  const axis = axes[tag];
  if (value === axis.default) return 0;
  return value < axis.default
    ? (value - axis.default) / (axis.default - axis.min)
    : (value - axis.default) / (axis.max - axis.default);
};

/** The ItemVariationStore: regions plus delta-set rows, per the OpenType variation spec. */
const variationStore = (bytes, at) => {
  const regionListOffset = bytes.readUInt32BE(at + 2);
  const dataCount = bytes.readUInt16BE(at + 6);
  const axisCount = bytes.readUInt16BE(at + regionListOffset);
  const regionCount = bytes.readUInt16BE(at + regionListOffset + 2);
  const regions = [];
  for (let region = 0; region < regionCount; region++) {
    let record = at + regionListOffset + 4 + region * axisCount * 6;
    const axes = [];
    for (let axis = 0; axis < axisCount; axis++) {
      axes.push({ start: f2dot14(bytes, record), peak: f2dot14(bytes, record + 2), end: f2dot14(bytes, record + 4) });
      record += 6;
    }
    regions.push(axes);
  }
  const datas = [];
  for (let item = 0; item < dataCount; item++) {
    const dataAt = at + bytes.readUInt32BE(at + 8 + item * 4);
    const itemCount = bytes.readUInt16BE(dataAt);
    const wordDeltaCount = bytes.readUInt16BE(dataAt + 2);
    const longWords = (wordDeltaCount & 0x8000) !== 0;
    const wordCount = wordDeltaCount & 0x7fff;
    const regionIndexCount = bytes.readUInt16BE(dataAt + 4);
    const regionIndexes = [];
    for (let index = 0; index < regionIndexCount; index++) {
      regionIndexes.push(bytes.readUInt16BE(dataAt + 6 + index * 2));
    }
    const longSize = longWords ? 4 : 2;
    const shortSize = longWords ? 2 : 1;
    let rowAt = dataAt + 6 + regionIndexCount * 2;
    const rows = [];
    for (let row = 0; row < itemCount; row++) {
      const deltas = [];
      for (let index = 0; index < regionIndexCount; index++) {
        deltas.push(index < wordCount
          ? (longWords ? bytes.readInt32BE(rowAt + index * 4) : bytes.readInt16BE(rowAt + index * 2))
          : bytes[`readInt${shortSize * 8}`](rowAt + wordCount * longSize + (index - wordCount) * shortSize));
      }
      rows.push(deltas);
      rowAt += wordCount * longSize + (regionIndexCount - wordCount) * shortSize;
    }
    datas.push({ regionIndexes, rows });
  }
  return { regions, datas };
};

/** A DeltaSetIndexMap, or the identity map when the table carries none. */
const indexMap = (bytes, at) => {
  if (at === 0) return (glyph) => [0, glyph];
  const format = bytes.readUInt8(at);
  const entryFormat = bytes.readUInt8(at + 1);
  const innerBits = (entryFormat & 0x0f) + 1;
  const entrySize = ((entryFormat & 0x30) >> 4) + 1;
  const countAt = at + 2;
  const entryCount = format === 0 ? bytes.readUInt16BE(countAt) : bytes.readUInt32BE(countAt);
  const entriesAt = countAt + (format === 0 ? 2 : 4);
  return (glyph) => {
    if (glyph >= entryCount) glyph = entryCount - 1;
    let packed = 0;
    for (let byte = 0; byte < entrySize; byte++) {
      packed = (packed << 8) | bytes.readUInt8(entriesAt + glyph * entrySize + byte);
    }
    const innerMask = (1 << innerBits) - 1;
    return [packed >>> innerBits, packed & innerMask];
  };
};

/** Per-glyph advance deltas of the HVAR table at one set of normalized axis positions.
 *  The positions arrive in fvar axis order, matching the store's region layout. */
const hvarDeltas = (hvar, positions) => {
  const store = variationStore(hvar.bytes, hvar.bytes.readUInt32BE(4));
  const map = indexMap(hvar.bytes, hvar.bytes.readUInt32BE(8));
  return (glyph) => {
    const [outer, inner] = map(glyph);
    const data = store.datas[outer];
    if (data === undefined || inner >= data.rows.length) return 0;
    let delta = 0;
    data.rows[inner].forEach((value, index) => {
      const region = store.regions[data.regionIndexes[index]];
      if (region === undefined) return;
      let scalar = 1;
      for (let axis = 0; axis < positions.length; axis++) {
        const { start, peak, end } = region[axis] ?? { start: 0, peak: 0, end: 0 };
        if (start > peak || peak > end) { scalar = 0; break; }
        if (peak === 0) continue;
        const position = positions[axis];
        if (position < start || position > end) { scalar = 0; break; }
        if (position === peak) continue;
        if (position < peak) scalar *= (position - start) / (peak - start);
        else scalar *= (end - position) / (end - peak);
      }
      delta += scalar * value;
    });
    return delta;
  };
};

/** One face's advances per codepoint, in font units, resolved at each requested weight. */
export const faceMetrics = (file, weights) => {
  const tables = readTables(readFileSync(file));
  const upem = tables.head.bytes.readUInt16BE(18);
  const numberOfHMetrics = tables.hhea.bytes.readUInt16BE(34);
  const glyphFor = cmapGlyphs(tables.cmap);
  const advanceFor = advances(tables.hmtx, numberOfHMetrics);
  const axes = fvarAxes(tables.fvar);
  const axisOrder = Object.keys(axes);
  const output = { unitsPerEm: upem, weights: {} };
  for (const [weight, axisValues] of Object.entries(weights)) {
    const positions = axisOrder.map((tag) => normalized(axes, tag, axisValues[tag] ?? axes[tag].default));
    const deltaFor = tables.HVAR ? hvarDeltas(tables.HVAR, positions) : () => 0;
    const widths = {};
    for (const [code, glyph] of glyphFor) {
      widths[code] = advanceFor(glyph) + deltaFor(glyph);
    }
    output.weights[weight] = widths;
  }
  return output;
};

const FACES = {
  ui: 'ui/site/node_modules/@fontsource-variable/geist/files/geist-latin-wght-normal.woff2',
  mono: 'ui/site/node_modules/@fontsource-variable/geist-mono/files/geist-mono-latin-wght-normal.woff2',
};
const WEIGHTS = { 400: { wght: 400 }, 600: { wght: 600 }, 700: { wght: 700 } };

/** Both faces' metrics as the committed JSON holds them. */
export const siteMetrics = (root) => {
  const output = {};
  for (const [name, path] of Object.entries(FACES)) {
    output[name] = faceMetrics(`${root}/${path}`, WEIGHTS);
  }
  return output;
};

if (import.meta.url === `file://${process.argv[1]}`) {
  const root = process.argv[2] ?? new URL('../../..', import.meta.url).pathname.replace(/\/$/, '');
  const metrics = siteMetrics(root);
  writeFileSync(new URL('./font-metrics.json', import.meta.url), JSON.stringify(metrics) + '\n');
  for (const [name, face] of Object.entries(metrics)) {
    console.log(`${name}: unitsPerEm ${face.unitsPerEm}, weights ${Object.keys(face.weights).join(', ')}, ${Object.keys(face.weights[400]).length} codepoints`);
  }
}
