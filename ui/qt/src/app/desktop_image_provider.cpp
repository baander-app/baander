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

#include <algorithm>

namespace baander::app {

namespace {

/** The picture, made just large enough to cover `wanted`, in a format that needs no conversion for the graphics card. */
QImage decoded(const QByteArray &body, const QSize &wanted)
{
    QBuffer buffer;
    buffer.setData(body);
    buffer.open(QIODevice::ReadOnly);
    QImageReader reader(&buffer);
    const QSize size = reader.size();
    if (!wanted.isEmpty() && size.isValid()) {
        const QSize covering = size.scaled(wanted, Qt::KeepAspectRatioByExpanding);
        // Decoders of JPEG and WebP then leave out what is not needed.
        if (covering.width() < size.width()) reader.setScaledSize(covering);
    }
    const QImage image = reader.read();
    if (image.isNull()) return image;
    return image.convertToFormat(image.hasAlphaChannel() ? QImage::Format_ARGB32_Premultiplied : QImage::Format_RGB32);
}

} // namespace

void DesktopImageResponse::complete(const QImage &image, const QString &error)
{
    image_ = image;
    error_ = error;
    emit finished();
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
    QMetaObject::invokeMethod(&applicationThread_, [this, response, source = baander::desktop::decodeDesktopImageId(id), requestedSize] {
        load(response, source, requestedSize);
    }, Qt::QueuedConnection);
    return response;
}

void DesktopImageProvider::load(DesktopImageResponse *response, const QString &source, const QSize &requestedSize)
{
    if (response->isCancelled()) return response->complete({}, {});
    if (source.isEmpty()) return response->complete({}, QStringLiteral("Unknown desktop image source."));
    const QString cacheKey = QStringLiteral("%1|%2x%3").arg(source).arg(requestedSize.width()).arg(requestedSize.height());
    if (const QImage *cached = cache_.object(cacheKey)) return response->complete(*cached, {});
    auto *api = auth_ ? auth_->apiClient() : nullptr;
    if (api == nullptr) return response->complete({}, QStringLiteral("No desktop API client is available."));

    baander::core::ApiRequest request;
    request.path = core::toQt(client::sizedImage(core::toCore(source), std::max(requestedSize.width(), requestedSize.height())));
    request.headers = {{QByteArrayLiteral("Accept"), QByteArrayLiteral("image/*")}};
    api->send(request, [this, provider = QPointer(&applicationThread_), response, cacheKey, requestedSize](const baander::core::ApiResponse &answer) {
        if (!provider) return response->complete({}, {});
        if (!answer.ok) return response->complete({}, answer.error);
        receive(response, answer.body, cacheKey, requestedSize);
    });
}

void DesktopImageProvider::receive(DesktopImageResponse *response, const QByteArray &body, const QString &cacheKey,
                                   const QSize &requestedSize)
{
    if (response->isCancelled()) return response->complete({}, {});
    decoders_.start([this, response, body, cacheKey, requestedSize] {
        const QImage image = response->isCancelled() ? QImage() : decoded(body, requestedSize);
        QMetaObject::invokeMethod(&applicationThread_, [this, response, image, cacheKey] {
            if (image.isNull()) {
                return response->complete({}, response->isCancelled() ? QString() : QStringLiteral("The image data could not be decoded."));
            }
            cache_.insert(cacheKey, new QImage(image), std::max<qsizetype>(1, image.sizeInBytes() / 1024));
            response->complete(image, {});
        }, Qt::QueuedConnection);
    });
}

} // namespace baander::app
