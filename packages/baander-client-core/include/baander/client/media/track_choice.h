#pragma once

#include "baander/client/media/playback_information.h"

#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

struct AudioChoice
{
    std::string language;
    int channels = 1;
    bool commentary = false;

    friend bool operator==(const AudioChoice &, const AudioChoice &) = default;
};

/**
 * What a member chose for a series and the track of this episode it means. The server names a
 * substitute when the episode lacks the chosen one, and the choice stays as it was made.
 */
struct AudioSelection
{
    int version = 0;
    std::optional<AudioChoice> choice;
    std::string effectiveTrackKey;
    std::string source = "source";

    friend bool operator==(const AudioSelection &, const AudioSelection &) = default;
};

struct SubtitleChoice
{
    /** `track` or `off` */
    std::string mode = "off";
    std::optional<std::string> language;
    std::optional<bool> forced;
    std::optional<bool> sdh;
    std::optional<std::string> title;

    friend bool operator==(const SubtitleChoice &, const SubtitleChoice &) = default;
};

struct SubtitleSelection
{
    int version = 0;
    std::optional<SubtitleChoice> choice;
    std::string effectiveTrackKey;
    std::string source = "source";

    friend bool operator==(const SubtitleSelection &, const SubtitleSelection &) = default;
};

std::optional<AudioSelection> readAudioSelection(const Json &answer);
std::optional<SubtitleSelection> readSubtitleSelection(const Json &answer);

/**
 * The track to play: the server's pick, else the first default track, else the first one. A commentary
 * is played only when the member chose commentaries. Null when no track is left.
 */
const AudioTrack *chosenTrack(const std::vector<AudioTrack> &tracks, const AudioSelection &selection);
/** Null for no subtitles. */
const SubtitleTrack *chosenTrack(const std::vector<SubtitleTrack> &tracks, const SubtitleSelection &selection);

/**
 * The track that plays a disc's logical stream. The stream number is the track's place in the list when
 * the disc declares every stream; a track of another language there means the list skips an undeclared
 * stream, so the stream is counted among the tracks of its own language. A disc's subtitles are embedded.
 */
const AudioTrack *discTrack(const std::vector<AudioTrack> &tracks, int stream, std::string_view language);
const SubtitleTrack *discTrack(const std::vector<SubtitleTrack> &tracks, int stream, std::string_view language);

} // namespace baander::client
