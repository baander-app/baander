---
title: decodingInfo reports AV1 HDR only for the full codec string
date: 2026-12-17
category: best-practices
module: Desktop download capability probe (navigator.mediaCapabilities.decodingInfo)
problem_type: best_practice
component: frontend
severity: medium
applies_when:
  - Asking Chromium or Electron whether a device decodes AV1 with a PQ or HLG transfer function
  - Building the download capability probe that filters codec and HDR choices by device
  - Reading an unsupported answer for AV1 HDR on a device whose GPU decodes AV1
tags: [media-capabilities, decodinginfo, av1, hdr, pq, hlg, codec-string, electron, capability-probe]
---

# decodingInfo reports AV1 HDR only for the full codec string

## Context

The desktop app's download capability probe, planned with offline downloads, asks `navigator.mediaCapabilities.decodingInfo` which codecs and HDR transfer functions the device decodes. The server offers download choices from that answer. On the build host, the short AV1 string `av01.0.08M.10` combined with `transferFunction: 'pq'` or `'hlg'` came back unsupported. The same host played a 10-bit PQ AV1 file on its GPU. A probe built that way would hide AV1 HDR from a device that plays it.

The short string leaves out the colour fields. The measurements below point to a consistency check: Chromium reads the omitted fields as BT.709 (primaries 1, transfer 1, matrix 1, the defaults of the AV1 codecs parameter string) and refuses a `transferFunction` that contradicts the string. A full string whose transfer is PQ, asked for HLG, is refused, and so is the reverse. This is inferred from those answers; Chromium's source and the AV1 ISOBMFF binding were not read for this record.

## Guidance

For AV1 with an HDR transfer function, send the full codec string with colour fields that match the request:

| Request | Codec string |
|---|---|
| 10-bit, PQ | `av01.0.08M.10.0.110.09.16.09.0` |
| 10-bit, HLG | `av01.0.08M.10.0.110.09.18.09.0` |
| SDR | `av01.0.08M.10` (the BT.709 defaults are right) |

The fields after the bit depth are monochrome (0), chroma subsampling (110, 4:2:0), primaries (09, BT.2020), transfer (16 PQ, 18 HLG), matrix (09, BT.2020 non-constant) and full range (0). Raise the level for larger frames: `av01.0.12M.10.0.110.09.16.09.0` at 3840x2160.

HEVC does not need this. `hvc1.2.4.L120.B0` reports PQ and HLG as supported without colour fields in the string.

When the probe exists, a unit test that asserts each AV1 HDR configuration carries the transfer code of its own `transferFunction` keeps this rule. A comment in the probe does not.

## Why This Matters

The probe's answer decides which choices the download dialog offers. With the short string, every device answers that it cannot decode AV1 HDR, whatever its hardware, and AV1 HDR downloads disappear without an error. Nothing fails: the answer is a plain `supported: false`.

## When to Apply

- Any `decodingInfo` query for AV1 with `transferFunction` set. `canPlayType` takes no transfer function and answers `probably` for the short string.
- Reading a probe result where AV1 HDR is unsupported but AV1 SDR at the same bit depth is supported.

## Examples

Measured on 2026-12-17 in Electron 45.4.1 (Chrome 156.0.8078.100) on Linux, in a Wayland session, on an AMD Radeon RX 9070 XT, with the desktop app's start flags (`setCliFlags`) and hardware acceleration on. Each query used `type: 'file'`, 1920x1080, 24 fps and 8,000,000 b/s. PQ queries carried `colorGamut: 'rec2020'` and `hdrMetadataType: 'smpteSt2086'` unless noted. `smooth` equalled `supported` in every row.

| Codec string | Transfer function | supported | powerEfficient |
|---|---|---|---|
| `av01.0.08M.10` | none | true | true |
| `av01.0.08M.10` | `srgb` | true | true |
| `av01.0.08M.10` | `pq` | false | false |
| `av01.0.08M.10` | `pq`, no `hdrMetadataType` | false | false |
| `av01.0.08M.10` | `hlg` | false | false |
| `av01.0.08M.10.0.110.09.16.09.0` | `pq` | true | true |
| `av01.0.08M.10.0.110.09.16.09.0` | `pq`, no `hdrMetadataType` | true | true |
| `av01.0.08M.10.0.110.09.18.09.0` | `hlg` | true | true |
| `av01.0.08M.10.0.110.09.16.09.0` | `hlg` | false | false |
| `av01.0.08M.10.0.110.09.18.09.0` | `pq` | false | false |
| `av01.0.12M.10.0.110.09.16.09.0`, 3840x2160 | `pq` | true | true |
| `hvc1.2.4.L120.B0` | `pq`, with or without `hdrMetadataType` | true | true |
| `hvc1.2.4.L120.B0` | `hlg` | true | true |

A 10-bit PQ AV1 file (libsvtav1, BT.2020 primaries) played through the same app setup from the `baander-media:` scheme. `chrome://media-internals` named `VaapiVideoDecoder` with `kIsPlatformVideoDecoder` true and transfer `SMPTEST2084`. With hardware acceleration turned off, the short string with `pq` stayed unsupported, and the full PQ string stayed supported with `powerEfficient` false. The string rule therefore holds for the software decoder too.

```ts
const av1Hdr = (transferFunction: 'pq' | 'hlg'): MediaDecodingConfiguration => ({
  type: 'file',
  video: {
    contentType: `video/mp4; codecs="av01.0.08M.10.0.110.09.${transferFunction === 'pq' ? '16' : '18'}.09.0"`,
    width: 1920,
    height: 1080,
    bitrate: 8_000_000,
    framerate: 24,
    transferFunction,
    colorGamut: 'rec2020',
  },
});
```
