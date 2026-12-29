# The client's additions to FFmpeg

`libavfilter/` holds the source of the `baander_sound` filter, and
`ffmpeg-8.1-baander-sound.patch` registers it with `libavfilter/allfilters.c` and
`libavfilter/Makefile`. Only the media prefix of the Qt client gets them, from
`qt-media-build.sh` on Linux and `build-qt-media-native.py` on macOS and Windows. The
server's FFmpeg has no use for them.

libmpv gives a program no access to the samples it plays, and it runs any filter of its
libavfilter. This one hands the samples of a stream to functions that the program sets with
`avfilter_baander_sound_set()` (`libavfilter/baander_sound.h` in the prefix). The Qt client
sets those of `ui/qt/src/playback/sound_filter.cpp`, which run the sound chain of the client
core and hand the samples to the spectrum. A change of the sound therefore needs no new build of
FFmpeg.

The filter's option `key` is a number by which the program knows the stream. Without
functions, or when the program does not take the stream, the samples pass unchanged.

For a new FFmpeg release, compare the filter with one that also has an `activate` callback,
such as `af_silenceremove.c`: libavfilter's internal interface (`filters.h`) changes between
releases. The patch is a plain `diff -ruN` of the two files with paths rewritten to `a/` and
`b/`, as the [Audio Core patch](../bac/README.md) describes.
