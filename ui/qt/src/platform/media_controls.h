#pragma once

#include <QObject>

#include <memory>

namespace baander::platform {

class MediaPlayer;

/**
 * Shows a player in the operating system's media panel and carries out what the panel and the
 * media keys ask of it, for as long as the object lives.
 */
class MediaControls : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

signals:
    /** The panel asks for the application's window, or for its end. */
    void showRequested();
    void quitRequested();
};

/**
 * MPRIS on Linux, SystemMediaTransportControls on Windows and MPNowPlayingInfoCenter on macOS. Null
 * in a build without Qt D-Bus or the C++/WinRT headers.
 */
std::unique_ptr<MediaControls> createMediaControls(MediaPlayer *player);

} // namespace baander::platform
