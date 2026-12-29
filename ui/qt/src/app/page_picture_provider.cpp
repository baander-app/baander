#include "app/page_picture_provider.h"

#include "core/bridge/convert.h"

#include <QBuffer>
#include <QImageReader>
#include <QSize>
#include <QStringList>
#include <QUrl>

#include <atomic>
#include <memory>
#include <utility>

namespace baander::app {

namespace {

/** The engine deletes it after `finished`, which follows a cancellation too. */
class PagePictureResponse : public QQuickImageResponse
{
public:
    /** Set when the engine has no more use for the picture. */
    using Cancelled = std::shared_ptr<std::atomic<bool>>;

    /** Once, from any thread. */
    void complete(const QImage &image, const QString &error = {})
    {
        image_ = image;
        error_ = error;
        // The engine connects to the response after it was made, on the thread that this call goes to.
        QMetaObject::invokeMethod(this, &QQuickImageResponse::finished, Qt::QueuedConnection);
    }
    const Cancelled &cancelled() const { return cancelled_; }

    QQuickTextureFactory *textureFactory() const override
    {
        return image_.isNull() ? nullptr : QQuickTextureFactory::textureFactoryForImage(image_);
    }
    QString errorString() const override { return error_; }
    void cancel() override { *cancelled_ = true; }

private:
    QImage image_;
    QString error_;
    Cancelled cancelled_ = std::make_shared<std::atomic<bool>>(false);
};

/** The picture in exactly this size, whose shape is that of the page but for a part of a pixel. */
QImage decoded(const QByteArray &bytes, const QSize &size)
{
    QBuffer buffer;
    buffer.setData(bytes);
    buffer.open(QIODevice::ReadOnly);
    QImageReader reader(&buffer);
    const QImage image = reader.read();
    if (image.isNull() || size.isEmpty() || size.width() >= image.width()) return image.convertToFormat(QImage::Format_RGB32);
    return image.scaled(size, Qt::IgnoreAspectRatio, Qt::SmoothTransformation).convertToFormat(QImage::Format_RGB32);
}

} // namespace

PagePictureProvider::PagePictureProvider(std::function<const baander::desktop::ClientNames *()> client) : client_(std::move(client))
{
    decoders_.setMaxThreadCount(2);
}

QQuickImageResponse *PagePictureProvider::requestImageResponse(const QString &id, const QSize &requestedSize)
{
    auto *response = new PagePictureResponse;
    QMetaObject::invokeMethod(&clientThread_, [this, response, id, requestedSize] {
        const QStringList parts = id.split(u'/');
        QByteArray bytes;
        const baander::desktop::ClientNames *const client = client_();
        if (client != nullptr && parts.size() == 3 && !*response->cancelled()) {
            const client::Json picture = client::Json::object({
                {"issueId", core::toCore(QUrl::fromPercentEncoding(parts[0].toUtf8()))},
                {"page", parts[1].toInt()},
                {"width", parts[2].toInt()},
            });
            // The answer comes within the call.
            [[maybe_unused]] const client::Connection call = client->registry().call("reading.picture", {.parameters = picture}, [&bytes](const client::NamedOutcome &outcome) {
                if (outcome) bytes = QByteArray::fromStdString(outcome->body);
            });
        }
        if (bytes.isEmpty()) return response->complete({}, QStringLiteral("The page has gone."));
        decoders_.start([response, bytes, requestedSize] {
            const QImage image = *response->cancelled() ? QImage() : decoded(bytes, requestedSize);
            response->complete(image, image.isNull() ? QStringLiteral("The picture of the page could not be decoded.") : QString());
        });
    }, Qt::QueuedConnection);
    return response;
}

} // namespace baander::app
