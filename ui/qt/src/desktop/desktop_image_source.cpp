#include "desktop/desktop_image_source.h"

#include <QByteArray>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

namespace baander::desktop {

namespace {

constexpr auto kProviderPrefix = "image://desktop/";

bool isImagePath(const QString &path)
{
    return path.startsWith(QStringLiteral("/api/images/"))
        || (path.startsWith(QStringLiteral("/api/videos/")) && path.endsWith(QStringLiteral("/timeline-preview")));
}

bool isImageEndpoint(const QString &value)
{
    if (!value.startsWith(QLatin1Char('/')) && !value.startsWith(QStringLiteral("http://"))
        && !value.startsWith(QStringLiteral("https://"))) {
        return false;
    }
    if (!value.contains(QStringLiteral("/api/"))) return false;
    const QUrl url(value);
    return url.isValid() && isImagePath(url.path());
}

} // namespace

QString desktopImageSource(const QString &value)
{
    if (value.isEmpty() || value.startsWith(QLatin1String(kProviderPrefix))) return value;
    if (!isImageEndpoint(value)) return value;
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

QVariant desktopImageVariant(const QVariant &value)
{
    if (value.typeId() == QMetaType::QVariantMap || value.typeId() == QMetaType::QVariantHash) {
        const QVariantMap source = value.toMap();
        QVariantMap result;
        for (auto it = source.cbegin(); it != source.cend(); ++it) {
            result.insert(it.key(), desktopImageVariant(it.value()));
        }
        return result;
    }
    if (value.typeId() == QMetaType::QVariantList) {
        const QVariantList source = value.toList();
        QVariantList result;
        result.reserve(source.size());
        for (const QVariant &entry : source) result.append(desktopImageVariant(entry));
        return result;
    }
    if (value.typeId() == QMetaType::QString) {
        return desktopImageSource(value.toString());
    }
    return value;
}

} // namespace baander::desktop
