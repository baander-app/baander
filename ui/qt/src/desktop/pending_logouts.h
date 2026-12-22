#pragma once

#include "core/api_client.h"
#include "core/key_storage.h"

#include <QDateTime>
#include <QList>
#include <QNetworkAccessManager>
#include <QObject>
#include <QString>
#include <QTimer>
#include <QUrl>

namespace baander::desktop {

/** A session that ended on this device and whose server has yet to hear of it. */
struct PendingLogout {
    QDateTime createdAt;
    QUrl server;
    QString keyId;
    core::KeyBackend keyBackend = core::KeyBackend::File;
    core::TokenPair tokens;
    /** Dropped after its next attempt whatever the server answers. */
    bool lastAttempt = false;
};

/**
 * Delivers the server side of a logout after the local session is gone. Each entry is a 0600 file
 * named by its key id, and the key is removed after it. An entry ends when the server confirms the
 * logout or refuses the refresh, or when its key cannot sign; any other answer keeps it for a later
 * attempt. The requests carry nothing of the current session and go only to the entry's own server.
 */
class PendingLogouts : public QObject
{
    Q_OBJECT

public:
    PendingLogouts(QString directory, core::KeyStorage &keys, QObject *parent = nullptr);
    ~PendingLogouts() override;

    /** Stores and sends a logout; from here on the entry owns the session's key. */
    void add(PendingLogout logout);
    /** Sends every stored logout, oldest first. */
    void deliver();

private:
    QString filePath(const PendingLogout &logout) const;
    bool save(const PendingLogout &logout) const;
    QList<PendingLogout> load() const;
    void remove(const PendingLogout &logout);
    void startPass();
    void sendNext();
    void handleAnswer(const core::ApiResponse &response);

    QString directory_;
    core::KeyStorage &keys_;
    QNetworkAccessManager network_;
    QTimer retry_;
    int delayMs_ = 0;
    int retryAfterMs_ = 0;
    bool passRequested_ = false;
    bool kept_ = false;
    QList<PendingLogout> unsaved_;
    QList<PendingLogout> queue_;
    PendingLogout current_;
    bool refused_ = false;
    core::ApiClient *client_ = nullptr;
};

} // namespace baander::desktop
