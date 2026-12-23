#include "baander/client/settings/preferences.h"

#include "baander/client/media/music_preferences.h"

namespace baander::client {

Json completeAudioSettings(const Json &payload)
{
    return AudioPreferences::fromPayload(payload).toPayload();
}

Json completePlayerSettings(const Json &payload)
{
    Json settings = PlayerPreferences().toPayload();
    settings.set("replayGainEnabled", false).set("replayGainMode", "track").set("replayGainPreAmp", 0);
    for (const auto &[name, value] : payload.members()) {
        if (settings.contains(name) && !value.isNull()) settings.set(name, value);
    }
    return settings;
}

} // namespace baander::client
