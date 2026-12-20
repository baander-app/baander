#include "app/desktop_image_provider.h"

#include "core/api_client.h"
#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_image_source.h"

#include <QByteArray>
#include <QPointer>
#include <QSize>
#include <QTimer>

#include <algorithm>
namespace baander::app {

DesktopImageResponse::DesktopImageResponse() = default;

void DesktopImageResponse::complete(const QImage &image, const QString &error)
{
    if (cancelled_) return;
    image_ = image;
    error_ = error;
    emit finished();
}

QQuickTextureFactory *DesktopImageResponse::textureFactory() const
{
    if (image_.isNull()) return nullptr;
    return QQuickTextureFactory::textureFactoryForImage(image_);
}

QString DesktopImageResponse::errorString() const
{
    return error_;
}

void DesktopImageResponse::cancel()
{
    cancelled_ = true;
}

DesktopImageProvider::DesktopImageProvider(baander::desktop::DesktopAuthController *auth)
    : auth_(auth)
    , cache_(std::make_shared<QCache<QString, QImage>>())
{
    cache_->setMaxCost(32 * 1024);
}

QQuickImageResponse *DesktopImageProvider::requestImageResponse(const QString &id, const QSize &requestedSize)
{
    auto *response = new DesktopImageResponse();
    const QString source = baander::desktop::decodeDesktopImageId(id);
    if (source.isEmpty()) {
        QTimer::singleShot(0, response, [response] {
            response->complete({}, QStringLiteral("Unknown desktop image source."));
        });
        return response;
    }
    const QString cacheKey = source + QLatin1Char('|')
        + QString::number(requestedSize.width()) + QLatin1Char('x')
        + QString::number(requestedSize.height());
    if (QImage *cached = cache_->object(cacheKey)) {
        const QImage image = *cached;
        QTimer::singleShot(0, response, [response, image] {
            response->complete(image, {});
        });
        return response;
    }
    auto apiClient = auth_ != nullptr ? auth_->apiClient() : nullptr;
    if (apiClient == nullptr) {
        QTimer::singleShot(0, response, [response] {
            response->complete({}, QStringLiteral("No desktop API client is available."));
        });
        return response;
    }

    QPointer<DesktopImageResponse> guard(response);
    auto cache = cache_;
    baander::core::ApiRequest request;
    request.method = QByteArrayLiteral("GET");
    request.path = source;
    request.authenticated = true;
    request.dpop = true;
    request.headers.append({QByteArrayLiteral("Accept"), QByteArrayLiteral("image/*")});
    apiClient->send(request, [guard, cache, cacheKey, requestedSize](const baander::core::ApiResponse &answer) {
        if (!guard || guard->isCancelled()) return;
        if (!answer.ok || answer.body.isEmpty()) {
            QString error = answer.error;
            if (error.isEmpty()) {
                error = QStringLiteral("Image request failed (status %1).").arg(answer.status);
            }
            guard->complete({}, error);
            return;
        }
        QImage image;
        if (!image.loadFromData(answer.body)) {
            guard->complete({}, QStringLiteral("The image data could not be decoded."));
            return;
        }
        if (requestedSize.width() > 0 && requestedSize.height() > 0
                && (image.width() > requestedSize.width() || image.height() > requestedSize.height())) {
            image = image.scaled(requestedSize, Qt::KeepAspectRatio, Qt::SmoothTransformation);
        }
        const int cost = static_cast<int>(std::max<qsizetype>(1, image.sizeInBytes() / 1024));
        if (cost < cache->maxCost()) cache->insert(cacheKey, new QImage(image), cost);
        guard->complete(image, {});
    });
    return response;
}

} // namespace baander::app
