// Writes a read-only UDF 2.50 image of a directory tree, laid out as on a BD-ROM:
// one physical partition whose file entries and directories sit in a metadata
// partition, with a duplicate metadata copy. Structures follow ECMA-167 3rd edition
// and OSTA UDF 2.50; every descriptor carries its tag checksum and CRC.
const fs = require('node:fs');
const path = require('node:path');

const BLOCK = 2048;
const UDF_REVISION = 0x0250;
const ANCHOR = 256;
const MAIN_VDS = 32;
const RESERVE_VDS = 48;
const VDS_BLOCKS = 16;
const INTEGRITY = 64;
const PARTITION_START = 272;
// Metadata extents start and grow in units of 32 blocks, one BD ECC cluster.
const METADATA_UNIT = 32;
const MAX_EXTENT = 0x3fffffff & ~(BLOCK - 1);
const PHYSICAL_MAP = 0;
const METADATA_MAP = 1;
const TAG = { PVD: 1, AVDP: 2, IUVD: 4, PD: 5, LVD: 6, USD: 7, TD: 8, LVID: 9, FSD: 256, FID: 257, EFE: 266 };
const FILE_TYPE = { DIRECTORY: 4, FILE: 5, METADATA: 250, METADATA_MIRROR: 251 };
const AD = { SHORT: 0, LONG: 1 };
const READ = 0x1084;
const READ_EXECUTE = 0x14a5;

const CRC_TABLE = Array.from({ length: 256 }, (_, byte) => {
  let crc = byte << 8;
  for (let bit = 0; bit < 8; bit++) crc = crc & 0x8000 ? (crc << 1) ^ 0x1021 : crc << 1;
  return crc & 0xffff;
});

function crc16(buffer) {
  let crc = 0;
  for (const byte of buffer) crc = ((crc << 8) ^ CRC_TABLE[((crc >> 8) ^ byte) & 0xff]) & 0xffff;
  return crc;
}

function tag(buffer, identifier, location) {
  buffer.writeUInt16LE(identifier, 0);
  buffer.writeUInt16LE(3, 2);
  buffer.writeUInt16LE(crc16(buffer.subarray(16)), 8);
  buffer.writeUInt16LE(buffer.length - 16, 10);
  buffer.writeUInt32LE(location, 12);
  let checksum = 0;
  for (let index = 0; index < 16; index++) if (index !== 4) checksum += buffer[index];
  buffer[4] = checksum & 0xff;
  return buffer;
}

function dstring(buffer, offset, length, text) {
  const bytes = Buffer.from(text, 'latin1');
  if (bytes.length > length - 2) throw new Error(`UDF string too long: ${text}`);
  if (!bytes.length) return;
  buffer[offset] = 8;
  bytes.copy(buffer, offset + 1);
  buffer[offset + length - 1] = bytes.length + 1;
}

function charspec(buffer, offset) {
  buffer.write('OSTA Compressed Unicode', offset + 1, 'latin1');
}

function regid(buffer, offset, identifier, suffix = []) {
  buffer.write(identifier, offset + 1, 'latin1');
  Buffer.from(suffix).copy(buffer, offset + 24);
}

const udfSuffix = [UDF_REVISION & 0xff, UDF_REVISION >> 8, 4, 5];
const domain = (buffer, offset) => regid(buffer, offset, '*OSTA UDF Compliant', [UDF_REVISION & 0xff, UDF_REVISION >> 8]);
const implementation = (buffer, offset) => regid(buffer, offset, '*Baander fixture', [4, 5]);

function timestamp(buffer, offset, date) {
  buffer.writeUInt16LE(0x1000, offset);
  buffer.writeInt16LE(date.getUTCFullYear(), offset + 2);
  buffer.set([date.getUTCMonth() + 1, date.getUTCDate(), date.getUTCHours(), date.getUTCMinutes(), date.getUTCSeconds()], offset + 4);
}

function longAd(buffer, offset, length, block, partition, uniqueId = 0) {
  buffer.writeUInt32LE(length, offset);
  buffer.writeUInt32LE(block, offset + 4);
  buffer.writeUInt16LE(partition, offset + 8);
  buffer.writeUInt32LE(uniqueId, offset + 12);
}

function extents(length, block) {
  const result = [];
  for (let done = 0; done < length; done += MAX_EXTENT) {
    result.push({ length: Math.min(MAX_EXTENT, length - done), block: block + done / BLOCK });
  }
  return result;
}

const blocksOf = (bytes) => Math.ceil(bytes / BLOCK);
const alignUnit = (blocks) => Math.ceil(blocks / METADATA_UNIT) * METADATA_UNIT;

