#include "platform/media_controls.h"

namespace baander::platform {

std::unique_ptr<MediaControls> createMediaControls(MediaPlayer *)
{
    return nullptr;
}

} // namespace baander::platform
