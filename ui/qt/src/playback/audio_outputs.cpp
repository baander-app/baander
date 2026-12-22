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

void AudioOutputs::setApiClient(core::ApiClient *api)
{
    disconnect(apiDestroyed_);
    outputs_.setApiClient(api == nullptr ? nullptr : &api->coreClient());
    if (api != nullptr) apiDestroyed_ = connect(api, &QObject::destroyed, this, [this] { outputs_.setApiClient(nullptr); });
}

void AudioOutputs::setDeviceId(const QString &deviceId)
{
    outputs_.setDeviceId(core::toCore(deviceId));
}

void AudioOutputs::restore(const QJsonObject &state)
{
    outputs_.restore(core::jsonToCore(state));
}

QJsonObject AudioOutputs::state() const
{
    return core::objectToQt(outputs_.state());
}

void AudioOutputs::setDevices(const QVariantList &devices, const QString &driver)
{
    std::vector<client::AudioOutput> outputs;
    for (const QVariant &value : devices) {
        const QVariantMap device = value.toMap();
        const QString name = device.value(QStringLiteral("name")).toString();
        if (!name.startsWith(driver + QLatin1Char('/'))) continue;
        const QString description = device.value(QStringLiteral("description")).toString();
        outputs.push_back({.name = core::toCore(name), .label = core::toCore(description.isEmpty() ? name : description)});
    }
    outputs_.setAvailable(std::move(outputs));
}

QString AudioOutputs::device() const
{
    return core::toQt(outputs_.output());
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
