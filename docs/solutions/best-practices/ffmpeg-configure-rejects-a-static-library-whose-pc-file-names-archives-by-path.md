---
title: FFmpeg's configure rejects a static library whose .pc file names archives by path
date: "2026-12-17"
category: best-practices
module: FFmpeg image (docker/ffmpeg), the libplacebo-builder stage and FFmpeg's configure
problem_type: build_error
component: infrastructure
symptoms:
  - "FFmpeg 8.1's configure with --enable-libplacebo stops with \"ERROR: libplacebo >= 5.229.0 not found using pkg-config\", although pkg-config --exists finds the package"
  - "ffbuild/config.log shows gcc's \"linker input file unused because linking not done\" for each glslang archive, then undefined references to glslang from libplacebo.a"
  - "With the archive paths turned into -l flags in meson's order, the test link fails on spvtools::SpirvTools references from libSPIRV-Tools-opt.a"
root_cause: config_error
resolution_type: config_change
severity: medium
framework_version: ffmpeg 8.1, libplacebo 7.387.0 built with meson, glslang 16.2.0
tags: [ffmpeg, static-build, configure, pkg-config, libplacebo, glslang, meson, link-order]
---

# FFmpeg's configure rejects a static library whose .pc file names archives by path

## Problem

The FFmpeg image's `libplacebo-builder` stage builds libplacebo 7.387.0 as a static
library with meson, against the static glslang that ffmpeg-build-script installs.
FFmpeg 8.1's configure, run with `--enable-libplacebo`, then stopped with a message
saying pkg-config could not find libplacebo. pkg-config could: the package was
present and new enough. What failed was configure's test link, because the installed
`libplacebo.pc` named glslang's archives by path.

## Symptoms

- configure stopped with `ERROR: libplacebo >= 5.229.0 not found using pkg-config`.
  `pkg-config --static --exists --print-errors "libplacebo >= 5.229.0"`, run against
  the installed file, exited 0.
- The `Libs:` line of the installed `libplacebo.pc` read as follows, with `$W`
  standing for `/usr/src/ffmpeg-build-script/workspace/lib`:

  ```text
  Libs: -L${libdir} -lplacebo -lm -pthread $W/libglslang-default-resource-limits.a $W/libSPIRV.a $W/libglslang.a $W/libMachineIndependent.a $W/libOSDependent.a $W/libGenericCodeGen.a $W/libSPIRV-Tools.a $W/libSPIRV-Tools-opt.a
  ```

- In `ffbuild/config.log`, the test for libplacebo
  (`check_func_headers libplacebo/vulkan.h pl_vulkan_create`) printed gcc's warning
  `linker input file unused because linking not done` for each archive, and the
  link then failed with `undefined reference to 'glslang::InitializeProcess()'` from
  `libplacebo.a(glsl_glslang.cc.o)`.

## What Didn't Work

- **Turning the archive paths into `-l` flags in the order meson wrote them.** The
  first rewrite, `sed -i -E 's#[^ ]*/lib([^ /]+)\.a#-l\1#g'`, put glslang after
  `-lplacebo`, and the glslang references resolved. configure stopped again with the
  same message. This time `libSPIRV-Tools-opt.a(optimizer.cpp.o)` left
  `spvtools::SpirvTools::SpirvTools(spv_target_env)` undefined: `libSPIRV-Tools.a`
  defines it, and meson had listed that archive first.

## Solution

The libplacebo stage in `docker/ffmpeg/Dockerfile` rewrites `libplacebo.pc` after
`meson install` and fails unless the result ends with the order the link needs:

```dockerfile
    && sed -i -E -e 's#[^ ]*/lib([^ /]+)\.a#-l\1#g' \
        -e 's#-lSPIRV-Tools -lSPIRV-Tools-opt#-lSPIRV-Tools-opt -lSPIRV-Tools#' /dist/lib/pkgconfig/libplacebo.pc \
    && grep -- '^Libs: .*-lSPIRV-Tools-opt -lSPIRV-Tools$' /dist/lib/pkgconfig/libplacebo.pc
```

