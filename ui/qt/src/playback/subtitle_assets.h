#pragma once

#include "core/api_client.h"

#include "baander/client/media/subtitle_assets.h"

#include <QByteArray>
#include <QList>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>

#include <functional>
#include <optional>

namespace baander::playback {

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
    QString error;
    QByteArray bytes;
    QString format;
    QString revision;
    QString sourceRevision;
    QList<SubtitleFontAsset> fonts;
};

/** Whether a source subtitle track key names a sidecar file (`x` followed by 32 hex digits). */
bool isSidecarSubtitleKey(const QString &key);

/** The client core's SubtitleAssetLoader for the member's present client. */
class SubtitleAssetLoader : public QObject
{
    Q_OBJECT

public:
    using Callback = std::function<void(const SubtitleAssetBundle &)>;

    explicit SubtitleAssetLoader(core::ApiClient *api = nullptr, QObject *parent = nullptr);

    /** Ends a load that still runs when the client is another one. */
    void setApiClient(core::ApiClient *api);
    void setRetryPolicy(int maxAttempts, int delayMs);

    void load(const QString &videoId, const QString &key, const QString &party,
              const QString &expectedRevision, const QStringList &fontKeys, Callback callback);
    void cancel();

private:
    QPointer<core::ApiClient> api_;
    int maxAttempts_ = 30;
    int retryDelayMs_ = 1000;
    /** Gone with its client. */
    std::optional<client::SubtitleAssetLoader> loader_;
};

} // namespace baander::playback
