#pragma once

#include "core/api_client.h"

#include <QCache>
#include <QDeadlineTimer>
#include <QHash>
#include <QImage>
#include <QObject>
#include <QPointer>
#include <QQuickImageProvider>
#include <QString>
#include <QThreadPool>

#include <atomic>
#include <chrono>
#include <functional>

namespace baander::app {

/** One image on its way. The engine deletes it after `finished`, which follows a cancellation too. */
class DesktopImageResponse : public QQuickImageResponse
{
    Q_OBJECT

public:
    /** `cancelled` is called once, on the thread that cancels. */
    explicit DesktopImageResponse(std::function<void(DesktopImageResponse *)> cancelled) : onCancel_(std::move(cancelled)) {}

    /** Once, from any thread. */
    void complete(const QImage &image, const QString &error);
    bool isCancelled() const { return cancelled_; }

    QQuickTextureFactory *textureFactory() const override;
    QString errorString() const override { return error_; }
    void cancel() override
    {
        if (!cancelled_.exchange(true)) onCancel_(this);
    }

private:
    std::function<void(DesktopImageResponse *)> onCancel_;
    QImage image_;
    QString error_;
    std::atomic<bool> cancelled_ = false;
};

/**
 * Serves `image://desktop/{base64url}` through the ApiClient of the account in view, the desktop session's or
 * that of the active TV member, so protected cover art and stills carry the same DPoP token and refresh
 * handling as JSON requests. A picture with a requested size is asked for in the nearest size the server keeps
 * and covers that size. Nothing waits for a picture: its request gives way to every other one, and one that the
 * engine cancels, because its item has gone, ends at once. One that the server has yet to make, such as the page of an issue, is
 * asked for again after the time that it names, for a minute at most. The engine asks from a thread of its own; the session, the
 * cache and the answers belong to the application's thread, and threads of the provider decode.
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
        /** Until then a picture that the server has yet to make is asked for again. */
        QDeadlineTimer patience{std::chrono::minutes(1)};
    };

    /** A request on its way to the server. */
    struct Sent
    {
        QPointer<baander::core::ApiClient> api;
        baander::core::ApiClient::RequestId id = 0;
    };

    void load(DesktopImageResponse *response, const Wanted &wanted);
    /** Ends the request of a cancelled response. One that is being decoded ends by itself. */
    void abandon(DesktopImageResponse *response);
    /** Asks the server for the picture at least `pixels` wide. */
    void fetch(DesktopImageResponse *response, const Wanted &wanted, int pixels);
    void receive(DesktopImageResponse *response, const Wanted &wanted, int pixels, const QByteArray &body);

    std::function<baander::core::ApiClient *()> client_;
    QCache<QString, QImage> cache_;
    QHash<DesktopImageResponse *, Sent> sent_;
    /** Runs what other threads ask for on the thread the provider was made on, and nothing once it is gone. */
    QObject applicationThread_;
    /** Goes first, which waits for the decoders that use the rest. */
    QThreadPool decoders_;
};

} // namespace baander::app