The `Libs:` line then ends in
`-lGenericCodeGen -lSPIRV-Tools-opt -lSPIRV-Tools`, and configure accepts
`--enable-libplacebo`.

## Why This Works

FFmpeg 8.1's `configure` checks a pkg-config dependency in two steps
(`test_pkg_config`). It runs `pkg-config --exists`, then compiles and links a test
program that takes the address of a function from the package's header
(`check_func_headers`; for libplacebo, `pl_vulkan_create` from
`libplacebo/vulkan.h`), with the flags pkg-config prints. `require_pkg_config` turns
a failure of either step into the same message,
`ERROR: libplacebo >= 5.229.0 not found using pkg-config`, so the message cannot
tell a missing package from a failed link.

The link runs in `test_ld`, which splits its arguments by shape. Words matching
`-l*` or `*.so` go after the test object; every other word goes before it:

```sh
    flags=$(filter_out '-l*|*.so' $@)
    libs=$(filter '-l*|*.so' $@)
    ...
    test_cmd $ld $LDFLAGS $LDEXEFLAGS $flags $(ld_o $TMPE) $TMPO $libs $extralibs
```

An archive named by path, such as `$W/libglslang.a`, matches neither pattern. It
lands among the flags, ahead of the test object and of `-lplacebo`. The same flags
also reach the compile step, which is where gcc warned that the archives went
unused. The linker takes members from an archive only for symbols that are undefined
when it reaches that archive, and when it reached glslang, nothing had referred to
glslang yet. By the time `libplacebo.a` referred to it, the linker had passed it.

The archives appear by path because libplacebo's `src/glsl/meson.build` looks glslang
and its companion libraries up with `cxx.find_library` rather than through a
pkg-config file, and the generated `libplacebo.pc` carried the libraries found that
way as full paths. As `-l` flags they follow `-lplacebo` in `test_ld`'s link line.
Their order among themselves still matters, because the linker does not go back to an
earlier archive: `libSPIRV-Tools-opt` calls into `libSPIRV-Tools`, so it has to come
first.

## Prevention

- Read `not found using pkg-config` from FFmpeg's configure as "the test program did
  not build", not as "the package is missing". Run
  `pkg-config --exists --print-errors '<package> >= <version>'` in configure's
  environment. When it passes, the cause is in `ffbuild/config.log`, after the
  `check_func_headers` line for the package.
- When a stage builds a static library whose `.pc` names dependency archives by path,
  rewrite them as `-l` flags in dependency order before FFmpeg's configure reads the
  file, and fail the stage on the rewritten line, as the libplacebo stage's `grep`
  does. A meson build that finds its dependencies with `find_library` instead of
  pkg-config is where to expect such a file.
- After a libplacebo or glslang bump, compare the new `Libs:` line with the rewrite.
  The `grep` fails when the final `-lSPIRV-Tools-opt -lSPIRV-Tools` pair is missing,
  but not when a renamed or added archive needs a place earlier in the order; that
  case comes back as the same configure message.

## Evidence

The configure behaviour above was read from FFmpeg's `configure` at tag `n8.1`
(`test_ld`, `test_pkg_config`, `check_func_headers` and `require_pkg_config`), and
the glslang lookup from libplacebo's `src/glsl/meson.build` at tag `v7.387.0`. The
`.pc` contents, the `pkg-config --exists` result and the `config.log` lines come from
the build logs of the agent that added the stage, in commit `6cfffb451`
(`build(ffmpeg): libplacebo with Vulkan and Dolby Vision clips`); that commit message
records the image built with the rewrite. This document did not rebuild the stage.

## Related Issues

- [The static FFmpeg build silently drops components the application uses](static-ffmpeg-build-silently-drops-components-the-application-uses.md):
  components the build leaves out without an error, and why every feature the
  application needs is enabled explicitly, which is what makes configure stop here.
