#pragma once

#include "core/api_client.h"

#include <QHash>
#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QVariantList>
#include <QVariantMap>

namespace baander::playback {

class AudioSettings;

/**
 * Where the desktop plays music: an output from mpv's device list, or the system default. The
 * choice is kept per account on this device. While the chosen output is missing the default plays,
 * and the output takes over again when it comes back. The profile that the account assigned to the
 * output on this device (`/api/user/eq-output-assignments/`) is used with it.
 */
class AudioOutputs : public QObject
{
    Q_OBJECT
    /** The outputs that can be chosen, each `{name, label}`; the name is an assignment's `outputKey`. */
    Q_PROPERTY(QVariantList available READ available NOTIFY availableChanged)
    /** The chosen output's name; empty for the system default. */
    Q_PROPERTY(QString selected READ selected NOTIFY selectedChanged)
    Q_PROPERTY(QString selectedLabel READ selectedLabel NOTIFY selectedChanged)
    /** False while the chosen output is missing. */
    Q_PROPERTY(bool connected READ isConnected NOTIFY selectedChanged)
    /** This installation in the account's device list (`deviceId` of `/api/devices`). */
    Q_PROPERTY(QString deviceId READ deviceId NOTIFY deviceIdChanged)

public:
    AudioOutputs(AudioSettings *settings, QObject *parent = nullptr);

    void setApiClient(core::ApiClient *api);
    /** Another account's choice as state() returned it; an empty one is the system default. */
    void restore(const QJsonObject &state);
    QJsonObject state() const;
    /** mpv's `audio-device-list`, limited to the outputs of one mpv audio driver. */
    void setDevices(const QVariantList &devices, const QString &driver);
    /** Whether a device list has arrived since restore(). */
    bool isKnown() const { return known_; }
    /** The value for mpv's `audio-device`; empty for the system default. */
    QString device() const { return connected_ ? selected_ : QString(); }

    QVariantList available() const { return available_; }
    QString selected() const { return selected_; }
    QString selectedLabel() const { return selectedLabel_; }
    bool isConnected() const { return connected_ || selected_.isEmpty(); }
    QString deviceId() const { return deviceId_; }
    void setDeviceId(const QString &deviceId);

    /** Plays on one of `available`, or on the system default for an empty name. */
    Q_INVOKABLE void select(const QString &name);
    /** Reads the account's assignments and profiles again, while an output is chosen. */
    Q_INVOKABLE void refresh();

signals:
    void availableChanged();
    void selectedChanged();
    void deviceIdChanged();
    /** The chosen output is missing, and the system default plays. */
    void lost(const QString &label);
    void returned(const QString &label);

private:
    struct Assignment
    {
        QString profileId;
        QVariantMap payload;
    };

    void useAssignment();
    void readAssignments(const QString &devicePublicId, const QJsonArray &assignments, const QJsonArray &profiles);

    AudioSettings *settings_;
    QPointer<core::ApiClient> api_;
    QString deviceId_;
    QVariantList available_;
    QString selected_;
    QString selectedLabel_;
    bool connected_ = false;
    bool known_ = false;
    bool missing_ = false;
    /** This device's assignments by output name, as last read. */
    QHash<QString, Assignment> assignments_;
    /** The output and profile last put to use, so a profile chosen by hand stays until either changes. */
    QString applied_;
    quint64 requests_ = 0;
};

} // namespace baander::playback