function scan(directory, name = '') {
  const node = { name, directory: true, children: [] };
  for (const entry of fs.readdirSync(directory, { withFileTypes: true }).sort((a, b) => (a.name < b.name ? -1 : 1))) {
    const source = path.join(directory, entry.name);
    if (entry.isDirectory()) node.children.push(scan(source, entry.name));
    else if (entry.isFile()) node.children.push({ name: entry.name, directory: false, source, size: fs.statSync(source).size });
    else throw new Error(`Only regular files and directories can be imaged: ${source}`);
  }
  return node;
}

function walk(node, visit, parent = node) {
  visit(node, parent);
  if (node.directory) node.children.forEach((child) => walk(child, visit, node));
}

function fileIdentifier(characteristics, name, icbBlock, uniqueId) {
  const identifier = name ? Buffer.concat([Buffer.from([8]), Buffer.from(name, 'latin1')]) : Buffer.alloc(0);
  const buffer = Buffer.alloc((38 + identifier.length + 3) & ~3);
  buffer.writeUInt16LE(1, 16);
  buffer[18] = characteristics;
  buffer[19] = identifier.length;
  longAd(buffer, 20, BLOCK, icbBlock, METADATA_MAP, uniqueId);
  identifier.copy(buffer, 38);
  return buffer;
}

function extendedFileEntry({ fileType, location, size, ads, adType, uniqueId, links, permissions, date }) {
  const adSize = adType === AD.SHORT ? 8 : 16;
  const buffer = Buffer.alloc(216 + ads.length * adSize);
  buffer.writeUInt16LE(4, 16 + 4);
  buffer.writeUInt16LE(1, 16 + 8);
  buffer[16 + 11] = fileType;
  buffer.writeUInt16LE(adType, 16 + 18);
  buffer.writeUInt32LE(0xffffffff, 36);
  buffer.writeUInt32LE(0xffffffff, 40);
  buffer.writeUInt32LE(permissions, 44);
  buffer.writeUInt16LE(links, 48);
  buffer.writeBigUInt64LE(BigInt(size), 56);
  buffer.writeBigUInt64LE(BigInt(size), 64);
  buffer.writeBigUInt64LE(BigInt(ads.reduce((sum, ad) => sum + blocksOf(ad.length), 0)), 72);
  for (const offset of [80, 92, 104, 116]) timestamp(buffer, offset, date);
  buffer.writeUInt32LE(1, 128);
  implementation(buffer, 168);
  buffer.writeBigUInt64LE(BigInt(uniqueId), 200);
  buffer.writeUInt32LE(ads.length * adSize, 212);
  ads.forEach((ad, index) => {
    const offset = 216 + index * adSize;
    if (adType === AD.SHORT) {
      buffer.writeUInt32LE(ad.length, offset);
      buffer.writeUInt32LE(ad.block, offset + 4);
    } else {
      longAd(buffer, offset, ad.length, ad.block, ad.partition);
    }
  });
  return tag(buffer, TAG.EFE, location);
}

function volumeDescriptors(label, volumeSet, partitionBlocks, metadata, date) {
  const pvd = Buffer.alloc(512);
  pvd.writeUInt32LE(1, 16);
  dstring(pvd, 24, 32, label);
  pvd.writeUInt16LE(1, 56);
  pvd.writeUInt16LE(1, 58);
  pvd.writeUInt16LE(2, 60);
  pvd.writeUInt16LE(2, 62);
  pvd.writeUInt32LE(1, 64);
  pvd.writeUInt32LE(1, 68);
  dstring(pvd, 72, 128, volumeSet);
  charspec(pvd, 200);
  charspec(pvd, 264);
  timestamp(pvd, 376, date);
  implementation(pvd, 388);

  const iuvd = Buffer.alloc(512);
  iuvd.writeUInt32LE(2, 16);
  regid(iuvd, 20, '*UDF LV Info', udfSuffix);
  charspec(iuvd, 52);
  dstring(iuvd, 116, 128, label);
  implementation(iuvd, 352);

  const pd = Buffer.alloc(512);
  pd.writeUInt32LE(3, 16);
  pd.writeUInt16LE(1, 20);
  regid(pd, 24, '+NSR03');
  pd.writeUInt32LE(1, 184);
  pd.writeUInt32LE(PARTITION_START, 188);
  pd.writeUInt32LE(partitionBlocks, 192);
  implementation(pd, 196);

  const lvd = Buffer.alloc(440 + 6 + 64);
  lvd.writeUInt32LE(4, 16);
  charspec(lvd, 20);
  dstring(lvd, 84, 128, label);
  lvd.writeUInt32LE(BLOCK, 212);
  domain(lvd, 216);
  longAd(lvd, 248, BLOCK, 0, METADATA_MAP);
  lvd.writeUInt32LE(6 + 64, 264);
  lvd.writeUInt32LE(2, 268);
  implementation(lvd, 272);
  lvd.writeUInt32LE(2 * BLOCK, 432);
  lvd.writeUInt32LE(INTEGRITY, 436);
  lvd.set([1, 6, 1, 0, 0, 0], 440);
  const map = 446;
  lvd.set([2, 64], map);
  regid(lvd, map + 4, '*UDF Metadata Partition', udfSuffix);
  lvd.writeUInt16LE(1, map + 36);
  lvd.writeUInt16LE(0, map + 38);
  lvd.writeUInt32LE(metadata.file, map + 40);
  lvd.writeUInt32LE(metadata.mirror, map + 44);
  lvd.writeUInt32LE(0xffffffff, map + 48);
  lvd.writeUInt32LE(METADATA_UNIT, map + 52);
  lvd.writeUInt16LE(METADATA_UNIT, map + 56);
  lvd[map + 58] = 1;

  const usd = Buffer.alloc(24);
  usd.writeUInt32LE(5, 16);

  return [[pvd, TAG.PVD], [iuvd, TAG.IUVD], [pd, TAG.PD], [lvd, TAG.LVD], [usd, TAG.USD], [Buffer.alloc(512), TAG.TD]];
}

