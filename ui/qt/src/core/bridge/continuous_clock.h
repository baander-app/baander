#pragma once

#include <QtTypes>

namespace baander::core {

/** Milliseconds on a clock that also runs while the computer sleeps, unlike QElapsedTimer's. */
qint64 continuousMilliseconds();

} // namespace baander::core
