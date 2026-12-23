#pragma once

#include "baander/client/media/delivery.h"

#include <QString>

namespace baander::playback {

struct DestinationCapabilities : client::DestinationCapabilities
{
    /** mpv's decoders on a TV box or a computer, with passthrough codecs and ten-bit HDR. */
    static DestinationCapabilities tvBox();
    /** The track formats mpv decodes from the file as it is. */
    static DestinationCapabilities music();
};

using DeliveryKind = client::DeliveryKind;

QString deliveryKindName(DeliveryKind kind);

} // namespace baander::playback
