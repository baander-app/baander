#pragma once

#include <QByteArray>

namespace baander::qualify {

/** MP4 loop for the HEVC 10-bit hardware decode probe. */
QByteArray hevc10QualificationClip();

/** MP4 loop for the AV1 hardware decode probe. */
QByteArray av1QualificationClip();

} // namespace baander::qualify
