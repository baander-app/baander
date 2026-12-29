#pragma once

#include "playback/sample_tap.h"

#include "baander/client/media/sound_stage.h"

#include <QString>
#include <QStringList>

#include <cstdint>
#include <memory>
#include <vector>

namespace baander::playback {

/** What the songs that one mpv instance plays one after another have in common. */
class SoundLine
{
public:
    SoundLine();
    ~SoundLine();
    SoundLine(const SoundLine &) = delete;
    SoundLine &operator=(const SoundLine &) = delete;

    /** Listens to the song that plays, and to those that follow it, before their sound is processed. None ends that. */
    void setTap(SampleTap tap);

private:
    friend struct SoundFilter;

    struct State;
    std::unique_ptr<State> state_;
};

/**
 * The sound of one playlist entry of mpv. The entry names the filter `baander_sound` of the client's FFmpeg, which runs
 * the client core's sound chain on the thread where mpv filters.
 */
class EntrySound
{
public:
    EntrySound(std::shared_ptr<SoundLine> line, std::vector<client::SoundStage> stages);
    /** An entry that mpv opens later plays unprocessed. One that plays keeps its sound. */
    ~EntrySound();
    EntrySound(EntrySound &&other) noexcept;
    EntrySound &operator=(EntrySound &&other) noexcept;

    /** For mpv's `af`. It stays the same when the sound changes. */
    QString mpvAudioFilter() const;
    /** The running chain fades to it. */
    void set(std::vector<client::SoundStage> stages);

private:
    struct Shared;
    friend struct SoundFilter;

    std::int64_t key_ = 0;
    std::shared_ptr<Shared> shared_;
};

/** What each stage does, for a person who wants to see how the sound is made. */
QStringList describeSound(const std::vector<client::SoundStage> &stages);

} // namespace baander::playback
