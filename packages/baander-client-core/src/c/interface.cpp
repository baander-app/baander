#include "baander_client.h"

#include "baander/client/media/sound_chain.h"
#include "c/client.h"

#include <algorithm>
#include <exception>
#include <memory>
#include <optional>
#include <span>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace baander::client::c;

namespace {

/** Runs a function of the interface. No exception leaves it: the app hears of it as a fault. */
template<class Result, class Function>
Result entered(baander_client *client, Result fallback, Function function) noexcept
{
    if (client == nullptr) return fallback;
    const baander_client::Use use(*client);
    try {
        return function();
    } catch (const std::exception &exception) {
        client->fault(0, exception.what());
    } catch (...) {
        client->fault(0, "unknown exception");
    }
    return fallback;
}

std::unique_ptr<baander_client> makeClient(const baander_platform *platform, std::optional<Household> household)
{
    auto copy = copyOf(platform);
    if (!copy) return nullptr;
    auto client = std::make_unique<baander_client>(std::move(copy), std::move(household));
    client->setUp();
    return client;
}

/** Null after an exception, like after an incomplete table. */
template<class Function>
baander_client *created(Function make) noexcept
{
    try {
        return make().release();
    } catch (...) {
        return nullptr;
    }
}

std::int32_t taken(bool known)
{
    return known ? BAANDER_DONE : BAANDER_MISSING;
}

HttpError errorOf(std::int32_t error)
{
    switch (error) {
    case BAANDER_HTTP_COMPLETE: return HttpError::None;
    case BAANDER_HTTP_TIMED_OUT: return HttpError::TimedOut;
    case BAANDER_HTTP_INTERRUPTED: return HttpError::Interrupted;
    case BAANDER_HTTP_INVALID: return HttpError::Invalid;
    default: return HttpError::Unreachable;
    }
}

std::string copied(baander_bytes bytes)
{
    return std::string(textOf(bytes));
}

bool isMarked(const baander_track &track, std::int32_t flag)
{
    return (track.flags & flag) != 0;
}

AudioTrack audioTrackOf(const baander_track &track)
{
    return {
        .key = std::to_string(track.stream),
        .index = track.stream,
        .language = copied(track.language),
        .title = copied(track.title),
        .codec = copied(track.codec),
        .channels = track.channels,
        .isDefault = isMarked(track, BAANDER_TRACK_DEFAULT),
        .isCommentary = isMarked(track, BAANDER_TRACK_COMMENTARY),
    };
}

SubtitleTrack subtitleTrackOf(const baander_track &track)
{
    return {
        .key = std::to_string(track.stream),
        .sourceKind = "embedded",
        .listingRevision = {},
        .fontKeys = {},
        .index = track.stream,
        .language = copied(track.language),
        .title = copied(track.title),
        .codec = copied(track.codec),
        .isDefault = isMarked(track, BAANDER_TRACK_DEFAULT),
        .isForced = isMarked(track, BAANDER_TRACK_FORCED),
        .isSdh = isMarked(track, BAANDER_TRACK_SDH),
        .isText = !isMarked(track, BAANDER_TRACK_PICTURES),
    };
}

/** Nothing for a table that is smaller than the core's. */
std::optional<Loudness> loudnessOf(const baander_loudness *given)
{
    if (given == nullptr || given->size < sizeof(baander_loudness)) return std::nullopt;
    return Loudness{
        .integratedLufs = given->integrated_lufs,
        .samplePeakDbfs = given->sample_peak_dbfs,
        .truePeakDbtp = given->true_peak_dbtp,
        .sampleRate = given->sample_rate,
        .channels = given->channels,
        .sampleFormat = {},
    };
}

std::optional<SoundStage> stageOf(const baander_sound_stage &given)
{
    const auto &values = given.values;
    switch (given.kind) {
    case BAANDER_SOUND_GAIN: return Gain{.factor = values[0]};
    case BAANDER_SOUND_BIQUAD: return Biquad{.b0 = values[0], .b1 = values[1], .b2 = values[2], .a1 = values[3], .a2 = values[4]};
    case BAANDER_SOUND_COMPRESSOR:
        return Compressor{.threshold = values[0], .ratio = values[1], .knee = values[2], .attack = values[3], .release = values[4]};
    case BAANDER_SOUND_CHANNEL_MATRIX: return ChannelMatrix{.direct = values[0], .cross = values[1]};
    case BAANDER_SOUND_LIMITER: return Limiter{.limit = values[0]};
    default: return std::nullopt;
    }
}

/** Nothing for a stage that is unknown and for a limiter with a stage behind it. */
std::optional<std::vector<SoundStage>> soundOf(const baander_sound_stage *stages, size_t count)
{
    std::vector<SoundStage> sound;
    sound.reserve(count);
    for (const baander_sound_stage &given : std::span(stages, count)) {
        const std::optional<SoundStage> stage = stageOf(given);
        if (!stage || (!sound.empty() && std::holds_alternative<Limiter>(sound.back()))) return std::nullopt;
        sound.push_back(*stage);
    }
    return sound;
}

} // namespace

