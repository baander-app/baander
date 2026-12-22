#include "app/desktop_image_provider.h"

#include "core/api_client.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_image_source.h"

#include <QByteArray>
#include <QSize>

#include <algorithm>

namespace baander::app {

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
    , cache_(32 * 1024)
{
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
    request.path = source;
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
    QImage image;
    if (!image.loadFromData(body)) return response->complete({}, QStringLiteral("The image data could not be decoded."));
    if (requestedSize.width() > 0 && requestedSize.height() > 0
            && (image.width() > requestedSize.width() || image.height() > requestedSize.height())) {
        image = image.scaled(requestedSize, Qt::KeepAspectRatio, Qt::SmoothTransformation);
    }
    cache_.insert(cacheKey, new QImage(image), std::max<qsizetype>(1, image.sizeInBytes() / 1024));
    response->complete(image, {});
}

} // namespace baander::app
