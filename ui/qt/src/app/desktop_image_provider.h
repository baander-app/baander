#pragma once

#include <QCache>
#include <QImage>
#include <QObject>
#include <QPointer>
#include <QQuickImageProvider>
#include <QString>

#include <atomic>

namespace baander::desktop {
class DesktopAuthController;
}

namespace baander::app {

/** One image on its way. The engine deletes it after `finished`, which follows a cancellation too. */
class DesktopImageResponse : public QQuickImageResponse
{
    Q_OBJECT

public:
    void complete(const QImage &image, const QString &error);
    bool isCancelled() const { return cancelled_; }

    QQuickTextureFactory *textureFactory() const override;
    QString errorString() const override { return error_; }
    void cancel() override { cancelled_ = true; }

private:
    QImage image_;
    QString error_;
    std::atomic<bool> cancelled_ = false;
};

/**
 * Serves `image://desktop/{base64url}` through the signed-in desktop session's ApiClient, so protected
 * cover art and stills carry the same DPoP token and refresh handling as JSON requests. The engine asks
 * from a thread of its own; the session, the cache and the answers belong to the application's thread.
 */
class DesktopImageProvider : public QQuickAsyncImageProvider
{
public:
    explicit DesktopImageProvider(baander::desktop::DesktopAuthController *auth);

    QQuickImageResponse *requestImageResponse(const QString &id, const QSize &requestedSize) override;

private:
    void load(DesktopImageResponse *response, const QString &source, const QSize &requestedSize);
    void receive(DesktopImageResponse *response, const QByteArray &body, const QString &cacheKey, const QSize &requestedSize);

    QPointer<baander::desktop::DesktopAuthController> auth_;
    QCache<QString, QImage> cache_;
    /** Runs what other threads ask for on the thread the provider was made on, and nothing once it is gone. */
    QObject applicationThread_;
};

} // namespace baander::app
