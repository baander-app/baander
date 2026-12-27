#pragma once

#include <QCache>
#include <QImage>
#include <QObject>
#include <QQuickImageProvider>
#include <QString>
#include <QThreadPool>

#include <atomic>
#include <functional>

namespace baander::core {
class ApiClient;
}

namespace baander::app {

/** One image on its way. The engine deletes it after `finished`, which follows a cancellation too. */
class DesktopImageResponse : public QQuickImageResponse
{
    Q_OBJECT

public:
    /** Once, from any thread. */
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
 * Serves `image://desktop/{base64url}` through the ApiClient of the account in view, the desktop session's or
 * that of the active TV member, so protected cover art and stills carry the same DPoP token and refresh
 * handling as JSON requests. A picture with a requested size is asked for in the nearest size the server keeps
 * and covers that size. The engine asks from a thread of its own; the session, the cache and the answers belong
 * to the application's thread, and threads of the provider decode.
 */
class DesktopImageProvider : public QQuickAsyncImageProvider
{
public:
    /** `client` is asked on the application's thread for each picture, and gives null while nobody is signed in. */
    explicit DesktopImageProvider(std::function<baander::core::ApiClient *()> client);

    QQuickImageResponse *requestImageResponse(const QString &id, const QSize &requestedSize) override;

private:
    /** What the engine asked for. */
    struct Wanted
    {
        QString source;
        QSize size;
        QString cacheKey;
    };

    void load(DesktopImageResponse *response, const Wanted &wanted);
    /** Asks the server for the picture at least `pixels` wide. */
    void fetch(DesktopImageResponse *response, const Wanted &wanted, int pixels);
    void receive(DesktopImageResponse *response, const Wanted &wanted, int pixels, const QByteArray &body);

    std::function<baander::core::ApiClient *()> client_;
    QCache<QString, QImage> cache_;
    /** Runs what other threads ask for on the thread the provider was made on, and nothing once it is gone. */
    QObject applicationThread_;
    /** Goes first, which waits for the decoders that use the rest. */
    QThreadPool decoders_;
};

} // namespace baander::app
