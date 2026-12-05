# Hostile-input check for the rebuilt libbluray

This directory holds a self-contained check that proves, on sanitizer
builds, the five memory-safety defects the disc security review rated in
Debian's libbluray 1.3.4 and that the rebuild's patch series fixes. The
image build invokes it in the builder stage after applying the series; it
fails the stage if any input does not run cleanly.

## The interface

```
docker/libbluray/check/run-check.sh <libbluray-source-tree>
```

Given an extracted libbluray source tree, the runner:

1. compiles that tree a second time, with AddressSanitizer and
   UndefinedBehaviorSanitizer, into a scratch build directory (out of tree;
   `CHECK_BUILD_DIR` pins it, otherwise a fresh temporary directory is
   used);
2. writes the five hostile inputs with the writers in this directory;
3. runs the driver on each input;
4. exits 0 with one plain-word `PASS` line per input, or exits non-zero
   naming the input and printing its sanitizer report.

The tree must carry a `configure` script, as the Debian source package's
extracted tree does. A git checkout without one is bootstrapped first.

UndefinedBehaviorSanitizer is built with `-fno-sanitize-recover=undefined`,
so a run that reports anything ends non-zero. Leak checking is off for the
runs: the inputs prove out-of-bounds accesses, and the unpatched library has
unrelated known leaks that would otherwise end runs before the reports this
check exists for. The library build skips Java, examples, documentation and
the optional external libraries; only the C library is under test.

## The five inputs

| Input | Mode | Defect it reaches |
|---|---|---|
| `mark-clip-ref` | disc | A playlist chapter mark whose play item reference is out of range. The mark reader indexes the clip list with the reference before checking it (`_fill_mark`, `bdnav/navigation.c`), at every playlist open. |
| `fine-index-past-table` | disc | A clip whose coarse entry-point table holds a fine-table index past the fine table. Every entry-point lookup reads the fine table at that index (`clpi_lookup_spn`, `bdnav/clpi_parse.c`). |
| `empty-fine-table` | disc | A clip whose entry-point map has a coarse table and an empty fine table. The first lookup reads the empty table. |
| `fragment-pair` | graphics | An interactive-graphics segment split in two fragments, the second shorter than the segment header. The fragment join subtracts the header offset from the short length; the unsigned subtraction wraps and the copy that follows runs about 4 GiB (`_join_fragments`, `decoders/graphics_processor.c`). This is the only heap write among the five. |
| `crop-effect` | graphics | A page effect whose crop rectangle starts far past the object it crops. The cropper walks the object's run list skipping crop lines, with no end check (`rle_crop_object`, `decoders/rle.c`, reached from the composition object render in `decoders/graphics_controller.c`). |

The disc inputs are small `BDMV` trees written bytewise: a playlist, and
for the two clip inputs a clip information file and a stream of null
packets. The driver walks them the way the metadata reader, FFmpeg and the
menu runtime read a disc: `bd_open`, `bd_get_disc_info`,
`bd_get_titles(TITLES_ALL, 0)`, then per title `bd_get_title_info`,
`bd_select_playlist`, `bd_seek` and `bd_read`.

The graphics inputs are single aligned transport-stream units written by
`write_ig_stream.c`. The driver feeds each unit to the graphics controller
one call per unit, the way the menu runtime's player thread does, then
starts the menu so page effects render.

The out-of-range values in the inputs are chosen to land inside the
sanitizer's guard zone behind the array they overrun, so the reports are
reproduced whatever the heap layout: a far jump could land in an
unrelated live allocation, or in unmapped memory, and go unreported or
crash without a usable trace.

## The internal entry points

The graphics mode calls `gc_init`, `gc_decode_ts` and `gc_run`. Those are
hidden symbols the shared library does not export, so the driver is
compiled against the source tree's headers and linked with the sanitizer
build's static library, where the symbols resolve. The disc mode uses only
the public API.

## Evidence order

The check is meaningful only against the unpatched source first: an input
that does not fail there proves nothing. Record one failing run per input
on the pristine 1.3.4 tree (each aborts in the function its defect names),
then the same five runs on the patched tree, where all must pass. The
runner is the same in both cases; only the tree argument differs.

## Files

- `run-check.sh` — the runner; the interface the builder stage calls.
- `write_bdmv.c` — writes the three `BDMV` trees.
- `write_ig_stream.c` — writes the two transport-stream inputs.
- `driver.c` — walks the trees and feeds the streams.
