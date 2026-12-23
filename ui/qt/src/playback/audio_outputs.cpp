#include "playback/audio_outputs.h"

#include "core/bridge/convert.h"

namespace baander::playback {

AudioOutputs::AudioOutputs(AudioSettings *settings, QObject *parent)
    : QObject(parent)
    , outputs_(settings->coreSettings())
{
    scope_.connect(outputs_.availableChanged, [this] { emit availableChanged(); });
    scope_.connect(outputs_.selectedChanged, [this] { emit selectedChanged(); });
    scope_.connect(outputs_.deviceIdChanged, [this] { emit deviceIdChanged(); });
    scope_.connect(outputs_.lost, [this](const std::string &label) { emit lost(core::toQt(label)); });
    scope_.connect(outputs_.returned, [this](const std::string &label) { emit returned(core::toQt(label)); });
}

void AudioOutputs::setDeviceId(const QString &deviceId)
{
    outputs_.setDeviceId(core::toCore(deviceId));
}

QVariantList AudioOutputs::available() const
{
    QVariantList list;
    for (const auto &[name, label] : outputs_.available()) {
        list.append(QVariantMap{{QStringLiteral("name"), core::toQt(name)}, {QStringLiteral("label"), core::toQt(label)}});
    }
    return list;
}

QString AudioOutputs::selected() const
{
    return core::toQt(outputs_.selected().name);
}

QString AudioOutputs::selectedLabel() const
{
    return core::toQt(outputs_.selected().label);
}

QString AudioOutputs::deviceId() const
{
    return core::toQt(outputs_.deviceId());
}

void AudioOutputs::select(const QString &name)
{
    outputs_.select(core::toCore(name));
}

} // namespace baander::playback