struct baander_sample_sink
{
    const SampleSink &take;
};

struct baander_sound_chain
{
    SoundChain chain;
};

extern "C" {

int32_t baander_client_interface(void)
{
    return BAANDER_CLIENT_INTERFACE;
}

void baander_output_write(baander_output *output, baander_bytes bytes)
{
    output->text.append(textOf(bytes));
}

baander_client *baander_client_create(const baander_platform *platform)
{
    return created([&] { return makeClient(platform, std::nullopt); });
}

baander_client *baander_client_create_for_household(const baander_platform *platform, const baander_pin_hasher *pin_hasher)
{
    return created([&]() -> std::unique_ptr<baander_client> {
        auto household = householdWith(pin_hasher);
        return household ? makeClient(platform, std::move(household)) : nullptr;
    });
}

void baander_client_destroy(baander_client *client)
{
    entered(client, 0, [client] { return client->end(), 0; });
}

void baander_client_run(baander_client *client)
{
    entered(client, 0, [client] { return client->run(), 0; });
}

int64_t baander_client_call(baander_client *client, baander_bytes name, baander_bytes parameters)
{
    return baander_client_call_with_body(client, name, parameters, {}, {});
}

int64_t baander_client_call_with_body(baander_client *client, baander_bytes name, baander_bytes parameters,
                                      baander_bytes body, baander_bytes body_type)
{
    return entered(client, int64_t(0), [&] {
        return client->start(copied(name), copied(parameters),
                             {.parameters = {}, .body = copied(body), .bodyType = copied(body_type)}, false);
    });
}

int64_t baander_client_call_for_file(baander_client *client, baander_bytes name, baander_bytes parameters)
{
    return entered(client, int64_t(0), [&] { return client->startForFile(copied(name), copied(parameters)); });
}

int64_t baander_client_watch(baander_client *client, baander_bytes name, baander_bytes parameters)
{
    return entered(client, int64_t(0), [&] { return client->start(copied(name), copied(parameters), {}, true); });
}

void baander_client_watch_tell(baander_client *client, int64_t id, int32_t command)
{
    if (command < BAANDER_SHOW || command > BAANDER_RETRY) return;
    entered(client, 0, [&] { return client->tell(id, static_cast<WatchCommand>(command)), 0; });
}

void baander_client_cancel(baander_client *client, int64_t id)
{
    entered(client, 0, [&] { return client->cancel(id), 0; });
}

int32_t baander_client_http_head(baander_client *client, int64_t request, int32_t status,
                                 const baander_header *headers, size_t header_count)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] {
        HttpHead head{.status = status, .headers = {}};
        for (size_t i = 0; i < header_count; ++i) head.headers.emplace_back(copied(headers[i].name), copied(headers[i].value));
        return taken(client->http().head(request, std::move(head)));
    });
}

int32_t baander_client_http_body(baander_client *client, int64_t request, baander_bytes bytes)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] { return taken(client->http().body(request, textOf(bytes))); });
}

int32_t baander_client_http_done(baander_client *client, int64_t request, int32_t error, baander_bytes detail)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] { return taken(client->http().done(request, errorOf(error), copied(detail))); });
}

int32_t baander_client_socket_opened(baander_client *client, int64_t socket)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] { return taken(client->webSocket().opened(socket)); });
}

int32_t baander_client_socket_received(baander_client *client, int64_t socket, baander_bytes text)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] { return taken(client->webSocket().received(socket, copied(text))); });
}

int32_t baander_client_socket_ended(baander_client *client, int64_t socket, int32_t failed, baander_bytes reason)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] {
        return taken(client->webSocket().ended(socket, {.failed = failed != 0, .reason = copied(reason)}));
    });
}

int32_t baander_client_player_event(baander_client *client, int32_t event, int64_t id, double value)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] { return taken(client->player() && client->player()->report(event, id, value)); });
}

int32_t baander_client_player_outputs(baander_client *client, const baander_audio_output *outputs, size_t count)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] {
        if (client->player() == nullptr) return taken(false);
        std::vector<AudioOutput> all;
        for (size_t i = 0; i < count; ++i) all.push_back({.name = copied(outputs[i].name), .label = copied(outputs[i].label)});
        client->player()->reportOutputs(std::move(all));
        return taken(true);
    });
}

