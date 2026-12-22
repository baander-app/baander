#pragma once

#include "baander/client/media/audio_settings.h"

#include <QObject>
#include <QString>
#include <QVariantMap>

namespace baander::playback {

/** The client core's AudioSettings for QML. */
class AudioSettings : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QVariantMap saved READ saved NOTIFY savedChanged)
    Q_PROPERTY(int savedVersion READ savedVersion NOTIFY savedChanged)
    Q_PROPERTY(QString profileId READ profileId NOTIFY profileChanged)
    Q_PROPERTY(QVariantMap profile READ profile NOTIFY profileChanged)
    Q_PROPERTY(QVariantMap draft READ draft NOTIFY draftChanged)
    Q_PROPERTY(int draftVersion READ draftVersion NOTIFY draftChanged)
    Q_PROPERTY(QString draftProfileId READ draftProfileId NOTIFY draftChanged)

public:
    explicit AudioSettings(QObject *parent = nullptr);

    client::AudioSettings &coreSettings() { return settings_; }

    QVariantMap saved() const;
    int savedVersion() const { return settings_.savedVersion(); }
    QString profileId() const;
    QVariantMap profile() const;
    QVariantMap draft() const;
    int draftVersion() const { return settings_.draftVersion(); }
    QString draftProfileId() const;
    QVariantMap audible() const;

    Q_INVOKABLE void setSaved(const QVariantMap &payload, int version);
    Q_INVOKABLE void useProfile(const QString &id, const QVariantMap &payload);
    Q_INVOKABLE void useSaved() { settings_.useSaved(); }
    Q_INVOKABLE void setDraft(const QVariantMap &payload, int version, const QString &profileId = {});
    Q_INVOKABLE void discardDraft() { settings_.discardDraft(); }
    void reset() { settings_.reset(); }

signals:
    void savedChanged();
    void profileChanged();
    void draftChanged();
    void audibleChanged();

private:
    client::AudioSettings settings_;
    client::Scope scope_;
};

} // namespace baander::playback
