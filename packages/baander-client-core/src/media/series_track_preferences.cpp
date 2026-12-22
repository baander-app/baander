#include "baander/client/media/series_track_preferences.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <memory>
#include <utility>

namespace baander::client {

const SeriesTrackPreferences::Resource<AudioSelection> SeriesTrackPreferences::kAudio{
    "/api/user/audio-track-preferences", readAudioSelection, &SeriesTrackPreferences::audio_};
const SeriesTrackPreferences::Resource<SubtitleSelection> SeriesTrackPreferences::kSubtitle{
    "/api/user/subtitle-preferences", readSubtitleSelection, &SeriesTrackPreferences::subtitle_};

void SeriesTrackPreferences::watch(std::string videoId, std::string episodeId)
{
    videoId_ = std::move(videoId);
    episodeId_ = std::move(episodeId);
    ++title_;
    audio_ = {};
    subtitle_ = {};
}

std::string SeriesTrackPreferences::query() const
{
    return Query{{"videoId", videoId_}}.addPresent("episodeId", episodeId_).appendedTo("");
}

template<class Selection>
void SeriesTrackPreferences::read(const Resource<Selection> &resource, const std::string &query, std::uint64_t title,
                                  std::function<void(const std::expected<Selection, Failure> &)> done)
{
    fetch(loop_, api_, getRequest(resource.path + query), resource.read,
          scope_.callback([this, &resource, title, done = std::move(done)](const std::expected<Selection, Failure> &selection) {
              if (selection && title == title_) this->*resource.selection = *selection;
              done(selection);
          }));
}

void SeriesTrackPreferences::load(Done done)
{
    struct State
    {
        int missing = 2;
        std::expected<void, Failure> result;
        Done done;
    };
    const auto state = std::make_shared<State>();
    state->done = std::move(done);
    const auto readOne = [state](const auto &selection) {
        if (!selection && state->result) state->result = std::unexpected(selection.error());
        if (--state->missing == 0) state->done(state->result);
    };
    read<AudioSelection>(kAudio, query(), title_, readOne);
    read<SubtitleSelection>(kSubtitle, query(), title_, readOne);
}

void SeriesTrackPreferences::saveAudio(std::string_view trackKey, Done done)
{
    save(kAudio, trackKey, std::move(done));
}

void SeriesTrackPreferences::saveSubtitle(std::string_view trackKey, Done done)
{
    save(kSubtitle, trackKey.empty() ? Json() : Json(trackKey), std::move(done));
}

template<class Selection>
void SeriesTrackPreferences::save(const Resource<Selection> &resource, Json trackKey, Done done)
{
    ++pendingSaves_;
    put(resource, {.query = query(), .title = title_, .trackKey = std::move(trackKey), .done = std::move(done)},
        (this->*resource.selection).version);
}

template<class Selection>
void SeriesTrackPreferences::put(const Resource<Selection> &resource, Save save, int version)
{
    const Json body = Json::object({{"trackKey", save.trackKey}, {"expectedVersion", version}});
    ApiRequest request = jsonRequest("PUT", std::string(resource.path) + "/series" + save.query, body);
    fetch(loop_, api_, std::move(request), resource.read,
          scope_.callback([this, &resource, save = std::move(save)](const std::expected<Selection, Failure> &saved) mutable {
              if (saved) {
                  if (save.title == title_) this->*resource.selection = *saved;
                  return finish(save.done, {});
              }
              if (saved.error().status != 409 || save.repeated) return finish(save.done, std::unexpected(saved.error()));
              save.repeated = true;
              const std::string query = save.query;
              const std::uint64_t title = save.title;
              read<Selection>(resource, query, title, [this, &resource, save = std::move(save)](const std::expected<Selection, Failure> &present) {
                  if (!present) return finish(save.done, std::unexpected(present.error()));
                  put(resource, save, present->version);
              });
          }));
}

void SeriesTrackPreferences::finish(const Done &done, const std::expected<void, Failure> &result)
{
    --pendingSaves_;
    // Both `done` and a waiter may start another save or destroy this.
    auto tellWaiters = scope_.callback([this] {
        if (pendingSaves_ > 0) return;
        for (const auto &waiter : std::exchange(idleWaiters_, {})) waiter();
    });
    done(result);
    tellWaiters();
}

void SeriesTrackPreferences::whenIdle(std::function<void()> callback)
{
    if (pendingSaves_ == 0) return callback();
    idleWaiters_.push_back(std::move(callback));
}

} // namespace baander::client