function integrity(partitionBlocks, files, directories, nextUniqueId, date) {
  const lvid = Buffer.alloc(80 + 16 + 46);
  timestamp(lvid, 16, date);
  lvid.writeUInt32LE(1, 28);
  lvid.writeBigUInt64LE(BigInt(nextUniqueId), 40);
  lvid.writeUInt32LE(2, 72);
  lvid.writeUInt32LE(46, 76);
  lvid.writeUInt32LE(0, 80);
  lvid.writeUInt32LE(0xffffffff, 84);
  lvid.writeUInt32LE(partitionBlocks, 88);
  lvid.writeUInt32LE(0xffffffff, 92);
  implementation(lvid, 96);
  lvid.writeUInt32LE(files, 128);
  lvid.writeUInt32LE(directories, 132);
  for (const offset of [136, 138, 140]) lvid.writeUInt16LE(UDF_REVISION, offset);
  return lvid;
}

function anchor(location) {
  const avdp = Buffer.alloc(512);
  avdp.writeUInt32LE(VDS_BLOCKS * BLOCK, 16);
  avdp.writeUInt32LE(MAIN_VDS, 20);
  avdp.writeUInt32LE(VDS_BLOCKS * BLOCK, 24);
  avdp.writeUInt32LE(RESERVE_VDS, 28);
  return tag(avdp, TAG.AVDP, location);
}

/**
 * Writes the tree under `source` to `output` as a UDF 2.50 image named `label`.
 * `date` stamps every recorded time, so a fixed date gives a reproducible image.
 */
