#include "baander/client/media/track_choice.h"

#include "baander/client/api/fetch.h"
#include "baander/client/media/language.h"

#include <algorithm>

namespace baander::client {

namespace {

template<class Selection>
std::optional<Selection> readSelection(const Json &data)
{
    if (!data["version"].isInteger() || !data.contains("effectiveTrackKey")) return std::nullopt;
    Selection selection;
    selection.version = intOf(data["version"]);
    selection.effectiveTrackKey = data["effectiveTrackKey"].string();
    selection.source = data["source"].maybeString().value_or(selection.source);
    return selection;
}

template<class Track>
const Track *discStream(const std::vector<const Track *> &tracks, int stream, std::string_view language)
{
    if (stream < 0) return nullptr;
    const auto place = static_cast<std::size_t>(stream);
    const Track *placed = place < tracks.size() ? tracks[place] : nullptr;
    const std::string_view wanted = languageOf(language);
    if (wanted.empty()) return placed;
    if (placed != nullptr) {
        const std::string_view found = languageOf(placed->language);
        if (found == wanted || found.empty()) return placed;
    }
    const Track *closest = nullptr;
    for (std::size_t i = 0; i < tracks.size(); ++i) {
        if (languageOf(tracks[i]->language) != wanted) continue;
        closest = tracks[i];
        if (i >= place) break;
    }
    return closest != nullptr ? closest : placed;
}

} // namespace

std::optional<AudioSelection> readAudioSelection(const Json &answer)
{
    const Json &data = answer["data"];
    auto selection = readSelection<AudioSelection>(data);
    if (const Json &choice = data["choice"]; selection && choice.isObject()) {
        selection->choice = AudioChoice{
            .language = choice["language"].string(),
            .channels = static_cast<int>(choice["channels"].integer(1)),
            .commentary = choice["commentary"].boolean(),
        };
    }
    return selection;
}

std::optional<SubtitleSelection> readSubtitleSelection(const Json &answer)
{
    const Json &data = answer["data"];
    auto selection = readSelection<SubtitleSelection>(data);
    if (const Json &choice = data["choice"]; selection && choice.isObject()) {
        selection->choice = SubtitleChoice{
            .mode = choice["mode"].maybeString().value_or("off"),
            .language = choice["language"].maybeString(),
            .forced = choice["forced"].maybeBoolean(),
            .sdh = choice["sdh"].maybeBoolean(),
            .title = choice["title"].maybeString(),
        };
    }
    return selection;
}

const AudioTrack *chosenTrack(const std::vector<AudioTrack> &tracks, const AudioSelection &selection)
{
    const bool commentaries = selection.choice && selection.choice->commentary;
    const AudioTrack *first = nullptr;
    const AudioTrack *firstDefault = nullptr;
    for (const AudioTrack &track : tracks) {
        if (track.isCommentary && !commentaries) continue;
        if (!selection.effectiveTrackKey.empty() && track.key == selection.effectiveTrackKey) return &track;
        if (first == nullptr) first = &track;
        if (firstDefault == nullptr && track.isDefault) firstDefault = &track;
    }
    return firstDefault != nullptr ? firstDefault : first;
}

const SubtitleTrack *chosenTrack(const std::vector<SubtitleTrack> &tracks, const SubtitleSelection &selection)
{
    if (selection.effectiveTrackKey.empty()) return nullptr;
    const auto track = std::ranges::find(tracks, selection.effectiveTrackKey, &SubtitleTrack::key);
    return track == tracks.end() ? nullptr : &*track;
}

const AudioTrack *discTrack(const std::vector<AudioTrack> &tracks, int stream, std::string_view language)
{
    std::vector<const AudioTrack *> all;
    for (const AudioTrack &track : tracks) all.push_back(&track);
    return discStream(all, stream, language);
}

const SubtitleTrack *discTrack(const std::vector<SubtitleTrack> &tracks, int stream, std::string_view language)
{
    std::vector<const SubtitleTrack *> embedded;
    for (const SubtitleTrack &track : tracks) {
        if (track.sourceKind == "embedded") embedded.push_back(&track);
    }
    return discStream(embedded, stream, language);
}

} // namespace baander::client
