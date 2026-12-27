#pragma once

#include "playback/media_backend.h"

#include <QObject>
#include <QPointer>
#include <QString>
#include <QTimer>
#include <QVariant>

#include <chrono>

namespace baander::playback {

/**
 * Brings back the sound of a film that has lost its output, for example with a headset that was unplugged or a sound
 * service that was started again. With `audio-fallback-to-null` mpv then plays into its output `null`, so that the
 * picture goes on, and opens no other one by itself.
 */
class SoundOutputWatch final : public QObject
{
    Q_OBJECT

public:
    explicit SoundOutputWatch(std::chrono::milliseconds pause = std::chrono::seconds(3), QObject *parent = nullptr);

    /** Observes the outputs of a new handle. An `ao` that is `null` by choice is no loss. */
    void follow(MediaBackend *backend, const QString &ao);
    /** A film is open. What an earlier one had lost is not known of the next. */
    void start();
    void stop();
    void propertyChanged(const QString &name, const QVariant &value);
    bool isLost() const { return lost_; }

signals:
    void lostChanged(bool lost);

private:
    void setLost(bool lost);
    void reload();
    void tryAgain();

    QPointer<MediaBackend> backend_;
    bool watches_ = false;
    bool active_ = false;
    bool lost_ = false;
    /** mpv's `current-ao` when it last had one that is heard. */
    QString output_;
    QStringList devices_;
    QTimer retry_;
};

} // namespace baander::playback
