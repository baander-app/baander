#!/usr/bin/env python3
"""Writes the known-answer pair for the Dolby Vision profile 5 test.

    profile5-picture.py <rpu.json> <width> <height> <frames> <reference.yuv> <ipt.yuv>

<rpu.json> is `dovi_tool info --frame 0` of the generated RPU. The original picture is
a set of smooth PQ BT.2020 gradients. reference.yuv holds it as limited-range BT.2020
non-constant-luminance YCbCr; ipt.yuv holds the same picture converted to IPT-PQ-c2
with the matrices the RPU declares, as full-range code values that its identity
reshaping leaves unchanged. Both are 10-bit 4:2:0 (yuv420p10le), one picture repeated
for every frame.

The conversion inverts libplacebo's Dolby Vision decode: x = code / 2^bl_bit_depth,
L'M'S' = ycc_to_rgb * (x - ycc_to_rgb_offset), LMS = PQ EOTF(L'M'S'),
RGB = HPE LMS-to-BT.2020 * rgb_to_lms * LMS. A decoder that reshapes correctly
therefore gives back the reference picture.
"""
import json
import struct
import sys

M1 = 2610 / 16384
M2 = 2523 / 4096 * 128
C1 = 3424 / 4096
C2 = 2413 / 4096 * 32
C3 = 2392 / 4096 * 32

# libplacebo's fixed HPE LMS to BT.2020 RGB matrix for Dolby Vision.
LMS_TO_BT2020 = [
    [3.06441879, -2.16597676, 0.10155818],
    [-0.65612108, 1.78554118, -0.12943749],
    [0.01736321, -0.04725154, 1.03004253],
]


def pq_eotf(signal):
    p = max(signal, 0.0) ** (1 / M2)
    return (max(p - C1, 0.0) / (C2 - C3 * p)) ** (1 / M1)


def pq_inverse_eotf(linear):
    y = max(linear, 0.0) ** M1
    return ((C1 + C2 * y) / (1 + C3 * y)) ** M2


def multiply(a, b):
    return [[sum(a[i][k] * b[k][j] for k in range(3)) for j in range(3)] for i in range(3)]


def invert(m):
    (a, b, c), (d, e, f), (g, h, i) = m
    det = a * (e * i - f * h) - b * (d * i - f * g) + c * (d * h - e * g)
    return [
        [(e * i - f * h) / det, (c * h - b * i) / det, (b * f - c * e) / det],
        [(f * g - d * i) / det, (a * i - c * g) / det, (c * d - a * f) / det],
        [(d * h - e * g) / det, (b * g - a * h) / det, (a * e - b * d) / det],
    ]


def apply(m, v):
    return [m[i][0] * v[0] + m[i][1] * v[1] + m[i][2] * v[2] for i in range(3)]


def coefficients(dm, prefix, denominator):
    values = [dm[f"{prefix}{i}"] / denominator for i in range(9)]
    return [values[0:3], values[3:6], values[6:9]]


def original(u, v):
    """PQ-coded BT.2020 R'G'B' at (u, v) in [0, 1]^2, between about 0.3 and 900 nits."""
    return [0.1 + 0.6 * u, 0.1 + 0.6 * v, 0.1 + 0.6 * (1 - u) * (1 - v)]


def plane_bytes(rows):
    return b"".join(struct.pack(f"<{len(row)}H", *row) for row in rows)


def subsample(plane, width, height):
    return [
        [
            (plane[y][x] + plane[y][x + 1] + plane[y + 1][x] + plane[y + 1][x + 1]) / 4
            for x in range(0, width, 2)
        ]
        for y in range(0, height, 2)
    ]


def code(value, scale, offset, maximum):
    return min(max(round(offset + scale * value), 0), maximum)


def main(rpu_json, width, height, frames, reference_path, ipt_path):
    with open(rpu_json) as handle:
        rpu = json.load(handle)
    header, dm = rpu["header"], rpu["vdr_dm_data"]
    if rpu["dovi_profile"] != 5 or not header["disable_residual_flag"]:
        sys.exit("expected a profile 5 RPU without residual")
    for curve in rpu["rpu_data_mapping"]["curves"]:
        if curve["mapping_idc"] != "Polynomial" or curve["poly_coef_int"] != [[0, 1]] or curve["poly_coef"] != [[0, 0]]:
            sys.exit("expected identity reshaping on every component")
    bl_depth = header["bl_bit_depth_minus8"] + 8
    if bl_depth != 10:
        sys.exit("expected a 10-bit base layer")

    ycc_to_lms = coefficients(dm, "ycc_to_rgb_coef", 1 << 13)
    offset = [dm[f"ycc_to_rgb_offset{i}"] / (1 << 28) for i in range(3)]
    rgb_to_lms = coefficients(dm, "rgb_to_lms_coef", 1 << 14)
    rgb_from_lms = invert(multiply(LMS_TO_BT2020, rgb_to_lms))
    ipt_from_lms = invert(ycc_to_lms)
    full = 1 << bl_depth

    planes = {name: [[0.0] * width for _ in range(height)] for name in ("y", "cb", "cr", "i", "p", "t")}
    for y in range(height):
        for x in range(width):
            rgb = original(x / (width - 1), y / (height - 1))
            luma = 0.2627 * rgb[0] + 0.6780 * rgb[1] + 0.0593 * rgb[2]
            planes["y"][y][x] = luma
            planes["cb"][y][x] = (rgb[2] - luma) / 1.8814
            planes["cr"][y][x] = (rgb[0] - luma) / 1.4746
            lms = apply(rgb_from_lms, [pq_eotf(c) for c in rgb])
            ipt = apply(ipt_from_lms, [pq_inverse_eotf(c) for c in lms])
            planes["i"][y][x], planes["p"][y][x], planes["t"][y][x] = (ipt[c] + offset[c] for c in range(3))

    reference = plane_bytes([[code(s, 876, 64, 1023) for s in row] for row in planes["y"]])
    for name in ("cb", "cr"):
        reference += plane_bytes([[code(s, 896, 512, 1023) for s in row] for row in subsample(planes[name], width, height)])
    ipt = plane_bytes([[code(s, full, 0, full - 1) for s in row] for row in planes["i"]])
    for name in ("p", "t"):
        ipt += plane_bytes([[code(s, full, 0, full - 1) for s in row] for row in subsample(planes[name], width, height)])

    for path, picture in ((reference_path, reference), (ipt_path, ipt)):
        with open(path, "wb") as handle:
            for _ in range(frames):
                handle.write(picture)


if __name__ == "__main__":
    if len(sys.argv) != 7:
        sys.exit(__doc__)
    main(sys.argv[1], int(sys.argv[2]), int(sys.argv[3]), int(sys.argv[4]), sys.argv[5], sys.argv[6])
