#include "desktop/desktop_image_source.h"

#include "baander/client/library/images.h"
#include "core/bridge/convert.h"

#include <QByteArray>

namespace baander::desktop {

namespace {

constexpr auto kProviderPrefix = "image://desktop/";

} // namespace

QString desktopImageSource(const QString &value)
{
    if (!client::isMemberImage(core::toCore(value))) return value;
    const QByteArray encoded = value.toUtf8().toBase64(
        QByteArray::Base64UrlEncoding | QByteArray::OmitTrailingEquals);
    return QLatin1String(kProviderPrefix) + QString::fromLatin1(encoded);
}

QString decodeDesktopImageId(const QString &id)
{
    if (id.isEmpty()) return {};
    const QByteArray bytes = QByteArray::fromBase64(
        id.toLatin1(), QByteArray::Base64UrlEncoding | QByteArray::AbortOnBase64DecodingErrors);
    if (bytes.isEmpty()) return {};
    return QString::fromUtf8(bytes);
}

} // namespace baander::desktop
