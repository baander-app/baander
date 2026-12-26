#include "app/desktop_image_provider.h"

#include "core/api_client.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_image_source.h"

#include "baander/client/library/images.h"
#include "core/bridge/convert.h"

#include <QBuffer>
#include <QByteArray>
#include <QImageReader>
#include <QSize>
#include <QThread>
#include <QtMath>

#include <algorithm>

namespace baander::app {

namespace {

struct Decoded
{
    /** Just large enough to cover what was asked for, in a format that needs no conversion for the graphics card. */
    QImage image;
    /** The size that the server gave. */
    QSize given;
};

Decoded decode(const QByteArray &body, const QSize &wanted)
{
    QBuffer buffer;
    buffer.setData(body);
    buffer.open(QIODevice::ReadOnly);
    QImageReader reader(&buffer);
    Decoded result{.given = reader.size()};
    if (!wanted.isEmpty() && result.given.isValid()) {
        const QSize covering = result.given.scaled(wanted, Qt::KeepAspectRatioByExpanding);
        // Decoders of JPEG and WebP then leave out what is not needed.
        if (covering.width() < result.given.width()) reader.setScaledSize(covering);
    }
    const QImage image = reader.read();
    if (!image.isNull()) {
        result.image = image.convertToFormat(image.hasAlphaChannel() ? QImage::Format_ARGB32_Premultiplied : QImage::Format_RGB32);
    }
    return result;
}

QString addressFor(const QString &source, int pixels)
{
    return core::toQt(client::sizedImage(core::toCore(source), pixels));
}

} // namespace

void DesktopImageResponse::complete(const QImage &image, const QString &error)
{
    image_ = image;
    error_ = error;
    // The engine connects to the response after it was made, on the thread that this call goes to.
    QMetaObject::invokeMethod(this, &QQuickImageResponse::finished, Qt::QueuedConnection);
}

QQuickTextureFactory *DesktopImageResponse::textureFactory() const
{
    if (image_.isNull()) return nullptr;
    return QQuickTextureFactory::textureFactoryForImage(image_);
}

DesktopImageProvider::DesktopImageProvider(baander::desktop::DesktopAuthController *auth)
    : auth_(auth)
    // A page of covers on a 4K screen at 200 % takes about 36 MB.
    , cache_(64 * 1024)
{
    decoders_.setMaxThreadCount(std::clamp(QThread::idealThreadCount() / 2, 1, 4));
}

QQuickImageResponse *DesktopImageProvider::requestImageResponse(const QString &id, const QSize &requestedSize)
{
    auto *response = new DesktopImageResponse;
    const QString source = baander::desktop::decodeDesktopImageId(id);
    const Wanted wanted{source, requestedSize, QStringLiteral("%1|%2x%3").arg(source).arg(requestedSize.width()).arg(requestedSize.height())};
    QMetaObject::invokeMethod(&applicationThread_, [this, response, wanted] { load(response, wanted); }, Qt::QueuedConnection);
    return response;
}

void DesktopImageProvider::load(DesktopImageResponse *response, const Wanted &wanted)
{
    if (response->isCancelled()) return response->complete({}, {});
    if (wanted.source.isEmpty()) return response->complete({}, QStringLiteral("Unknown desktop image source."));
    if (const QImage *cached = cache_.object(wanted.cacheKey)) return response->complete(*cached, {});
    fetch(response, wanted, std::max(wanted.size.width(), wanted.size.height()));
}

void DesktopImageProvider::fetch(DesktopImageResponse *response, const Wanted &wanted, int pixels)
{
    auto *api = auth_ ? auth_->apiClient() : nullptr;
    if (api == nullptr) return response->complete({}, QStringLiteral("No desktop API client is available."));

    baander::core::ApiRequest request;
    request.path = addressFor(wanted.source, pixels);
    request.headers = {{QByteArrayLiteral("Accept"), QByteArrayLiteral("image/*")}};
    api->send(request, [this, provider = QPointer(&applicationThread_), response, wanted, pixels](const baander::core::ApiResponse &answer) {
        if (!provider) return response->complete({}, {});
        if (!answer.ok) return response->complete({}, answer.error);
        receive(response, wanted, pixels, answer.body);
    });
}

void DesktopImageProvider::receive(DesktopImageResponse *response, const Wanted &wanted, int pixels, const QByteArray &body)
{
    if (response->isCancelled()) return response->complete({}, {});
    decoders_.start([this, response, wanted, pixels, body] {
        const Decoded result = response->isCancelled() ? Decoded() : decode(body, wanted.size);
        QMetaObject::invokeMethod(&applicationThread_, [this, response, wanted, pixels, result] {
            if (response->isCancelled()) return response->complete({}, {});
            if (result.image.isNull()) return response->complete({}, QStringLiteral("The image data could not be decoded."));
            // The server's sizes are widths, so a wide picture can be too low. One narrower than asked for has no larger size.
            const QSize given = result.given;
            if (given.width() >= pixels && given.height() < wanted.size.height()) {
                const int wider = qCeil(double(wanted.size.height()) * given.width() / given.height());
                if (addressFor(wanted.source, wider) != addressFor(wanted.source, pixels)) return fetch(response, wanted, wider);
            }
            cache_.insert(wanted.cacheKey, new QImage(result.image), std::max<qsizetype>(1, result.image.sizeInBytes() / 1024));
            response->complete(result.image, {});
        }, Qt::QueuedConnection);
    });
}

} // namespace baander::app
