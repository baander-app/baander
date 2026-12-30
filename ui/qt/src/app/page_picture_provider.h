#pragma once

#include "desktop/client_names.h"

#include <QObject>
#include <QQuickImageProvider>
#include <QThreadPool>

#include <functional>

namespace baander::app {

/**
 * Serves `image://pages/{issue}/{page}/{width}/{colours}/{marks}` for the open reader. The client core holds the pictures
 * of the pages near the shown one as the server sent them, so nothing is asked of the server here and nothing is kept: a
 * picture is decoded, on a thread of the provider, for the size that it is shown in.
 *
 * `colours` is the paper that the page is shown on, as a matrix of three rows with the shares of red, green, blue and
 * white, twelve numbers with commas between them. Without it, or with `-`, the page stays as it is printed.
 *
 * `marks` are the highlights, with `_` between them. Each is its colour as `aarrggbb` and then left, top, width and height
 * of each of its lines in ten-thousandths of the page, with commas between them. They multiply the page as ink does, so
 * that its text keeps its contrast. Qt Quick has no such blend mode for an item over the picture.
 */
class PagePictureProvider : public QQuickAsyncImageProvider
{
public:
    /** `client` is asked on the thread that this is made on, for each picture, and may give null. */
    explicit PagePictureProvider(std::function<const baander::desktop::ClientNames *()> client);

    QQuickImageResponse *requestImageResponse(const QString &id, const QSize &requestedSize) override;

private:
    std::function<const baander::desktop::ClientNames *()> client_;
    /** Runs what the engine's thread asks for on the thread that this was made on, and nothing once the provider is gone. */
    QObject clientThread_;
    /** Goes first, which waits for the decoders. */
    QThreadPool decoders_;
};

} // namespace baander::app
