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


/**
 * @file
 * Hands the samples of a stream to the program that runs the filter graph
 */

#include <math.h>
#include <stdatomic.h>
#include <stdint.h>

#include "libavutil/channel_layout.h"
#include "libavutil/mathematics.h"
#include "libavutil/opt.h"

#include "audio.h"
#include "avfilter.h"
#include "baander_sound.h"
#include "filters.h"
#include "formats.h"

static _Atomic(const AVBaanderSound *) registered;

void avfilter_baander_sound_set(const AVBaanderSound *sound)
{
    atomic_store(&registered, sound);
}

typedef struct BaanderSoundContext {
    const AVClass *class;

    int64_t key;

    const AVBaanderSound *sound;
    void *stream;
    int held;        ///< frames that the stream holds back
    int64_t end_pts; ///< of the last frame that came in
} BaanderSoundContext;

#define OFFSET(x) offsetof(BaanderSoundContext, x)
#define FLAGS AV_OPT_FLAG_AUDIO_PARAM | AV_OPT_FLAG_FILTERING_PARAM

static const AVOption baander_sound_options[] = {
    { "key", "set the number by which the program knows the stream", OFFSET(key), AV_OPT_TYPE_INT64, {.i64 = 0}, 0, INT64_MAX, FLAGS },
    { NULL }
};

AVFILTER_DEFINE_CLASS(baander_sound);

static int64_t duration_of(const AVFilterLink *link, int frames)
{
    return av_rescale_q(frames, av_make_q(1, link->sample_rate), link->time_base);
}

static void close_stream(BaanderSoundContext *s)
{
    if (s->stream)
        s->sound->close(s->stream);
    s->stream = NULL;
    s->held   = 0;
}

static int config_input(AVFilterLink *inlink)
{
    BaanderSoundContext *s = inlink->dst->priv;

    close_stream(s);
    s->sound = atomic_load(&registered);
    if (s->sound)
        s->stream = s->sound->begin(s->key, inlink->sample_rate, &inlink->ch_layout);
    return 0;
}

static int process(AVFilterContext *ctx, AVFrame *frame)
{
    BaanderSoundContext *s = ctx->priv;
    AVFilterLink *inlink   = ctx->inputs[0];
    AVFilterLink *outlink  = ctx->outputs[0];
    const int frames       = frame->nb_samples;
    int ret, written;

    if (!s->stream)
        return ff_filter_frame(outlink, frame);

    ret = ff_inlink_make_frame_writable(inlink, &frame);
    if (ret < 0) {
        av_frame_free(&frame);
        return ret;
    }

    written = s->sound->process(s->stream, (float *)frame->data[0], frames,
                                frame->pts == AV_NOPTS_VALUE ? NAN : frame->pts * av_q2d(inlink->time_base));
    if (written < 0 || written > frames) {
        av_frame_free(&frame);
        return AVERROR_EXTERNAL;
    }
    s->end_pts = AV_NOPTS_VALUE;
    if (frame->pts != AV_NOPTS_VALUE) {
        s->end_pts  = frame->pts + duration_of(inlink, frames);
        frame->pts -= duration_of(inlink, s->held);
    }
    s->held += frames - written;

    if (!written) {
        av_frame_free(&frame);
        ff_inlink_request_frame(inlink);
        return 0;
    }
    frame->nb_samples = written;
    frame->duration   = duration_of(inlink, written);
    return ff_filter_frame(outlink, frame);
}

/** Writes the frames that the stream still holds back. */
static int end(AVFilterContext *ctx)
{
    BaanderSoundContext *s = ctx->priv;
    AVFilterLink *outlink  = ctx->outputs[0];
    AVFrame *frame;
    int written;

    if (!s->stream || !s->held)
        return 0;

    frame = ff_get_audio_buffer(outlink, s->held);
    if (!frame)
        return AVERROR(ENOMEM);

    written = s->sound->end(s->stream, (float *)frame->data[0], s->held);
    if (written <= 0 || written > s->held) {
        av_frame_free(&frame);
        return written ? AVERROR_EXTERNAL : 0;
    }
    if (s->end_pts != AV_NOPTS_VALUE)
        frame->pts = s->end_pts - duration_of(outlink, s->held);
    frame->nb_samples = written;
    frame->duration   = duration_of(outlink, written);
    s->held = 0;
    return ff_filter_frame(outlink, frame);
}

static int activate(AVFilterContext *ctx)
{
    AVFilterLink *inlink  = ctx->inputs[0];
    AVFilterLink *outlink = ctx->outputs[0];
    AVFrame *frame;
    int64_t pts;
    int ret, status;

    FF_FILTER_FORWARD_STATUS_BACK(outlink, inlink);

    ret = ff_inlink_consume_frame(inlink, &frame);
    if (ret < 0)
        return ret;
    if (ret > 0)
        return process(ctx, frame);

    if (ff_inlink_acknowledge_status(inlink, &status, &pts)) {
        if (status == AVERROR_EOF && (ret = end(ctx)) < 0)
            return ret;
        ff_outlink_set_status(outlink, status, pts);
        return 0;
    }

    FF_FILTER_FORWARD_WANTED(outlink, inlink);

    return FFERROR_NOT_READY;
}

static av_cold void uninit(AVFilterContext *ctx)
{
    close_stream(ctx->priv);
}

static const AVFilterPad baander_sound_inputs[] = {
    {
        .name         = "default",
        .type         = AVMEDIA_TYPE_AUDIO,
        .config_props = config_input,
    },
};

const FFFilter ff_af_baander_sound = {
    .p.name        = "baander_sound",
    .p.description = NULL_IF_CONFIG_SMALL("Hand the samples to the program that runs the filter graph."),
    .p.priv_class  = &baander_sound_class,
    .priv_size     = sizeof(BaanderSoundContext),
    .activate      = activate,
    .uninit        = uninit,
    FILTER_INPUTS(baander_sound_inputs),
    FILTER_OUTPUTS(ff_audio_default_filterpad),
    FILTER_SINGLE_SAMPLEFMT(AV_SAMPLE_FMT_FLT),
};