function writeUdf250(source, output, { label, date = new Date() }) {
  const root = scan(source);
  let uniqueId = 16;
  let files = 0;
  let directories = 0;
  // Metadata partition blocks: 0 file set descriptor, 1 terminator, then each
  // node's file entry followed by each directory's identifiers.
  let metadataBlocks = 2;
  walk(root, (node) => {
    node.entry = metadataBlocks++;
    node.uniqueId = node === root ? 0 : uniqueId++;
    if (node.directory) directories++;
    else files++;
  });
  walk(root, (node, parent) => {
    if (!node.directory) return;
    const identifiers = [fileIdentifier(0x0a, '', parent.entry, parent.uniqueId)];
    for (const child of node.children) identifiers.push(fileIdentifier(child.directory ? 0x02 : 0x00, child.name, child.entry, child.uniqueId));
    node.identifiers = identifiers;
    node.size = identifiers.reduce((sum, identifier) => sum + identifier.length, 0);
    node.data = metadataBlocks;
    metadataBlocks += blocksOf(node.size);
  });

  const metadataLength = alignUnit(metadataBlocks);
  const metadata = { file: 0, mirror: 1, data: METADATA_UNIT, copy: METADATA_UNIT + metadataLength };
  let next = metadata.copy + metadataLength;
  walk(root, (node) => {
    if (node.directory || !node.size) return;
    node.data = next;
    next += blocksOf(node.size);
  });
  const partitionBlocks = next;
  const totalBlocks = PARTITION_START + partitionBlocks + 1;

  const descriptor = (buffer) => Buffer.concat([buffer, Buffer.alloc(BLOCK - buffer.length)]);
  const content = Buffer.alloc(metadataLength * BLOCK);
  const place = (block, buffer) => buffer.copy(content, block * BLOCK);

  const fsd = Buffer.alloc(512);
  timestamp(fsd, 16, date);
  fsd.writeUInt16LE(3, 28);
  fsd.writeUInt16LE(3, 30);
  fsd.writeUInt32LE(1, 32);
  fsd.writeUInt32LE(1, 36);
  charspec(fsd, 48);
  dstring(fsd, 112, 128, label);
  charspec(fsd, 240);
  dstring(fsd, 304, 32, label);
  longAd(fsd, 400, BLOCK, root.entry, METADATA_MAP);
  domain(fsd, 416);
  place(0, tag(fsd, TAG.FSD, 0));
  place(1, tag(Buffer.alloc(512), TAG.TD, 1));

  walk(root, (node) => {
    if (node.directory) {
      let offset = 0;
      for (const identifier of node.identifiers) {
        tag(identifier, TAG.FID, node.data + Math.floor(offset / BLOCK)).copy(content, node.data * BLOCK + offset);
        offset += identifier.length;
      }
    }
    const subdirectories = node.directory ? node.children.filter((child) => child.directory).length : 0;
    const ads = node.directory
      ? [{ length: node.size, block: node.data, partition: METADATA_MAP }]
      : extents(node.size, node.data ?? 0).map((extent) => ({ ...extent, partition: PHYSICAL_MAP }));
    place(node.entry, extendedFileEntry({
      fileType: node.directory ? FILE_TYPE.DIRECTORY : FILE_TYPE.FILE,
      location: node.entry,
      size: node.size,
      ads: node.size ? ads : [],
      adType: AD.LONG,
      uniqueId: node.uniqueId,
      links: 1 + subdirectories,
      permissions: node.directory ? READ_EXECUTE : READ,
      date,
    }));
  });

  const metadataEntry = (fileType, location, block) => extendedFileEntry({
    fileType, location, size: metadataLength * BLOCK, ads: [{ length: metadataLength * BLOCK, block }],
    adType: AD.SHORT, uniqueId: 0, links: 1, permissions: READ, date,
  });

  const volumeSet = `${crc16(Buffer.from(label + date.toISOString())).toString(16).padStart(4, '0')}${Math.floor(date.getTime() / 1000).toString(16).padStart(12, '0')}${label}`.slice(0, 126);
  const out = fs.openSync(output, 'wx');
  try {
    const write = (block, buffer) => fs.writeSync(out, buffer, 0, buffer.length, block * BLOCK);
    ['BEA01', 'NSR03', 'TEA01'].forEach((identifier, index) => {
      const structure = Buffer.alloc(BLOCK);
      structure.write(identifier, 1, 'latin1');
      structure[6] = 1;
      write(16 + index, structure);
    });
    for (const start of [MAIN_VDS, RESERVE_VDS]) {
      volumeDescriptors(label, volumeSet, partitionBlocks, metadata, date)
        .forEach(([buffer, identifier], index) => write(start + index, descriptor(tag(buffer, identifier, start + index))));
    }
    write(INTEGRITY, descriptor(tag(integrity(partitionBlocks, files, directories, uniqueId, date), TAG.LVID, INTEGRITY)));
    write(INTEGRITY + 1, descriptor(tag(Buffer.alloc(512), TAG.TD, INTEGRITY + 1)));
    write(ANCHOR, descriptor(anchor(ANCHOR)));
    write(PARTITION_START + metadata.file, descriptor(metadataEntry(FILE_TYPE.METADATA, metadata.file, metadata.data)));
    write(PARTITION_START + metadata.mirror, descriptor(metadataEntry(FILE_TYPE.METADATA_MIRROR, metadata.mirror, metadata.copy)));
    write(PARTITION_START + metadata.data, content);
    write(PARTITION_START + metadata.copy, content);
    const chunk = Buffer.alloc(8 * 1024 * 1024);
    walk(root, (node) => {
      if (node.directory || !node.size) return;
      const input = fs.openSync(node.source, 'r');
      try {
        for (let done = 0; done < node.size;) {
          const read = fs.readSync(input, chunk, 0, Math.min(chunk.length, node.size - done), done);
          if (read <= 0) throw new Error(`Short read: ${node.source}`);
          fs.writeSync(out, chunk, 0, read, (PARTITION_START + node.data) * BLOCK + done);
          done += read;
        }
      } finally {
        fs.closeSync(input);
      }
    });
    write(totalBlocks - 1, descriptor(anchor(totalBlocks - 1)));
  } finally {
    fs.closeSync(out);
  }
  return { blocks: totalBlocks, files, directories };
}

module.exports = { writeUdf250, crc16 };
