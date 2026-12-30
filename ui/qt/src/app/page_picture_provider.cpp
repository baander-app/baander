#include "app/page_picture_provider.h"

#include "core/bridge/convert.h"

#include <QBuffer>
#include <QImageReader>
#include <QSize>
#include <QStringList>
#include <QUrl>

#include <algorithm>
#include <array>
#include <atomic>
#include <cmath>
#include <memory>
#include <optional>
#include <span>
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

/** The twelve numbers of the address in steps of 1/4096. */
using ColourMatrix = std::array<int, 12>;
constexpr int kColourShift = 12;

std::optional<ColourMatrix> colourMatrixOf(const QString &address)
{
    const QStringList numbers = address.split(u',');
    ColourMatrix matrix{};
    if (numbers.size() != std::ssize(matrix)) return std::nullopt;
    for (std::size_t at = 0; at < matrix.size(); ++at) {
        bool isNumber = false;
        const double share = numbers[static_cast<qsizetype>(at)].toDouble(&isNumber);
        // Beyond this the sum of a row could leave the range of an int.
        if (!isNumber || std::abs(share) > 16) return std::nullopt;
        matrix[at] = static_cast<int>(std::lround(share * (1 << kColourShift)));
    }
    return matrix;
}

/** `image` has the format RGB32. */
void colour(QImage &image, const ColourMatrix &matrix)
{
    const auto channel = [&matrix](std::size_t row, int red, int green, int blue) {
        const int sum = matrix[row] * red + matrix[row + 1] * green + matrix[row + 2] * blue + matrix[row + 3] * 255;
        return std::clamp((sum + (1 << (kColourShift - 1))) >> kColourShift, 0, 255);
    };
    for (int y = 0; y < image.height(); ++y) {
        auto *const line = reinterpret_cast<QRgb *>(image.scanLine(y));
        for (QRgb &pixel : std::span(line, static_cast<std::size_t>(image.width()))) {
            const int red = qRed(pixel);
            const int green = qGreen(pixel);
            const int blue = qBlue(pixel);
            pixel = qRgb(channel(0, red, green, blue), channel(4, red, green, blue), channel(8, red, green, blue));
        }
    }
}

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
        const bool coloured = parts.size() == 4;
        const std::optional<ColourMatrix> colours = coloured ? colourMatrixOf(parts[3]) : std::nullopt;
        if (client != nullptr && (coloured ? colours.has_value() : parts.size() == 3) && !*response->cancelled()) {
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
        decoders_.start([response, bytes, requestedSize, colours] {
            QImage image = *response->cancelled() ? QImage() : decoded(bytes, requestedSize);
            if (colours && !image.isNull()) colour(image, *colours);
            response->complete(image, image.isNull() ? QStringLiteral("The picture of the page could not be decoded.") : QString());
        });
    }, Qt::QueuedConnection);
    return response;
}

} // namespace baander::app
