#include "playback/subtitle_assets.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include "baander/client/media/playback_information.h"

#include <chrono>
#include <utility>

namespace baander::playback {

namespace {

SubtitleAssetBundle bundleToQt(const std::expected<client::SubtitleAssets, client::Failure> &assets)
{
    SubtitleAssetBundle bundle;
    if (!assets) {
        bundle.revisionChanged = assets.error().code == client::kSubtitleChanged;
        bundle.error = core::toQt(assets.error().message);
        return bundle;
    }
    bundle.ok = true;
    bundle.bytes = core::bytesToQt(assets->bytes);
    bundle.format = core::toQt(assets->format);
    bundle.revision = core::toQt(assets->revision);
    bundle.sourceRevision = core::toQt(assets->sourceRevision);
    for (const client::SubtitleFont &font : assets->fonts) {
        bundle.fonts.append({core::toQt(font.key), core::bytesToQt(font.bytes), core::toQt(font.mimeType)});
    }
    return bundle;
}

} // namespace

bool isSidecarSubtitleKey(const QString &key)
{
    return client::isSidecarSubtitleKey(core::toCore(key));
}

SubtitleAssetLoader::SubtitleAssetLoader(core::ApiClient *api, QObject *parent)
    : QObject(parent)
{
    setApiClient(api);
}

void SubtitleAssetLoader::setApiClient(core::ApiClient *api)
{
    if (api_ == api) return;
    if (api_) disconnect(api_, nullptr, this, nullptr);
    api_ = api;
    loader_.reset();
    if (api == nullptr) return;
    loader_.emplace(core::appLoop(), api->coreClient());
    loader_->setRetryPolicy(maxAttempts_, std::chrono::milliseconds(retryDelayMs_));
    connect(api, &QObject::destroyed, this, [this] { loader_.reset(); });
}

void SubtitleAssetLoader::setRetryPolicy(int maxAttempts, int delayMs)
{
    maxAttempts_ = maxAttempts;
    retryDelayMs_ = delayMs;
    if (loader_) loader_->setRetryPolicy(maxAttempts, std::chrono::milliseconds(delayMs));
}

void SubtitleAssetLoader::load(const QString &videoId, const QString &key, const QString &party,
                               const QString &expectedRevision, const QStringList &fontKeys, Callback callback)
{
    if (!loader_) {
        SubtitleAssetBundle bundle;
        bundle.error = QStringLiteral("No authenticated API client is available.");
        callback(bundle);
        return;
    }
    loader_->load({
        .videoId = core::toCore(videoId),
        .key = core::toCore(key),
        .party = core::toCore(party),
        .revision = core::toCore(expectedRevision),
        .fontKeys = core::listToCore(fontKeys),
    }, [callback = std::move(callback)](const auto &assets) { callback(bundleToQt(assets)); });
}

void SubtitleAssetLoader::cancel()
{
    if (loader_) loader_->cancel();
}

} // namespace baander::playback