int32_t baander_client_player_contents(baander_client *client, int64_t item, const baander_track *tracks, size_t track_count,
                                       const baander_chapter *chapters, size_t chapter_count)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] {
        if (client->player() == nullptr) return taken(false);
        ItemContents contents;
        for (size_t i = 0; i < track_count; ++i) {
            const baander_track &track = tracks[i];
            if (track.kind == BAANDER_TRACK_AUDIO) {
                contents.audioTracks.push_back(audioTrackOf(track));
                if (isMarked(track, BAANDER_TRACK_PLAYING)) contents.playingAudio = track.stream;
            } else if (track.kind == BAANDER_TRACK_SUBTITLE) contents.subtitleTracks.push_back(subtitleTrackOf(track));
        }
        for (size_t i = 0; i < chapter_count; ++i) {
            contents.chapters.push_back({.start = chapters[i].start, .end = chapters[i].end, .title = copied(chapters[i].title)});
        }
        client->player()->reportContents(item, std::move(contents));
        return taken(true);
    });
}

void baander_sample_sink_write(baander_sample_sink *sink, const float *samples, size_t count)
{
    sink->take(std::span(samples, count));
}

int32_t baander_measure_loudness(int32_t sample_rate, int32_t channels, int32_t (*source)(void *context, baander_sample_sink *sink),
                                 void *context, baander_loudness *loudness)
{
    if (source == nullptr || loudness == nullptr || loudness->size < sizeof(baander_loudness)) return BAANDER_FAILED;
    try {
        const auto measured = measureLoudness(sample_rate, channels, [source, context](const SampleSink &take) {
            baander_sample_sink sink{take};
            return source(context, &sink) != 0;
        });
        if (!measured) return BAANDER_FAILED;
        *loudness = {
            .size = sizeof(baander_loudness),
            .integrated_lufs = measured->integratedLufs,
            .sample_peak_dbfs = measured->samplePeakDbfs,
            .true_peak_dbtp = measured->truePeakDbtp,
            .sample_rate = measured->sampleRate,
            .channels = measured->channels,
        };
        return BAANDER_DONE;
    } catch (...) {
        return BAANDER_FAILED;
    }
}

baander_sound_chain *baander_sound_chain_create(const baander_sound_stage *sound, size_t count, int32_t sample_rate, int32_t channels,
                                                const uint8_t *opposite)
{
    if (opposite == nullptr || sample_rate <= 0 || channels <= 0) return nullptr;
    try {
        const std::span sides(opposite, static_cast<std::size_t>(channels));
        const auto stages = soundOf(sound, count);
        if (!stages || std::ranges::any_of(sides, [channels](uint8_t side) { return side >= channels; })) return nullptr;
        return new baander_sound_chain{SoundChain(*stages, sample_rate, {sides.begin(), sides.end()})};
    } catch (...) {
        return nullptr;
    }
}

void baander_sound_chain_destroy(baander_sound_chain *chain)
{
    delete chain;
}

int32_t baander_sound_chain_set(baander_sound_chain *chain, const baander_sound_stage *sound, size_t count)
{
    try {
        const auto stages = soundOf(sound, count);
        if (!stages) return BAANDER_FAILED;
        chain->chain.set(*stages);
        return BAANDER_DONE;
    } catch (...) {
        return BAANDER_FAILED;
    }
}

size_t baander_sound_chain_delay(const baander_sound_chain *chain)
{
    return chain->chain.delay();
}

size_t baander_sound_chain_process(baander_sound_chain *chain, const float *samples, size_t frames, float *output)
{
    return chain->chain.process(std::span(samples, frames * chain->chain.channels()), output);
}

size_t baander_sound_chain_process_int16(baander_sound_chain *chain, const int16_t *samples, size_t frames, int16_t *output)
{
    return chain->chain.process(std::span(samples, frames * chain->chain.channels()), output);
}

size_t baander_sound_chain_end(baander_sound_chain *chain, float *output)
{
    return chain->chain.end(output);
}

size_t baander_sound_chain_end_int16(baander_sound_chain *chain, int16_t *output)
{
    return chain->chain.end(output);
}

int32_t baander_client_loudness_measured(baander_client *client, int64_t measurement, const baander_loudness *loudness)
{
    return entered(client, int32_t(BAANDER_MISSING), [&] {
        return taken(client->loudnessMeter() && client->loudnessMeter()->measured(measurement, loudnessOf(loudness)));
    });
}

} // extern "C"
