#pragma once

#include <QString>

namespace baander::core {

/** The system's text for a code of GetLastError() or of a function that returns one. */
QString winErrorText(unsigned long code);

} // namespace baander::core
