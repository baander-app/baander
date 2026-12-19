#pragma once

#include <QCache>
#include <QImage>
#include <QQuickImageProvider>
#include <QString>

#include <memory>

namespace baander::desktop {
class DesktopAuthController;
}

namespace baander::app {

/** One asynchronous authenticated image request. */
class DesktopImageResponse : public QQuickImageResponse
{
    Q_OBJECT

public:
    DesktopImageResponse();

    void complete(const QImage &image, const QString &error);
    bool isCancelled() const { return cancelled_; }

    QQuickTextureFactory *textureFactory() const override;
    QString errorString() const override;
    void cancel() override;

private:
    QImage image_;
    QString error_;
    bool cancelled_ = false;
};

/**
 * Serves `image://desktop/{base64url}` through the signed-in desktop session's
 * ApiClient, so protected cover art and stills carry the same DPoP token and
 * refresh handling as JSON requests.
 */
class DesktopImageProvider : public QQuickAsyncImageProvider
{
public:
    explicit DesktopImageProvider(baander::desktop::DesktopAuthController *auth);

    QQuickImageResponse *requestImageResponse(const QString &id, const QSize &requestedSize) override;

private:
    baander::desktop::DesktopAuthController *auth_ = nullptr;
    std::shared_ptr<QCache<QString, QImage>> cache_;
};

} // namespace baander::app
