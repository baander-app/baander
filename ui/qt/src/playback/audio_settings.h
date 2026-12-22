#pragma once

#include <QObject>
#include <QString>
#include <QVariantMap>

namespace baander::playback {

/**
 * The layers of audio settings one account can hear, each as the payload of
 * `/api/user/audio-preferences/`. An unsaved draft covers the active profile, and the profile covers
 * the saved preferences, so a layer can be replaced while a higher one stays audible.
 */
class AudioSettings : public QObject
{
    Q_OBJECT
    /** The account's saved preferences as last read; empty before the first answer. */
    Q_PROPERTY(QVariantMap saved READ saved NOTIFY savedChanged)
    Q_PROPERTY(int savedVersion READ savedVersion NOTIFY savedChanged)
    /** The EQ profile in use; empty while the saved preferences are. */
    Q_PROPERTY(QString profileId READ profileId NOTIFY profileChanged)
    Q_PROPERTY(QVariantMap profile READ profile NOTIFY profileChanged)
    /** Edits that nothing has stored; empty without any. */
    Q_PROPERTY(QVariantMap draft READ draft NOTIFY draftChanged)
    /** The saved version the draft started from. */
    Q_PROPERTY(int draftVersion READ draftVersion NOTIFY draftChanged)
    /** The profile the draft started from; empty for the saved preferences. */
    Q_PROPERTY(QString draftProfileId READ draftProfileId NOTIFY draftChanged)

public:
    explicit AudioSettings(QObject *parent = nullptr) : QObject(parent) {}

    QVariantMap saved() const { return saved_; }
    int savedVersion() const { return savedVersion_; }
    QString profileId() const { return profileId_; }
    QVariantMap profile() const { return profile_; }
    QVariantMap draft() const { return draft_; }
    int draftVersion() const { return draftVersion_; }
    QString draftProfileId() const { return draftProfileId_; }

    QVariantMap audible() const { return !draft_.isEmpty() ? draft_ : !profileId_.isEmpty() ? profile_ : saved_; }

    Q_INVOKABLE void setSaved(const QVariantMap &payload, int version);
    /** A payload without `schemaVersion` holds some settings only; the saved ones fill in the rest. */
    Q_INVOKABLE void useProfile(const QString &id, const QVariantMap &payload);
    Q_INVOKABLE void useSaved();
    Q_INVOKABLE void setDraft(const QVariantMap &payload, int version, const QString &profileId = {});
    Q_INVOKABLE void discardDraft();
    /** Forgets every layer, for another account. */
    void reset();

signals:
    void savedChanged();
    void profileChanged();
    void draftChanged();
    void audibleChanged();

private:
    void publish(const QVariantMap &previouslyAudible);

    QVariantMap saved_;
    int savedVersion_ = 0;
    QString profileId_;
    QVariantMap profile_;
    QVariantMap draft_;
    int draftVersion_ = 0;
    QString draftProfileId_;
};

} // namespace baander::playback
