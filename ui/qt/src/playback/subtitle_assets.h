#pragma once

#include "core/api_client.h"

#include <QByteArray>
#include <QJsonObject>
#include <QList>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>

#include <functional>
#include <memory>
#include <optional>

namespace baander::playback {

/** A versioned subtitle or font asset grant from `POST .../subtitle-assets/{key}/sign`. */
struct SubtitleAssetGrant
{
    bool valid = false;
    QString url;
    QString sig;
    qint64 expiresAtMs = 0;
    QString revision;
    QString sourceRevision;
    QString format;
    QString mimeType;
};

struct SubtitleFontAsset
{
    QString key;
    QByteArray bytes;
    QString mimeType;
};

/** One prepared independent subtitle and its attached fonts. */
struct SubtitleAssetBundle
{
    bool ok = false;
    bool revisionChanged = false;
    int status = 0;
    QString error;
    QByteArray bytes;
    QString format;
    QString mimeType;
    QString revision;
    QString sourceRevision;
    QList<SubtitleFontAsset> fonts;
};

/** Parses the direct grant object the subtitle-asset sign route returns. */
std::optional<SubtitleAssetGrant> parseSubtitleAssetGrant(const QJsonObject &json, QString *error = nullptr);
/** Whether a source subtitle track key names a sidecar file (`x` followed by 32 hex digits). */
bool isSidecarSubtitleKey(const QString &key);

/**
 * Signs and reads one independent subtitle asset and, for authored ASS, its font assets.
 * Preparation can answer 503 while a worker stages the asset, so reads retry until the configured
 * budget is spent. Signed bytes are fetched without the member's DPoP credentials.
 */
class SubtitleAssetLoader : public QObject
{
    Q_OBJECT

public:
    using Callback = std::function<void(const SubtitleAssetBundle &)>;

    explicit SubtitleAssetLoader(core::ApiClient *api = nullptr, QObject *parent = nullptr);

    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_; }
    void setRetryPolicy(int maxAttempts, int delayMs);
    int maxAttempts() const { return maxAttempts_; }
    int retryDelayMs() const { return retryDelayMs_; }

    void load(const QString &videoId, const QString &key, const QString &party,
              const QString &expectedRevision, const QStringList &fontKeys, Callback callback);
    void cancel();

    static QString signPath(const QString &videoId, const QString &key, const QString &party = {});
    static QString assetPath(const QString &videoId, const QString &key);

private:
    enum class Failure {
        None,
        Unavailable,
        RevisionChanged,
        PendingTimeout,
        Failed,
    };

    struct State
    {
        QString videoId;
        QString key;
        QString party;
        QString expectedRevision;
        QStringList fontKeys;
        Callback callback;
        SubtitleAssetBundle result;
        int fontIndex = 0;
    };

    void requestBytes(const std::shared_ptr<State> &state, const QString &key,
                      const QString &expectedRevision, const QString &expectedSourceRevision,
                      bool fontAsset, int attempt, int serial,
                      const std::function<void(const QByteArray &, const SubtitleAssetGrant &)> &done,
                      const std::function<void(Failure, int)> &failed);
    void fetchFonts(const std::shared_ptr<State> &state, int serial);
    void failAsset(const std::shared_ptr<State> &state, int serial, Failure failure, int status);
    static QString failureMessage(Failure failure);

    QPointer<core::ApiClient> api_;
    int maxAttempts_ = 30;
    int retryDelayMs_ = 1000;
    int serial_ = 0;
};

} // namespace baander::playback
