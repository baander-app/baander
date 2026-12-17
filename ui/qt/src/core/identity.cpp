#include "core/identity.h"

#include <QCoreApplication>

namespace baander::core::identity {

void apply()
{
    QCoreApplication::setApplicationName(applicationName.toString());
}

} // namespace baander::core::identity
