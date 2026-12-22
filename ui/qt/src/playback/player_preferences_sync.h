#pragma once

#include "core/api_client.h"

#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QTimer>

namespace baander::playback {

/**
 * Keeps the member's player preferences in step with `/api/user/player-preferences/`. A change is
 * sent after a short pause and stays pending until the server takes it. Another client's version
 * replaces every field that has no pending change here, also after a 409.
 */
class PlayerPreferencesSync : public QObject
{
    Q_OBJECT

public:
    explicit PlayerPreferencesSync(QObject *parent = nullptr);

    /** Drops the pending changes, which belong to the previous client's member. */
    void setApiClient(core::ApiClient *api);
    /** Reads the saved preferences; `loaded` follows, with an unchanged payload after a failure. */
    void load();
    /** Marks each field of `values` that differs from the payload as changed and sends it. */
    void change(const QJsonObject &values);
    QJsonObject payload() const;

signals:
    void loaded(const QJsonObject &payload);

private:
    void send();
    void retryLater();

    QPointer<core::ApiClient> api_;
    /** Answers to an earlier client's requests carry an older number. */
    int generation_ = 0;
    QJsonObject saved_;
    QJsonObject pending_;
    int version_ = 0;
    bool known_ = false;
    bool requesting_ = false;
    int retryMs_ = 0;
    QTimer timer_;
};

} // namespace baander::playback
