#include "name_letters.h"

#include "baander/client/base/text.h"
#include "core/bridge/convert.h"

namespace baander::core {

QString NameLetters::initialOf(const QString &name) const
{
    return toQt(client::initialOf(toCore(name)));
}

QString NameLetters::indexLetterOf(const QString &name) const
{
    return toQt(client::indexLetterOf(toCore(name)));
}

} // namespace baander::core
