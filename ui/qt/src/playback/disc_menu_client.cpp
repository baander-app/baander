#include "playback/disc_menu_client.h"

#include "core/bridge/qt_loop_host.h"

namespace baander::playback {

DiscMenuClient::DiscMenuClient(QObject *parent)
    : QObject(parent)
    , menu_(core::appLoop(), files_, core::toCore(folder_.path()))
{
    scope_.connect(menu_.changed, [this](const client::DiscMenuChange &change) { menuChanged(change); });
}

void DiscMenuClient::setApiClient(core::ApiClient *api)
{
    disconnect(apiDestroyed_);
    menu_.setApiClient(api == nullptr ? nullptr : &api->coreClient());
    if (api != nullptr) apiDestroyed_ = connect(api, &QObject::destroyed, this, [this] { setApiClient(nullptr); });
}

void DiscMenuClient::setLiveSocket(core::LiveSocket *socket)
{
    disconnect(socketDestroyed_);
    menu_.setLiveSocket(socket == nullptr ? nullptr : &socket->coreSocket());
    if (socket != nullptr) socketDestroyed_ = connect(socket, &QObject::destroyed, this, [this] { setLiveSocket(nullptr); });
}

void DiscMenuClient::setPopupSupported(bool supported)
{
    if (popupSupported_ == supported) return;
    popupSupported_ = supported;
    emit popupSupportedChanged();
}

QVariantList DiscMenuClient::presentations() const
{
    if (!menu_.session()) return {};
    return core::listToQt(menu_.session()->presentations, [](const client::DiscMenuPresentation &presentation) -> QVariant {
        return QVariantMap{
            {QStringLiteral("sequence"), presentation.sequence},
            {QStringLiteral("aspect"), core::toQt(presentation.aspect)},
            {QStringLiteral("width"), presentation.width},
            {QStringLiteral("height"), presentation.height},
        };
    });
}

QVariantMap DiscMenuClient::overlay() const
{
    if (!menu_.session() || !menu_.session()->overlay) return {};
    const client::DiscMenuOverlay &overlay = *menu_.session()->overlay;
    return {
        {QStringLiteral("presentation"), overlay.presentation},
        {QStringLiteral("width"), overlay.width},
        {QStringLiteral("height"), overlay.height},
        {QStringLiteral("popup"), overlay.popup},
    };
}

void DiscMenuClient::menuChanged(const client::DiscMenuChange &change)
{
    // The player learns of the title before it hears that the menu's film has gone, so it does not stop in between.
    if (change.menuReturned) emit menuReappeared();
    if (change.titleStarted) startTitle();
    if (change.film && menu_.film() && presentationHandler_) {
        const client::DiscMenuPresentation &film = menu_.film()->presentation;
        presentationHandler_(presentationSource(), {.sequence = film.sequence, .mode = core::toQt(film.mode)});
    }
    if (change.state) {
        emit stateChanged();
        emit sessionChanged();
    }
    if (change.highlight) emit overlayChanged();
    if (change.film || change.state) emit presentationChanged();
    if (change.notice) emit noticeChanged();
}

void DiscMenuClient::startTitle()
{
    const client::VideoRequest title = menu_.titleRequest();
    const client::DiscTracks tracks = title.discTracks.value_or(client::DiscTracks{});
    QVariantMap request{
        {QStringLiteral("videoId"), core::toQt(title.videoId)},
        {QStringLiteral("requestId"), core::toQt(title.requestId)},
        {QStringLiteral("discTitle"), title.discTitle},
        {QStringLiteral("startPosition"), title.startPosition},
        {QStringLiteral("titleNumber"), menu_.session()->title->number},
        {QStringLiteral("titleSequence"), menu_.session()->title->sequence},
    };
    if (tracks.audioStream) request.insert(QStringLiteral("audioStreamIndex"), *tracks.audioStream);
    if (!tracks.audioLanguage.empty()) request.insert(QStringLiteral("audioLanguage"), core::toQt(tracks.audioLanguage));
    if (tracks.subtitleStream) request.insert(QStringLiteral("subtitleStreamIndex"), *tracks.subtitleStream);
    if (!tracks.subtitleLanguage.empty()) request.insert(QStringLiteral("subtitleLanguage"), core::toQt(tracks.subtitleLanguage));

    if (titleHandler_) titleHandler_(VideoPlaybackRequest::fromVariantMap(request));
    emit titleRequested(request);
}

} // namespace baander::playback
