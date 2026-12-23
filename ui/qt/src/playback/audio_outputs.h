#pragma once

#include "playback/audio_settings.h"

#include "baander/client/media/audio_outputs.h"

#include <QObject>
#include <QString>
#include <QVariantList>

namespace baander::playback {

/** The client core's AudioOutputs for QML. */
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
    explicit AudioOutputs(AudioSettings *settings, QObject *parent = nullptr);

    client::AudioOutputs &coreOutputs() { return outputs_; }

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
    client::Scope scope_;
};

} // namespace baander::playback
