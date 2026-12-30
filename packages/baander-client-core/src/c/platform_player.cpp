#include "c/platform_player.h"

#include <algorithm>
#include <array>
#include <limits>
#include <utility>
#include <variant>

namespace baander::client::c {

namespace {

template<class... Values>
baander_sound_stage stage(std::int32_t kind, Values... values)
{
    baander_sound_stage made{.kind = kind, .values = {}};
    std::ranges::copy(std::array<double, sizeof...(Values)>{values...}, made.values);
    return made;
}

struct Described
{
    baander_sound_stage operator()(const Gain &gain) const { return stage(BAANDER_SOUND_GAIN, gain.factor); }
    baander_sound_stage operator()(const Biquad &filter) const
    {
        return stage(BAANDER_SOUND_BIQUAD, filter.b0, filter.b1, filter.b2, filter.a1, filter.a2);
    }
    baander_sound_stage operator()(const Compressor &compressor) const
    {
        return stage(BAANDER_SOUND_COMPRESSOR, compressor.threshold, compressor.ratio, compressor.knee, compressor.attack,
                     compressor.release);
    }
    baander_sound_stage operator()(const ChannelMatrix &matrix) const
    {
        return stage(BAANDER_SOUND_CHANNEL_MATRIX, matrix.direct, matrix.cross);
    }
    baander_sound_stage operator()(const Limiter &limiter) const { return stage(BAANDER_SOUND_LIMITER, limiter.limit); }
};

std::vector<baander_sound_stage> stagesOf(const std::vector<SoundStage> &sound)
{
    std::vector<baander_sound_stage> stages;
    stages.reserve(sound.size());
    for (const SoundStage &one : sound) stages.push_back(std::visit(Described(), one));
    return stages;
}

std::int64_t numberOf(std::uint64_t id)
{
    return static_cast<std::int64_t>(id);
}

/** The item for the app, which refers to both arguments. */
baander_player_item describe(const PlayerItem &item, const std::vector<baander_sound_stage> &sound)
{
    return {
        .size = sizeof(baander_player_item),
        .id = numberOf(item.id),
        .url = bytesOf(item.url),
        .buffer = numberOf(item.buffer),
        .start = item.start,
        .level = item.level,
        .sound = sound.data(),
        .sound_count = sound.size(),
        .frame_rate = item.frameRate,
        .loops = item.loops ? 1 : 0,
        .stays_at_end = item.staysAtEnd ? 1 : 0,
        .video = item.isVideo ? 1 : 0,
    };
}

std::int32_t numberOf(TrackKind kind)
{
    switch (kind) {
    case TrackKind::Video: return BAANDER_TRACK_VIDEO;
    case TrackKind::Audio: return BAANDER_TRACK_AUDIO;
    case TrackKind::Subtitle: return BAANDER_TRACK_SUBTITLE;
    }
    return BAANDER_TRACK_VIDEO;
}

PlayerEnd endOf(double value)
{
    if (value == double{BAANDER_END_FINISHED}) return PlayerEnd::Finished;
    if (value == double{BAANDER_END_NO_PLACES}) return PlayerEnd::NoPlaces;
    return value == double{BAANDER_END_NO_OUTPUT} ? PlayerEnd::NoOutput : PlayerEnd::Failed;
}

/** 0 for one that is no sample rate, whose conversion would be undefined. */
int sampleRateOf(double value)
{
    return value > 0 && value < std::numeric_limits<int>::max() ? static_cast<int>(value) : 0;
}

} // namespace

template<class Result, class... Parameters, class... Arguments>
Result PlatformPlayer::tell(Result (*baander_player::*function)(void *, Parameters...), Arguments... arguments) const
{
    if (platform_.ended) return Result();
    return ((*platform_.player).*function)(platform_.table.context, arguments...);
}

template<class... Parameters, class... Arguments>
void PlatformPlayer::later(std::function<void(Parameters...)> PlayerHandlers::*handler, Arguments... arguments)
{
    scope_.post(loop_, [this, handler, ... arguments = std::move(arguments)] {
        // The handler may take the handlers away.
        const auto receiver = handlers_.*handler;
        if (receiver) receiver(arguments...);
    });
}

PlayerAbilities PlatformPlayer::abilities() const
{
    const auto has = [all = platform_.player->abilities](std::int32_t ability) { return (all & ability) != 0; };
    return {
        .followingItems = has(BAANDER_PLAYER_FOLLOWING_ITEMS),
        .gapless = has(BAANDER_PLAYER_GAPLESS),
        .secondItem = has(BAANDER_PLAYER_SECOND_ITEM),
        .processing = has(BAANDER_PLAYER_PROCESSING),
        .exclusiveOutput = has(BAANDER_PLAYER_EXCLUSIVE_OUTPUT),
        .audioDelay = has(BAANDER_PLAYER_AUDIO_DELAY),
        .outputs = has(BAANDER_PLAYER_OUTPUTS),
        .analysis = has(BAANDER_PLAYER_ANALYSIS),
        .trackSelection = has(BAANDER_PLAYER_TRACK_SELECTION),
        .subtitles = has(BAANDER_PLAYER_SUBTITLES),
        .styledSubtitles = has(BAANDER_PLAYER_STYLED_SUBTITLES),
    };
}

std::expected<void, std::string> PlatformPlayer::prepare()
{
    if (platform_.player->prepare == nullptr) return {};
    baander_output reason;
    if (!platform_.ended && tell(&baander_player::prepare, &reason) == BAANDER_DONE) return {};
    return std::unexpected(std::move(reason.text));
}

std::expected<void, std::string> PlatformPlayer::open(const PlayerItem &item, bool paused)
{
    if (platform_.ended) return std::unexpected(std::string());
    const auto sound = stagesOf(item.sound);
    const baander_player_item described = describe(item, sound);
    baander_output reason;
    if (tell(&baander_player::open, &described, paused ? 1 : 0, &reason) == BAANDER_DONE) return {};
    return std::unexpected(std::move(reason.text));
}

bool PlatformPlayer::append(const PlayerItem &item)
{
    const auto sound = stagesOf(item.sound);
    const baander_player_item described = describe(item, sound);
    return tell(&baander_player::append, &described) != 0;
}

void PlatformPlayer::dropFollowing()
{
    tell(&baander_player::drop_following);
}

bool PlatformPlayer::openBeside(const PlayerItem &item)
{
    const auto sound = stagesOf(item.sound);
    const baander_player_item described = describe(item, sound);
    return tell(&baander_player::open_beside, &described) != 0;
}

void PlatformPlayer::close(ItemId id)
{
    tell(&baander_player::close, numberOf(id));
}

void PlatformPlayer::setPaused(ItemId id, bool paused)
{
    tell(&baander_player::set_paused, numberOf(id), paused ? 1 : 0);
}

void PlatformPlayer::seek(ItemId id, double seconds)
{
    tell(&baander_player::seek, numberOf(id), seconds);
}

double PlatformPlayer::position(ItemId id) const
{
    return tell(&baander_player::position, numberOf(id));
}

void PlatformPlayer::setLevel(ItemId id, double level)
{
    tell(&baander_player::set_level, numberOf(id), level);
}

void PlatformPlayer::setSound(ItemId id, const std::vector<SoundStage> &sound)
{
    const auto stages = stagesOf(sound);
    tell(&baander_player::set_sound, numberOf(id), stages.data(), stages.size());
}

void PlatformPlayer::setAudioDelay(ItemId id, double seconds)
{
    tell(&baander_player::set_audio_delay, numberOf(id), seconds);
}

bool PlatformPlayer::selectTrack(ItemId id, const TrackChoice &choice)
{
    const baander_track_choice described{
        .size = sizeof(baander_track_choice),
        .kind = numberOf(choice.kind),
        .stream = choice.stream.value_or(-1),
        .place = choice.place,
        .count = choice.count,
        .codec = bytesOf(choice.codec),
        .language = bytesOf(choice.language),
        .channels = choice.channels,
    };
    return tell(&baander_player::select_track, numberOf(id), &described) != 0;
}

bool PlatformPlayer::showSubtitleFile(ItemId id, const SubtitleFile &file)
{
    std::vector<baander_subtitle_font> fonts;
    for (const SubtitleFont &font : file.fonts) {
        fonts.push_back({.key = bytesOf(font.key), .bytes = bytesOf(font.bytes), .mime_type = bytesOf(font.mimeType)});
    }
    const baander_subtitle_file described{
        .size = sizeof(baander_subtitle_file),
        .bytes = bytesOf(file.bytes),
        .format = bytesOf(file.format),
        .title = bytesOf(file.title),
        .language = bytesOf(file.language),
        .fonts = fonts.data(),
        .font_count = fonts.size(),
    };
    return tell(&baander_player::show_subtitle_file, numberOf(id), &described) != 0;
}

void PlatformPlayer::hideSubtitleFile(ItemId id)
{
    tell(&baander_player::hide_subtitle_file, numberOf(id));
}

void PlatformPlayer::setSubtitleDelay(ItemId id, double seconds)
{
    tell(&baander_player::set_subtitle_delay, numberOf(id), seconds);
}

bool PlatformPlayer::isExact(ItemId id) const
{
    return platform_.player->is_exact != nullptr && tell(&baander_player::is_exact, numberOf(id)) != 0;
}

void PlatformPlayer::setVolume(double volume)
{
    tell(&baander_player::set_volume, volume);
}

void PlatformPlayer::setMuted(bool muted)
{
    tell(&baander_player::set_muted, muted ? 1 : 0);
}

void PlatformPlayer::setSpeed(double speed)
{
    tell(&baander_player::set_speed, speed);
}

void PlatformPlayer::setExclusive(bool exclusive)
{
    tell(&baander_player::set_exclusive, exclusive ? 1 : 0);
}

void PlatformPlayer::setOutput(const std::string &name)
{
    tell(&baander_player::set_output, bytesOf(name));
}

void PlatformPlayer::followOutputs()
{
    tell(&baander_player::follow_outputs);
}

void PlatformPlayer::endBuffer(BufferId id, bool whole)
{
    tell(&baander_player::end_buffer, numberOf(id), whole ? 1 : 0);
}

void PlatformPlayer::dropBuffer(BufferId id)
{
    tell(&baander_player::drop_buffer, numberOf(id));
}

bool PlatformPlayer::report(std::int32_t event, std::int64_t id, double value)
{
    const auto of = static_cast<std::uint64_t>(id);
    switch (event) {
    case BAANDER_ITEM_STARTED: return later(&PlayerHandlers::started, of), true;
    case BAANDER_ITEM_SETTLED: return later(&PlayerHandlers::settled, of), true;
    case BAANDER_ITEM_ENDED: return later(&PlayerHandlers::ended, of, endOf(value)), true;
    case BAANDER_ITEM_POSITION: return later(&PlayerHandlers::position, of, value), true;
    case BAANDER_ITEM_DURATION: return later(&PlayerHandlers::duration, of, value), true;
    case BAANDER_ITEM_SAMPLE_RATE: return later(&PlayerHandlers::sampleRate, of, sampleRateOf(value)), true;
    case BAANDER_ITEM_PAUSED: return later(&PlayerHandlers::pauseChanged, of, value != 0), true;
    case BAANDER_ITEM_WAITING: return later(&PlayerHandlers::waitingChanged, of, value != 0), true;
    case BAANDER_ITEM_EXACTNESS: return later(&PlayerHandlers::exactnessChanged), true;
    case BAANDER_BUFFER_WANTED: return later(&PlayerHandlers::bufferWanted, of), true;
    case BAANDER_BUFFER_GREW: return later(&PlayerHandlers::bufferGrew, of), true;
    case BAANDER_BUFFER_FAILED: return later(&PlayerHandlers::bufferFailed, of), true;
    case BAANDER_ITEM_BUFFERED: return later(&PlayerHandlers::buffered, of, value), true;
    case BAANDER_ITEM_FRAME_RATE: return later(&PlayerHandlers::frameRate, of, value), true;
    case BAANDER_ITEM_HDR: return later(&PlayerHandlers::hdrChanged, of, value != 0), true;
    case BAANDER_ITEM_PASSTHROUGH: return later(&PlayerHandlers::passthroughChanged, of, value != 0), true;
    case BAANDER_ITEM_LOADING: return later(&PlayerHandlers::loading, of), true;
    default: return false;
    }
}

void PlatformPlayer::reportOutputs(std::vector<AudioOutput> outputs)
{
    later(&PlayerHandlers::outputsChanged, std::move(outputs));
}

void PlatformPlayer::reportContents(std::int64_t id, ItemContents contents)
{
    later(&PlayerHandlers::contentsChanged, static_cast<std::uint64_t>(id), std::move(contents));
}

} // namespace baander::client::c
