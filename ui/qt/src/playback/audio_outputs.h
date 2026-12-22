#pragma once

#include "core/api_client.h"
#include "playback/audio_settings.h"

#include "baander/client/media/audio_outputs.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QVariantList>

namespace baander::playback {

/** The client core's AudioOutputs for QML, with the outputs that mpv finds. */
class AudioOutputs : public QObject
{
    Q_OBJECT
    /** The outputs that can be chosen, each `{name, label}`; the name is an assignment's `outputKey`. */
    Q_PROPERTY(QVariantList available READ available NOTIFY availableChanged)
    /** The chosen output's name; empty for the system default. */
    Q_PROPERTY(QString selected READ selected NOTIFY selectedChanged)
    Q_PROPERTY(QString selectedLabel READ selectedLabel NOTIFY selectedChanged)
    Q_PROPERTY(bool connected READ isConnected NOTIFY selectedChanged)
    Q_PROPERTY(QString deviceId READ deviceId NOTIFY deviceIdChanged)

public:
    AudioOutputs(AudioSettings *settings, QObject *parent = nullptr);

    void setApiClient(core::ApiClient *api);
    void restore(const QJsonObject &state);
    QJsonObject state() const;
    /** mpv's `audio-device-list`, limited to the outputs of one mpv audio driver. */
    void setDevices(const QVariantList &devices, const QString &driver);
    bool isKnown() const { return outputs_.isKnown(); }
    /** The value for mpv's `audio-device`; empty for the system default. */
    QString device() const;

    QVariantList available() const;
    QString selected() const;
    QString selectedLabel() const;
    bool isConnected() const { return outputs_.isConnected(); }
    QString deviceId() const;
    void setDeviceId(const QString &deviceId);

    Q_INVOKABLE void select(const QString &name);
    Q_INVOKABLE void refresh() { outputs_.refresh(); }

signals:
    void availableChanged();
    void selectedChanged();
    void deviceIdChanged();
    void lost(const QString &label);
    void returned(const QString &label);

private:
    client::AudioOutputs outputs_;
    QMetaObject::Connection apiDestroyed_;
    client::Scope scope_;
};

} // namespace baander::playback
