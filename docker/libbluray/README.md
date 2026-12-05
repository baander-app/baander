# Rebuilt libbluray for the application images

Debian trixie ships `libbluray 1:1.3.4`, a December 2022 release that is
missing later upstream fixes to its C code, among them a heap write in the
interactive-graphics segment joiner and unchecked reads in the playlist and
clip-information parsers. The `builder-libbluray` stage in the root
`Dockerfile` rebuilds Debian's own `1:1.3.4-1` source package with those
fixes quilted in, rather than building the upstream tarball. The shipped
library therefore keeps Debian's packaging, hardening flags, soname
(`libbluray.so.2`) and file layout, and the images can keep loading
Debian's `libbluray-bdj` Java archives, which nothing here rebuilds.

The stage pins the exact source version and fails the build if Debian moves
past it. A newer Debian version changes what the images would ship, so that
choice belongs to a decision, not to a silent upgrade.

## Contents

- `series` — the patch order, one file name per line, upstream history
  order first and the two local guards last.
- `patches/` — the patch files the series names. The numbered ones are
  exported from upstream at the commit id in each file's first line; the
  last two are written here and close the two entry-point lookups that
  upstream tags still leave open (an empty fine table in
  `clpi_access_point()`, and the unbounded point count in
  `_parse_extent_start_points()`).
- `check/` — owned by the hostile-input check; its README describes the
  contract. The builder stage compiles the patched source with
  AddressSanitizer and UndefinedBehaviorSanitizer and runs that check
  against it, so the fixes are proven on inputs crafted for each defect
  rather than by compilation alone.

The rebuilt binary version is `1:1.3.4-1+baander1`: it sorts above every
version Debian has published for this source, and below the
`${source:Version}.1~` ceiling that Debian's `libbluray-bdj` allows its
library dependency, so installing it over Debian's package satisfies every
existing constraint. The stage asserts the ordering with
`dpkg --compare-versions`.

## Regenerating the upstream patches

```sh
git clone https://code.videolan.org/videolan/libbluray.git
cd libbluray
# upstream order:
git log --reverse --topo-order --no-merges --format='%H' <1.3.4>..<latest>
git format-patch -1 --stdout <commit> > <nn>-<short-hash>.patch
```

The commit id stays in the patch file's first line; keep the file name's
number equal to its position in `series`, so the numbering and the
application order cannot drift apart.
