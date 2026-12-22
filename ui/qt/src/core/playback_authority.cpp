#include "core/playback_authority.h"

#include "core/bridge/convert.h"

#include <utility>

namespace baander::core {

namespace {

client::PlaybackIntent intentToCore(const PlaybackIntent &intent)
{
    return {
        .action = intent.action,
        .media = jsonToCore(intent.media),
        .tracks = tracksToCore(intent.tracks),
        .index = intent.index,
        .value = intent.value,
        .keepState = intent.keepState,
        .title = toCore(intent.title),
        .start = intent.start,
    };
}

PlaybackIntent intentToQt(const client::PlaybackIntent &intent)
{
    return {
        .action = intent.action,
        .media = objectToQt(intent.media),
        .tracks = tracksToQt(intent.tracks),
        .index = intent.index,
        .value = intent.value,
        .keepState = intent.keepState,
        .title = toQt(intent.title),
        .start = intent.start,
    };
}

client::PlaybackAuthority::Handler handlerToCore(PlaybackAuthority::Handler handler)
{
    if (!handler) return {};
    return [handler = std::move(handler)](const client::PlaybackIntent &intent) { return handler(intentToQt(intent)); };
}

} // namespace

PlaybackAuthority::Driver::Driver(PlaybackAuthority *authority)
{
    if (authority != nullptr) driver_.emplace(authority->authority_);
}

PlaybackAuthority::PlaybackAuthority(QObject *parent)
    : QObject(parent)
{
    scope_.connect(authority_.ownerChanged, [this] { emit ownerChanged(); });
    scope_.connect(authority_.partyControlChanged, [this] { emit partyControlChanged(); });
}

void PlaybackAuthority::take(Owner owner, Handler handler)
{
    authority_.take(owner, handlerToCore(std::move(handler)));
}

void PlaybackAuthority::watch(Handler handler)
{
    authority_.watch(handlerToCore(std::move(handler)));
}

bool PlaybackAuthority::offer(const PlaybackIntent &intent)
{
    return authority_.isHeard() && authority_.offer(intentToCore(intent));
}

} // namespace baander::core
