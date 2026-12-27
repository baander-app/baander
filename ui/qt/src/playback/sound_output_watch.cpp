#include "playback/sound_output_watch.h"

#include <QVariantList>
#include <QVariantMap>

#include <algorithm>
#include <utility>

namespace baander::playback {

namespace {

const QString kCurrentOutput = QStringLiteral("current-ao");
const QString kDevices = QStringLiteral("audio-device-list");
const QString kSilentOutput = QStringLiteral("null");

QStringList namesOf(const QVariant &devices)
{
    QStringList names;
    for (const QVariant &device : devices.toList()) names.append(device.toMap().value(QStringLiteral("name")).toString());
    return names;
}

/** mpv names a device `pipewire/<node>`, and the default one of an output `pipewire`. */
bool offers(const QStringList &devices, const QString &output)
{
    return std::ranges::any_of(devices, [&output](const QString &name) { return name.section(u'/', 0, 0) == output; });
}

} // namespace

SoundOutputWatch::SoundOutputWatch(std::chrono::milliseconds pause, QObject *parent)
    : QObject(parent)
{
    retry_.setInterval(pause);
    connect(&retry_, &QTimer::timeout, this, &SoundOutputWatch::tryAgain);
}

void SoundOutputWatch::follow(MediaBackend *backend, const QString &ao)
{
    backend_ = backend;
    watches_ = backend != nullptr && ao != kSilentOutput;
    if (!watches_) return;
    backend->observeProperty(kCurrentOutput);
    backend->observeProperty(kDevices);
    connect(backend, &MediaBackend::pauseChanged, this, [this](bool paused) {
        if (lost_ && !paused) tryAgain();
    });
}

void SoundOutputWatch::start()
{
    active_ = watches_;
}

void SoundOutputWatch::stop()
{
    active_ = false;
    lost_ = false;
    output_.clear();
    retry_.stop();
}

void SoundOutputWatch::propertyChanged(const QString &name, const QVariant &value)
{
    if (name == kDevices) {
        const QStringList before = std::exchange(devices_, namesOf(value));
        if (!active_) return;
        // An output whose last device has gone takes no more sound, and the film would stand still with it. The list
        // can stay behind after the sound service was started again, so only its change says something.
        const bool leaves = !output_.isEmpty() && offers(before, output_) && !offers(devices_, output_);
        const bool grows = lost_ && std::ranges::any_of(devices_, [&before](const QString &device) { return !before.contains(device); });
        if (leaves || grows) reload();
    } else if (name == kCurrentOutput && active_) {
        const QString output = value.toString();
        // Between two outputs there is none.
        if (output.isEmpty()) return;
        if (output != kSilentOutput) output_ = output;
        setLost(output == kSilentOutput);
    }
}

void SoundOutputWatch::setLost(bool lost)
{
    if (lost_ == lost) return;
    lost_ = lost;
    if (lost) {
        output_.clear();
        retry_.start();
    } else {
        retry_.stop();
    }
    emit lostChanged(lost);
}

void SoundOutputWatch::tryAgain()
{
    // Nobody misses the sound of a paused film, which can stay so for days.
    if (backend_ != nullptr && !backend_->isPaused()) reload();
}

void SoundOutputWatch::reload()
{
    if (backend_ != nullptr) backend_->command({QStringLiteral("ao-reload")});
}

} // namespace baander::playback
