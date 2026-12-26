#include "platform.h"

#include "java.h"

#include <span>
#include <vector>

namespace baander::jni {

namespace {

/** Each stage as its kind and its five values. */
jdoubleArray soundOf(const Call &call, const baander_sound_stage *sound, std::size_t count)
{
    std::vector<double> numbers;
    for (const baander_sound_stage &stage : std::span(sound, count)) {
        numbers.push_back(stage.kind);
        numbers.insert(numbers.end(), std::begin(stage.values), std::end(stage.values));
    }
    return call.numbers(numbers);
}

jobject itemOf(const Call &call, const baander_player_item *item)
{
    return call.get(methods.playerItem, jlong{item->id}, call.bytes(item->url), jlong{item->buffer}, item->start, item->level,
                    soundOf(call, item->sound, item->sound_count), item->frame_rate, jboolean{item->loops != 0},
                    jboolean{item->stays_at_end != 0}, jboolean{item->video != 0});
}

} // namespace

baander_player playerOf(std::int32_t abilities)
{
    baander_player player{};
    player.size = sizeof(player);
    player.abilities = abilities;

    player.prepare = [](void *app, baander_output *output) { return Call(app).carryOut(output, methods.prepare); };
    player.open = [](void *app, const baander_player_item *item, std::int32_t paused, baander_output *output) {
        const Call call(app);
        return call.carryOut(output, methods.open, itemOf(call, item), jboolean{paused != 0});
    };
    player.append = [](void *app, const baander_player_item *item) {
        const Call call(app);
        return std::int32_t{call.ask(methods.append, itemOf(call, item))};
    };
    player.drop_following = [](void *app) { Call(app).tell(methods.dropFollowing); };
    player.open_beside = [](void *app, const baander_player_item *item) {
        const Call call(app);
        return std::int32_t{call.ask(methods.openBeside, itemOf(call, item))};
    };
    player.close = [](void *app, std::int64_t item) { Call(app).tell(methods.close, jlong{item}); };

    player.set_paused = [](void *app, std::int64_t item, std::int32_t paused) {
        Call(app).tell(methods.setPaused, jlong{item}, jboolean{paused != 0});
    };
    player.seek = [](void *app, std::int64_t item, double seconds) { Call(app).tell(methods.seek, jlong{item}, seconds); };
    player.position = [](void *app, std::int64_t item) { return Call(app).number(methods.position, jlong{item}); };
    player.set_level = [](void *app, std::int64_t item, double level) { Call(app).tell(methods.setLevel, jlong{item}, level); };
    player.set_sound = [](void *app, std::int64_t item, const baander_sound_stage *sound, std::size_t count) {
        const Call call(app);
        call.tell(methods.setSound, jlong{item}, soundOf(call, sound, count));
    };
    player.set_audio_delay = [](void *app, std::int64_t item, double seconds) {
        Call(app).tell(methods.setAudioDelay, jlong{item}, seconds);
    };
    player.select_track = [](void *app, std::int64_t item, const baander_track_choice *track) {
        const Call call(app);
        return std::int32_t{call.ask(methods.selectTrack, jlong{item}, jint{track->kind}, jint{track->stream}, jint{track->place},
                                     jint{track->count}, call.bytes(track->codec), call.bytes(track->language), jint{track->channels})};
    };
    player.show_subtitle_file = [](void *app, std::int64_t item, const baander_subtitle_file *file) {
        const Call call(app);
        std::vector<baander_bytes> fonts;
        for (const baander_subtitle_font &font : std::span(file->fonts, file->font_count)) {
            fonts.insert(fonts.end(), {font.key, font.bytes, font.mime_type});
        }
        return std::int32_t{call.ask(methods.showSubtitleFile, jlong{item}, call.bytes(file->bytes), call.bytes(file->format),
                                     call.bytes(file->title), call.bytes(file->language), call.bytes(fonts))};
    };
    player.hide_subtitle_file = [](void *app, std::int64_t item) { Call(app).tell(methods.hideSubtitleFile, jlong{item}); };
    player.set_subtitle_delay = [](void *app, std::int64_t item, double seconds) {
        Call(app).tell(methods.setSubtitleDelay, jlong{item}, seconds);
    };
    player.is_exact = [](void *app, std::int64_t item) { return std::int32_t{Call(app).ask(methods.isExact, jlong{item})}; };

    player.set_volume = [](void *app, double volume) { Call(app).tell(methods.setVolume, volume); };
    player.set_muted = [](void *app, std::int32_t muted) { Call(app).tell(methods.setMuted, jboolean{muted != 0}); };
    player.set_speed = [](void *app, double speed) { Call(app).tell(methods.setSpeed, speed); };
    player.set_exclusive = [](void *app, std::int32_t exclusive) { Call(app).tell(methods.setExclusive, jboolean{exclusive != 0}); };
    player.set_output = [](void *app, baander_bytes name) {
        const Call call(app);
        call.tell(methods.setOutput, call.bytes(name));
    };
    player.follow_outputs = [](void *app) { Call(app).tell(methods.followOutputs); };

    player.end_buffer = [](void *app, std::int64_t buffer, std::int32_t whole) {
        Call(app).tell(methods.endBuffer, jlong{buffer}, jboolean{whole != 0});
    };
    player.drop_buffer = [](void *app, std::int64_t buffer) { Call(app).tell(methods.dropBuffer, jlong{buffer}); };
    return player;
}

} // namespace baander::jni
