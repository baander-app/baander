#pragma once

#include <QString>
#include <QStringList>
#include <QVariantMap>

namespace baander::platform {

/**
 * The buttons in a window's title bar as `left` and `right`, lists of `minimize`, `maximize` and `close` from left to
 * right. In KDE, which `currentDesktop` (`XDG_CURRENT_DESKTOP`) names, they are those of the window manager: the first
 * of its `configFiles` that sets a side counts.
 */
QVariantMap windowButtons(const QString &currentDesktop, const QStringList &configFiles);

} // namespace baander::platform
