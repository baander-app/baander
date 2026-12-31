#include <QtGlobal>

#include <cstdint>

/**
 * Stands in for a function that Linux distributions add to FFmpeg for Chromium. Their Qt WebEngine links the FFmpeg of the
 * system, and finds the one that Bånder brings along for mpv, because that is in the process already under the same soname.
 * Without this function, which ours lacks, the library would not load. It is called for media only, which no book gets.
 */
extern "C" Q_DECL_EXPORT std::int64_t av_stream_get_first_dts(const void *)
{
    return INT64_MIN;
}
