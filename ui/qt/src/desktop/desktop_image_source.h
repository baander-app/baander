#pragma once

#include <QString>
#include <QVariant>

namespace baander::desktop {

/**
 * Rewrites the address of a picture that needs the member's credentials to an `image://desktop/...`
 * source that DesktopImageProvider fetches with them. Other strings are returned unchanged.
 */
QString desktopImageSource(const QString &value);

/** Applies desktopImageSource() to every string in a JSON-like variant tree. */
QVariant desktopImageVariant(const QVariant &value);

/** Decodes the provider id produced by desktopImageSource(). */
QString decodeDesktopImageId(const QString &id);

} // namespace baander::desktop
