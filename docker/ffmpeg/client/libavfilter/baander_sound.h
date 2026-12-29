/*
 * This file is part of FFmpeg.
 *
 * FFmpeg is free software; you can redistribute it and/or
 * modify it under the terms of the GNU Lesser General Public
 * License as published by the Free Software Foundation; either
 * version 2.1 of the License, or (at your option) any later version.
 *
 * FFmpeg is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the GNU
 * Lesser General Public License for more details.
 *
 * You should have received a copy of the GNU Lesser General Public
 * License along with FFmpeg; if not, write to the Free Software
 * Foundation, Inc., 51 Franklin Street, Fifth Floor, Boston, MA 02110-1301 USA
 */

#ifndef AVFILTER_BAANDER_SOUND_H
#define AVFILTER_BAANDER_SOUND_H

#include <stdint.h>

#include "libavutil/channel_layout.h"

/**
 * What the `baander_sound` filter calls for its samples, which are interleaved floats. All calls for one
 * stream come one after another, on the thread that runs the filter graph.
 */
typedef struct AVBaanderSound {
    /**
     * Begins a stream.
     *
     * @param key the option of the filter
     * @return the stream, or NULL to pass its samples on unchanged
     */
    void *(*begin)(int64_t key, int sample_rate, const AVChannelLayout *layout);

    /**
     * Processes samples in place.
     *
     * @param seconds the time of the first sample, or NAN when the stream has none
     * @return the number of frames written, at most `frames`. The stream holds the others back.
     */
    int (*process)(void *stream, float *samples, int frames, double seconds);

    /**
     * Writes what the stream holds back, after its last sample.
     *
     * @param frames the number of frames held back
     * @return the number of frames written, at most `frames`
     */
    int (*end)(void *stream, float *samples, int frames);

    /** Follows each stream that has begun, also without an end. */
    void (*close)(void *stream);
} AVBaanderSound;

/**
 * Sets what the filters of this process call from their next stream on. Without it they pass samples on.
 *
 * @param sound is not copied and has to stay valid; NULL for nothing
 */
void avfilter_baander_sound_set(const AVBaanderSound *sound);

#endif /* AVFILTER_BAANDER_SOUND_H */
