#include "playback/disc_menu_client.h"

#include "playback/video_player_session.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonValue>
#include <QPointer>
#include <QTemporaryDir>
#include <QUuid>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

QString newRequestId()
{
    return QUuid::createUuid().toString(QUuid::WithoutBraces);
}

QString encodedId(const QString &value)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(value));
}

std::optional<int> optionalInt(const QJsonValue &value)
{
    if (!value.isDouble()) return std::nullopt;
    return value.toInt();
}

std::optional<double> optionalDouble(const QJsonValue &value)
{
    if (!value.isDouble()) return std::nullopt;
    return value.toDouble();
}

QString errorBodyMessage(const QJsonObject &object)
{
    const QJsonObject error = object.value(QStringLiteral("error")).toObject();
    const QJsonValue message = error.value(QStringLiteral("message"));
    return message.isString() ? message.toString() : QString();
}

bool requestRetriable(const core::ApiResponse &response)
{
    return response.status == 0 || response.status == 408 || response.status == 429 || response.status >= 500;
}

DiscMenuPresentation parsePresentation(const QJsonObject &object)
{
    DiscMenuPresentation presentation;
    presentation.sequence = object.value(QStringLiteral("sequence")).toInt();
    presentation.mode = object.value(QStringLiteral("mode")).toString();
    presentation.aspect = object.value(QStringLiteral("aspect")).toString();
    presentation.width = object.value(QStringLiteral("width")).toInt();
    presentation.height = object.value(QStringLiteral("height")).toInt();
    presentation.ready = object.value(QStringLiteral("ready")).toBool();
    presentation.stillSeconds = optionalDouble(object.value(QStringLiteral("stillSeconds")));
    return presentation;
}

DiscMenuOverlay parseOverlay(const QJsonObject &object)
{
    DiscMenuOverlay overlay;
    overlay.revision = object.value(QStringLiteral("revision")).toInt();
    overlay.presentation = object.value(QStringLiteral("presentation")).toInt();
    overlay.button = object.value(QStringLiteral("button")).toInt();
    const QJsonArray buttons = object.value(QStringLiteral("buttons")).toArray();
    for (const QJsonValue &value : buttons) {
        const QJsonObject entry = value.toObject();
        overlay.buttons.append(DiscMenuButton{
            entry.value(QStringLiteral("number")).toInt(),
            entry.value(QStringLiteral("x1")).toInt(),
            entry.value(QStringLiteral("y1")).toInt(),
            entry.value(QStringLiteral("x2")).toInt(),
            entry.value(QStringLiteral("y2")).toInt(),
        });
    }
    overlay.width = object.value(QStringLiteral("width")).toInt();
    overlay.height = object.value(QStringLiteral("height")).toInt();
    overlay.popup = object.value(QStringLiteral("popup")).toBool();
    const QJsonValue actionUrl = object.value(QStringLiteral("actionUrl"));
    if (actionUrl.isString()) overlay.actionUrl = actionUrl.toString();
    return overlay;
}

DiscMenuTitle parseTitle(const QJsonObject &object)
{
    DiscMenuTitle title;
    title.videoPublicId = object.value(QStringLiteral("videoPublicId")).toString();
    title.number = object.value(QStringLiteral("number")).toInt();
    title.sequence = object.value(QStringLiteral("sequence")).toInt();
    title.chapter = object.value(QStringLiteral("chapter")).toInt();
    title.startSeconds = object.value(QStringLiteral("startSeconds")).toDouble();
    title.audioStream = optionalInt(object.value(QStringLiteral("audioStream")));
    title.audioLanguage = object.value(QStringLiteral("audioLanguage")).toString();
    title.subtitleStream = optionalInt(object.value(QStringLiteral("subtitleStream")));
    title.subtitleLanguage = object.value(QStringLiteral("subtitleLanguage")).toString();
    return title;
}

std::optional<DiscMenuSession> parseSession(const QJsonObject &object)
{
    const QString id = object.value(QStringLiteral("id")).toString();
    const QString status = object.value(QStringLiteral("status")).toString();
    if (id.isEmpty() || status.isEmpty()) return std::nullopt;

    DiscMenuSession session;
    session.id = id;
    session.status = status;
    session.revision = object.value(QStringLiteral("revision")).toInt(-1);
    if (session.revision < 0) return std::nullopt;

    const QJsonArray presentations = object.value(QStringLiteral("presentations")).toArray();
    for (const QJsonValue &value : presentations) {
        if (value.isObject()) session.presentations.append(parsePresentation(value.toObject()));
    }
    const QJsonValue overlay = object.value(QStringLiteral("overlay"));
    if (overlay.isObject()) session.overlay = parseOverlay(overlay.toObject());
    const QJsonValue title = object.value(QStringLiteral("title"));
    if (title.isObject()) session.title = parseTitle(title.toObject());
    const QJsonValue error = object.value(QStringLiteral("error"));
    if (error.isString()) session.error = error.toString();
    return session;
}

QVariantMap presentationMap(const DiscMenuPresentation &presentation)
{
    return QVariantMap{
        {QStringLiteral("sequence"), presentation.sequence},
        {QStringLiteral("mode"), presentation.mode},
        {QStringLiteral("aspect"), presentation.aspect},
        {QStringLiteral("width"), presentation.width},
        {QStringLiteral("height"), presentation.height},
        {QStringLiteral("ready"), presentation.ready},
        {QStringLiteral("stillSeconds"), presentation.stillSeconds
            ? QVariant(*presentation.stillSeconds) : QVariant()},
    };
}

QVariantMap overlayMap(const DiscMenuOverlay &overlay)
{
    QVariantList buttons;
    for (const DiscMenuButton &button : overlay.buttons) {
        buttons.append(QVariantMap{
            {QStringLiteral("number"), button.number},
            {QStringLiteral("x1"), button.x1},
            {QStringLiteral("y1"), button.y1},
            {QStringLiteral("x2"), button.x2},
            {QStringLiteral("y2"), button.y2},
        });
    }
    return QVariantMap{
        {QStringLiteral("revision"), overlay.revision},
        {QStringLiteral("presentation"), overlay.presentation},
        {QStringLiteral("button"), overlay.button},
        {QStringLiteral("buttons"), buttons},
        {QStringLiteral("width"), overlay.width},
        {QStringLiteral("height"), overlay.height},
        {QStringLiteral("popup"), overlay.popup},
        {QStringLiteral("actionUrl"), overlay.actionUrl.isEmpty() ? QVariant() : QVariant(overlay.actionUrl)},
    };
}

QVariantMap titleMap(const DiscMenuTitle &title)
{
    return QVariantMap{
        {QStringLiteral("videoPublicId"), title.videoPublicId},
        {QStringLiteral("number"), title.number},
        {QStringLiteral("sequence"), title.sequence},
        {QStringLiteral("chapter"), title.chapter},
        {QStringLiteral("startSeconds"), title.startSeconds},
        {QStringLiteral("audioStream"), title.audioStream ? QVariant(*title.audioStream) : QVariant()},
        {QStringLiteral("audioLanguage"), title.audioLanguage.isEmpty() ? QVariant() : QVariant(title.audioLanguage)},
        {QStringLiteral("subtitleStream"), title.subtitleStream ? QVariant(*title.subtitleStream) : QVariant()},
        {QStringLiteral("subtitleLanguage"), title.subtitleLanguage.isEmpty() ? QVariant() : QVariant(title.subtitleLanguage)},
    };
}

bool stillOrOncePasses(const DiscMenuPresentation &presentation)
{
    return presentation.mode == QStringLiteral("once")
           || (presentation.mode == QStringLiteral("still") && presentation.stillSeconds.has_value());
}

} // namespace

DiscMenuClient::DiscMenuClient(QObject *parent)
    : QObject(parent)
    , mediaDir_(std::make_unique<QTemporaryDir>())
{
    pollTimer_.setSingleShot(true);
    connect(&pollTimer_, &QTimer::timeout, this, &DiscMenuClient::poll);
}

DiscMenuClient::~DiscMenuClient()
{
    const QString id = session_ ? session_->id : QString();
    if (!closed_ && !id.isEmpty() && !released_ && api_ != nullptr && !requestId_.isEmpty()) {
        sendDelete(id);
    }
    if (socket_ != nullptr) {
        disconnect(socket_.data(), nullptr, this, nullptr);
    }
    pollTimer_.stop();
    clearOverlayFiles();
    clearPresentationFile();
}

void DiscMenuClient::setApiClient(core::ApiClient *api)
{
    api_ = api;
}

void DiscMenuClient::setLiveSocket(core::LiveSocket *socket)
{
    if (socket_ == socket) return;
    if (socket_ != nullptr) disconnect(socket_.data(), nullptr, this, nullptr);
    socket_ = socket;
    if (socket == nullptr) return;
    connect(socket, &core::LiveSocket::connected, this, &DiscMenuClient::onSocketConnected);
    connect(socket, &core::LiveSocket::disconnected, this, &DiscMenuClient::onSocketDisconnected);
    connect(socket, &core::LiveSocket::messageReceived, this, &DiscMenuClient::handleMessage);
}

void DiscMenuClient::setRequestId(const QString &requestId)
{
    requestId_ = requestId;
}

void DiscMenuClient::setTitlePlaybackHandler(TitlePlaybackHandler handler)
{
    titleHandler_ = std::move(handler);
}

void DiscMenuClient::setPresentationHandler(PresentationHandler handler)
{
    presentationHandler_ = std::move(handler);
}

void DiscMenuClient::setPlayerSession(VideoPlayerSession *session)
{
    playerSession_ = session;
}

void DiscMenuClient::setPollIntervals(int fastMs, int pushedMs, int contentMs, int lostAfterMs)
{
    fastPollMs_ = std::max(1, fastMs);
    pushedPollMs_ = std::max(1, pushedMs);
    contentPollMs_ = std::max(1, contentMs);
    lostAfterMs_ = std::max(1, lostAfterMs);
}

QVariantList DiscMenuClient::presentations() const
{
    QVariantList list;
    if (!session_) return list;
    for (const DiscMenuPresentation &presentation : session_->presentations) {
        list.append(presentationMap(presentation));
    }
    return list;
}

QVariantMap DiscMenuClient::overlay() const
{
    if (!session_ || !session_->overlay) return {};
    return overlayMap(*session_->overlay);
}

QVariantMap DiscMenuClient::title() const
{
    if (!session_ || !session_->title) return {};
    return titleMap(*session_->title);
}

bool DiscMenuClient::actionActive() const
{
    return session_ && session_->overlay && activatedRevision_ == session_->overlay->revision
           && overlayActionImage_.isValid() && !overlayActionImage_.isEmpty()
           && overlayActionRevision_ == session_->overlay->revision;
}

bool DiscMenuClient::menuShown() const
{
    return accepting();
}

bool DiscMenuClient::overlayVisible() const
{
    if (state_ == QStringLiteral("opening") || state_ == QStringLiteral("preparing")
        || state_ == QStringLiteral("menu") || state_ == QStringLiteral("failed")) {
        return true;
    }
    if (state_ == QStringLiteral("closed")) return !errorMessage_.isEmpty();
    if (state_ == QStringLiteral("content")) return popupOpen() || callingMenu_;
    return false;
}

bool DiscMenuClient::accepting() const
{
    if (!live()) return false;
    return status() == QStringLiteral("menu") || popupOpen();
}

bool DiscMenuClient::titlePlaying() const
{
    return live() && session_ && session_->status == QStringLiteral("content") && session_->title.has_value();
}

bool DiscMenuClient::popupOpen() const
{
    return session_ && session_->status == QStringLiteral("content") && session_->overlay
           && session_->overlay->popup;
}

bool DiscMenuClient::live() const
{
    if (closed_ || !errorMessage_.isEmpty() || !session_) return false;
    return session_->status == QStringLiteral("preparing") || session_->status == QStringLiteral("menu")
           || session_->status == QStringLiteral("content");
}

QString DiscMenuClient::closedMessage() const
{
    return QStringLiteral("The disc menu was closed by the server. Open it again to continue.");
}

QString DiscMenuClient::lostMessage() const
{
    return QStringLiteral("The disc menu stopped responding. Close it and open it again.");
}

QString DiscMenuClient::showPath() const
{
    if (!session_) return {};
    return query(QStringLiteral("/api/disc-menus/") + encodedId(session_->id));
}

QString DiscMenuClient::query(const QString &path) const
{
    return path + QStringLiteral("?requestId=") + encodedId(requestId_);
}

void DiscMenuClient::setPopupSupported(bool supported)
{
    if (popupSupported_ == supported) return;
    popupSupported_ = supported;
    emit popupSupportedChanged();
}

void DiscMenuClient::invalidate()
{
    ++generation_;
}

void DiscMenuClient::halt()
{
    pollTimer_.stop();
    polling_ = false;
    pollAgain_ = false;
    readFailing_ = false;
    sending_ = false;
    inputs_.clear();
    unwatch();
    abortOverlayLoad();
    abortPresentationLoad();
}

void DiscMenuClient::open(const QString &videoPublicId)
{
    const QString previousId = session_ ? session_->id : QString();
    invalidate();
    halt();
    if (!previousId.isEmpty()) releaseSession(previousId);
    clearOverlayFiles();
    clearPresentationFile();
    overlayImageRevision_ = 0;
    overlayLoadedRevision_ = 0;
    overlayActionRevision_ = 0;
    overlayImagePath_.clear();
    overlayActionImagePath_.clear();
    overlayImage_ = QUrl();
    overlayActionImage_ = QUrl();
    presentationPath_.clear();
    presentationSource_ = QUrl();
    presentationSequence_ = 0;
    presentationMode_.clear();
    presentationLoop_ = false;
    presentationStillSeconds_ = 0;
    pointerRevision_ = 0;
    pointerButton_ = 0;
    activatedRevision_ = 0;
    cursor_ = Cursor{};
    callingMenu_ = false;
    lostDuringTitle_ = false;
    endUnsent_ = false;
    handedOffTitle_ = 0;
    endedTitle_ = 0;
    released_ = false;
    closed_ = false;
    pushLive_ = false;
    notice_.clear();

    session_.reset();
    errorMessage_.clear();
    if (requestId_.isEmpty()) requestId_ = newRequestId();

    if (api_ == nullptr) {
        state_ = QStringLiteral("failed");
        errorMessage_ = QStringLiteral("No authenticated API client is available.");
        emit stateChanged();
        emit sessionChanged();
        emit overlayChanged();
        emit presentationChanged();
        emit noticeChanged();
        return;
    }
    if (videoPublicId.isEmpty()) {
        state_ = QStringLiteral("failed");
        errorMessage_ = QStringLiteral("No disc title was requested.");
        emit stateChanged();
        emit sessionChanged();
        emit overlayChanged();
        emit presentationChanged();
        emit noticeChanged();
        return;
    }

    state_ = QStringLiteral("opening");
    emit stateChanged();
    emit sessionChanged();
    emit overlayChanged();
    emit presentationChanged();
    emit noticeChanged();

    const int generation = generation_;
    const QJsonObject body{
        {QStringLiteral("videoPublicId"), videoPublicId},
        {QStringLiteral("requestId"), requestId_},
    };
    QPointer<DiscMenuClient> self(this);
    api_->postJson(QStringLiteral("/api/disc-menus"), body, [self, generation](const core::ApiResponse &response) {
        if (!self) return;
        if (generation != self->generation_) {
            if (response.ok) {
                const QString id = response.json.object().value(QStringLiteral("data")).toObject()
                                       .value(QStringLiteral("id")).toString();
                if (!id.isEmpty()) self->sendDelete(id);
            }
            return;
        }
        if (!response.ok) {
            QString message;
            if (response.status == 404) {
                message = QStringLiteral("This disc backup could not be found. Return to the movie and try again.");
            } else if (response.status == 409) {
                message = errorBodyMessage(response.json.object());
                if (message.isEmpty()) message = QStringLiteral("The disc menu is not available for this source.");
            } else if (response.status == 503) {
                message = QStringLiteral("The server has no room to open a disc menu right now. Try again in a few minutes.");
            } else {
                message = QStringLiteral("The disc menu could not be opened. Try again.");
            }
            self->errorMessage_ = message;
            self->state_ = QStringLiteral("failed");
            self->released_ = true;
            emit self->stateChanged();
            emit self->sessionChanged();
            emit self->noticeChanged();
            return;
        }
        const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
        if (!self->applySession(data)) {
            self->errorMessage_ = QStringLiteral("The disc menu could not be opened. Try again.");
            self->state_ = QStringLiteral("failed");
            emit self->stateChanged();
            return;
        }
        self->lastReadMs_ = QDateTime::currentMSecsSinceEpoch();
        self->sendWatch();
        self->schedulePoll();
    });
}

void DiscMenuClient::close()
{
    if (closed_ && state_ == QStringLiteral("closed")) return;
    const QString id = session_ ? session_->id : QString();
    const bool hadSession = !id.isEmpty() && !released_;
    invalidate();
    halt();
    closed_ = true;
    if (hadSession) releaseSession(id);
    released_ = true;
    session_.reset();
    errorMessage_.clear();
    notice_.clear();
    clearOverlayFiles();
    clearPresentationFile();
    overlayImageRevision_ = 0;
    overlayLoadedRevision_ = 0;
    overlayActionRevision_ = 0;
    overlayImagePath_.clear();
    overlayActionImagePath_.clear();
    overlayImage_ = QUrl();
    overlayActionImage_ = QUrl();
    presentationPath_.clear();
    presentationSource_ = QUrl();
    presentationSequence_ = 0;
    presentationMode_.clear();
    presentationLoop_ = false;
    presentationStillSeconds_ = 0;
    cursor_ = Cursor{};
    callingMenu_ = false;
    lostDuringTitle_ = false;
    endUnsent_ = false;
    state_ = QStringLiteral("closed");
    emit stateChanged();
    emit sessionChanged();
    emit overlayChanged();
    emit presentationChanged();
    emit noticeChanged();
}

void DiscMenuClient::releaseSession(const QString &sessionId)
{
    if (released_ || sessionId.isEmpty() || requestId_.isEmpty()) return;
    released_ = true;
    sendDelete(sessionId);
}

void DiscMenuClient::sendDelete(const QString &sessionId)
{
    if (api_ == nullptr || sessionId.isEmpty() || requestId_.isEmpty()) return;
    core::ApiRequest request;
    request.method = "DELETE";
    request.path = query(QStringLiteral("/api/disc-menus/") + encodedId(sessionId));
    api_->send(request, [](const core::ApiResponse &) {});
}

void DiscMenuClient::fail(const QString &message)
{
    if (state_ == QStringLiteral("failed")) return;
    const QString id = session_ ? session_->id : QString();
    lostDuringTitle_ = titlePlaying() && !callingMenu_;
    invalidate();
    halt();
    if (!id.isEmpty()) releaseSession(id);
    clearPresentation();
    errorMessage_ = message;
    notice_.clear();
    state_ = QStringLiteral("failed");
    emit stateChanged();
    emit presentationChanged();
    emit noticeChanged();
}

void DiscMenuClient::failClosed()
{
    released_ = true;
    fail(closedMessage());
}

bool DiscMenuClient::applySession(const QJsonObject &data)
{
    const auto parsed = parseSession(data);
    if (!parsed) return false;
    const DiscMenuSession next = *parsed;
    if (closed_ && state_ == QStringLiteral("closed")) return false;
    if (session_) {
        if (next.id != session_->id) return false;
        if (next.revision <= session_->revision) return false;
    }
    if (state_ == QStringLiteral("failed")) return false;

    const QString previousStatus = session_ ? session_->status : QString();
    const std::optional<DiscMenuTitle> previousTitle = session_ ? session_->title : std::nullopt;
    const bool onTitle = titlePlaying() && !callingMenu_;
    session_ = next;

    if (next.status == QStringLiteral("failed")) {
        lostDuringTitle_ = onTitle;
        const QString message = next.error.isEmpty()
            ? QStringLiteral("The disc menu stopped working. Close it and open it again.") : next.error;
        errorMessage_ = message;
        released_ = false;
        invalidate();
        halt();
        clearPresentation();
        if (!next.id.isEmpty()) releaseSession(next.id);
        state_ = QStringLiteral("failed");
        emit stateChanged();
        emit sessionChanged();
        emit overlayChanged();
        emit presentationChanged();
        emit noticeChanged();
        return true;
    }

    if (next.status == QStringLiteral("closed")) {
        lostDuringTitle_ = onTitle || next.title.has_value();
        released_ = true;
        state_ = QStringLiteral("closed");
        errorMessage_ = closedMessage();
        invalidate();
        halt();
        clearPresentation();
        if (next.title) handOffTitle(*next.title);
        emit stateChanged();
        emit sessionChanged();
        emit overlayChanged();
        emit presentationChanged();
        emit noticeChanged();
        return true;
    }

    if (next.status == QStringLiteral("content")) {
        const bool sameTitle = previousStatus == QStringLiteral("content") && previousTitle && next.title
                               && previousTitle->sequence == next.title->sequence;
        callingMenu_ = callingMenu_ && sameTitle;
        state_ = QStringLiteral("content");
        // A call from the menu to the title's start or a refused call stays pending until the
        // session leaves the title or starts a new one.
        if (next.overlay && next.overlay->popup) {
            loadOverlay();
        } else {
            clearOverlayImages();
        }
        clearPresentation();
        cursor_ = Cursor{};
        pointerRevision_ = 0;
        pointerButton_ = 0;
        activatedRevision_ = 0;
        schedulePoll();
        if (next.title) handOffTitle(*next.title);
        emit stateChanged();
        emit sessionChanged();
        emit overlayChanged();
        emit presentationChanged();
        emit noticeChanged();
        return true;
    }

    if (previousStatus == QStringLiteral("content") && next.status != QStringLiteral("content")) {
        cursor_ = Cursor{};
        pointerRevision_ = 0;
        pointerButton_ = 0;
        activatedRevision_ = 0;
        emit menuReappeared();
    }
    callingMenu_ = false;
    state_ = next.status;
    loadOverlay();
    present();
    schedulePoll();
    emit stateChanged();
    emit sessionChanged();
    emit overlayChanged();
    emit presentationChanged();
    emit noticeChanged();
    return true;
}

void DiscMenuClient::handOffTitle(const DiscMenuTitle &title)
{
    if (title.sequence <= handedOffTitle_) return;
    handedOffTitle_ = title.sequence;
    QVariantMap request{
        {QStringLiteral("videoId"), title.videoPublicId},
        {QStringLiteral("requestId"), requestId_},
        {QStringLiteral("discTitle"), true},
        {QStringLiteral("startPosition"), title.startSeconds},
        {QStringLiteral("titleNumber"), title.number},
        {QStringLiteral("titleSequence"), title.sequence},
        {QStringLiteral("chapter"), title.chapter},
    };
    if (title.audioStream) request.insert(QStringLiteral("audioStreamIndex"), *title.audioStream);
    if (!title.audioLanguage.isEmpty()) request.insert(QStringLiteral("audioLanguage"), title.audioLanguage);
    if (title.subtitleStream) request.insert(QStringLiteral("subtitleStreamIndex"), *title.subtitleStream);
    if (!title.subtitleLanguage.isEmpty()) request.insert(QStringLiteral("subtitleLanguage"), title.subtitleLanguage);

    const VideoPlaybackRequest playback = VideoPlaybackRequest::fromVariantMap(request);
    if (titleHandler_) {
        titleHandler_(playback);
    } else if (playerSession_ != nullptr) {
        playerSession_->open(playback);
    }
    emit titleRequested(request);
}

bool DiscMenuClient::takes(InputKind kind) const
{
    const QString current = status();
    switch (kind) {
    case InputKind::Key:
    case InputKind::Pointer:
    case InputKind::Activate:
        return live() && (current == QStringLiteral("menu") || popupOpen());
    case InputKind::Menu:
        return live() && (current == QStringLiteral("menu") || current == QStringLiteral("content"));
    case InputKind::Ended:
    case InputKind::Popup:
        return live() && current == QStringLiteral("content");
    }
    return false;
}

bool DiscMenuClient::key(const QString &key)
{
    if (key != QStringLiteral("up") && key != QStringLiteral("down") && key != QStringLiteral("left")
        && key != QStringLiteral("right") && key != QStringLiteral("enter")) {
        return false;
    }
    if (key == QStringLiteral("enter")) flash();
    return enqueue(QueuedInput{InputKind::Key, QJsonObject{
        {QStringLiteral("kind"), QStringLiteral("key")},
        {QStringLiteral("key"), key},
    }});
}

bool DiscMenuClient::pointTo(int x, int y)
{
    if (!session_ || !session_->overlay || !accepting()) return false;
    if (x < 0 || x > 1919 || y < 0 || y > 1919) return false;
    const DiscMenuOverlay &overlay = *session_->overlay;
    const DiscMenuButton *match = nullptr;
    for (const DiscMenuButton &button : overlay.buttons) {
        if (x >= button.x1 && x <= button.x2 && y >= button.y1 && y <= button.y2) {
            match = &button;
            break;
        }
    }
    if (match == nullptr) return false;
    const int expected = pointerRevision_ == overlay.revision ? pointerButton_ : overlay.button;
    if (match->number == expected) return false;
    pointerRevision_ = overlay.revision;
    pointerButton_ = match->number;
    return enqueue(QueuedInput{InputKind::Pointer, QJsonObject{
        {QStringLiteral("kind"), QStringLiteral("pointer")},
        {QStringLiteral("x"), x},
        {QStringLiteral("y"), y},
    }});
}

bool DiscMenuClient::activate(int x, int y)
{
    if (x < 0 || x > 1919 || y < 0 || y > 1919) return false;
    flash();
    return enqueue(QueuedInput{InputKind::Activate, QJsonObject{
        {QStringLiteral("kind"), QStringLiteral("activate")},
        {QStringLiteral("x"), x},
        {QStringLiteral("y"), y},
    }});
}

bool DiscMenuClient::returnToMenu(double seconds)
{
    if (!live() || status() != QStringLiteral("content") || !session_ || !session_->title) return false;
    const double position = std::min(86400.0, std::max(0.0, std::round(seconds * 1000.0) / 1000.0));
    callingMenu_ = true;
    const bool accepted = enqueue(QueuedInput{InputKind::Menu, QJsonObject{
        {QStringLiteral("kind"), QStringLiteral("menu")},
        {QStringLiteral("menu"), QStringLiteral("root")},
        {QStringLiteral("title"), session_->title->number},
        {QStringLiteral("seconds"), position},
    }});
    if (!accepted) callingMenu_ = false;
    emit stateChanged();
    return accepted;
}

bool DiscMenuClient::togglePopup(double seconds)
{
    if (!live() || status() != QStringLiteral("content") || !session_ || !session_->title) return false;
    const double position = std::min(86400.0, std::max(0.0, std::round(seconds * 1000.0) / 1000.0));
    return enqueue(QueuedInput{InputKind::Popup, QJsonObject{
        {QStringLiteral("kind"), QStringLiteral("popup")},
        {QStringLiteral("title"), session_->title->number},
        {QStringLiteral("seconds"), position},
    }});
}

void DiscMenuClient::titleEnded()
{
    if (!live() || status() != QStringLiteral("content") || !session_ || !session_->title) return;
    if (session_->title->sequence == endedTitle_) return;
    endedTitle_ = session_->title->sequence;
    endUnsent_ = false;
    if (!enqueue(QueuedInput{InputKind::Ended, QJsonObject{
            {QStringLiteral("kind"), QStringLiteral("ended")},
            {QStringLiteral("title"), session_->title->number},
        }})) {
        endUnsent_ = true;
    }
}

void DiscMenuClient::failPlayback()
{
    fail(QStringLiteral("The disc menu video could not be played. Close it and open it again."));
}

bool DiscMenuClient::enqueue(const QueuedInput &input)
{
    if (!live() || !takes(input.kind)) return false;
    if (input.kind == InputKind::Pointer && !inputs_.isEmpty()
        && inputs_.last().kind == InputKind::Pointer) {
        inputs_.last() = input;
    } else {
        inputs_.push_back(input);
    }
    drain();
    return true;
}

void DiscMenuClient::drain()
{
    if (sending_ || inputs_.isEmpty() || !live() || !session_ || requestId_.isEmpty() || api_ == nullptr) return;
    const QueuedInput input = inputs_.takeFirst();
    if (!takes(input.kind)) {
        drain();
        return;
    }
    sending_ = true;
    const int generation = generation_;
    const QString sessionId = session_->id;
    const QString path = query(QStringLiteral("/api/disc-menus/") + encodedId(sessionId)
                               + QStringLiteral("/input"));
    QPointer<DiscMenuClient> self(this);
    api_->postJson(path, input.body, [self, generation, input](const core::ApiResponse &response) {
        if (!self || generation != self->generation_) return;
        self->sending_ = false;
        if (response.ok) {
            if (input.kind == InputKind::Ended) self->endUnsent_ = false;
            if (!self->notice_.isEmpty()) {
                self->notice_.clear();
                emit self->noticeChanged();
            }
            const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
            if (!data.isEmpty()) self->applySession(data);
            if (generation != self->generation_) return;
            if (!self->pushLive_ && self->live()) self->poll();
            self->drain();
            return;
        }
        if (response.status == 404 || response.status == 410) {
            self->failClosed();
            return;
        }
        if (input.kind == InputKind::Ended) {
            if (requestRetriable(response)) self->endUnsent_ = true;
        } else {
            if (input.kind == InputKind::Menu) self->callingMenu_ = false;
            self->notice_ = QStringLiteral("That choice did not reach the disc menu. Try again.");
            emit self->noticeChanged();
            emit self->stateChanged();
            self->poll();
        }
        self->drain();
    });
}

void DiscMenuClient::flash()
{
    if (!accepting() || !session_ || !session_->overlay) return;
    if (overlayActionImage_.isEmpty() || overlayActionRevision_ != session_->overlay->revision) return;
    if (activatedRevision_ == session_->overlay->revision) return;
    activatedRevision_ = session_->overlay->revision;
    emit overlayChanged();
}

int DiscMenuClient::pollInterval() const
{
    if (readFailing_) return fastPollMs_;
    if (pushLive_) return pushedPollMs_;
    if (session_ && session_->status == QStringLiteral("content")) return contentPollMs_;
    return fastPollMs_;
}

void DiscMenuClient::schedulePoll()
{
    pollTimer_.stop();
    if (live()) pollTimer_.start(pollInterval());
}

void DiscMenuClient::poll()
{
    if (!live() || !session_ || requestId_.isEmpty() || api_ == nullptr) return;
    if (polling_) {
        pollAgain_ = true;
        return;
    }
    pollTimer_.stop();
    polling_ = true;
    const int generation = generation_;
    const qint64 nowBefore = QDateTime::currentMSecsSinceEpoch();
    QPointer<DiscMenuClient> self(this);
    api_->get(showPath(), [self, generation, nowBefore](const core::ApiResponse &response) {
        if (!self || generation != self->generation_) return;
        self->polling_ = false;
        if (!self->live()) return;
        if (response.ok && response.json.isObject()) {
            const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
            self->readFailing_ = false;
            self->lastReadMs_ = QDateTime::currentMSecsSinceEpoch();
            if (!self->applySession(data) && self->live()) {
                self->schedulePoll();
                return;
            }
            if (generation != self->generation_) return;
            self->resendEnd();
            if (self->pollAgain_) {
                self->pollAgain_ = false;
                self->poll();
            } else {
                self->schedulePoll();
            }
            return;
        }
        self->pollAgain_ = false;
        if (response.status == 404 || response.status == 410) {
            self->failClosed();
            return;
        }
        if (QDateTime::currentMSecsSinceEpoch() - self->lastReadMs_ >= self->lostAfterMs_) {
            self->fail(self->lostMessage());
            return;
        }
        self->readFailing_ = true;
        self->schedulePoll();
    });
}

void DiscMenuClient::resendEnd()
{
    if (!endUnsent_) return;
    if (!live() || status() != QStringLiteral("content") || !session_ || !session_->title) {
        endUnsent_ = false;
        return;
    }
    if (session_->title->sequence != endedTitle_) {
        endUnsent_ = false;
        return;
    }
    endUnsent_ = false;
    enqueue(QueuedInput{InputKind::Ended, QJsonObject{
        {QStringLiteral("kind"), QStringLiteral("ended")},
        {QStringLiteral("title"), session_->title->number},
    }});
}

void DiscMenuClient::sendWatch()
{
    if (socket_ == nullptr || !socket_->isConnected() || !live() || !session_ || requestId_.isEmpty()) return;
    socket_->send(QJsonObject{
        {QStringLiteral("type"), QStringLiteral("disc_menu.watch")},
        {QStringLiteral("sessionId"), session_->id},
        {QStringLiteral("requestId"), requestId_},
    });
}

void DiscMenuClient::unwatch()
{
    if (socket_ == nullptr || !socket_->isConnected() || !session_) return;
    socket_->send(QJsonObject{
        {QStringLiteral("type"), QStringLiteral("disc_menu.unwatch")},
        {QStringLiteral("sessionId"), session_->id},
    });
}

void DiscMenuClient::onSocketConnected()
{
    sendWatch();
}

void DiscMenuClient::onSocketDisconnected()
{
    if (pushLive_) pushDown();
    else schedulePoll();
}

void DiscMenuClient::pushDown()
{
    if (!pushLive_) return;
    pushLive_ = false;
    if (live()) poll();
}

void DiscMenuClient::handleMessage(const QJsonObject &message)
{
    if (!session_ || !live()) return;
    const QString type = message.value(QStringLiteral("type")).toString();
    if (type == QStringLiteral("disc_menu.state")) {
        const QJsonObject data = message.value(QStringLiteral("data")).toObject();
        if (data.value(QStringLiteral("id")).toString() != session_->id) return;
        const bool wasLive = pushLive_;
        pushLive_ = true;
        applySession(data);
        if (!wasLive) schedulePoll();
        return;
    }
    if (type == QStringLiteral("disc_menu.watch_refused")) {
        if (message.value(QStringLiteral("sessionId")).toString() == session_->id) pushDown();
    }
}

void DiscMenuClient::loadOverlay()
{
    if (!live() || !session_ || !session_->overlay) {
        clearOverlayImages();
        return;
    }
    const DiscMenuOverlay &overlay = *session_->overlay;
    if (overlayLoadedRevision_ == overlay.revision) return;
    abortOverlayLoad();
    overlayLoadedRevision_ = 0;
    overlayImageRevision_ = 0;
    overlayActionRevision_ = 0;
    overlayImage_ = QUrl();
    overlayActionImage_ = QUrl();
    if (api_ == nullptr) return;
    const int serial = overlayLoadSerial_;
    const int generation = generation_;
    const QString sessionId = session_->id;
    const QString overlayPath = query(QStringLiteral("/api/disc-menus/") + encodedId(sessionId)
                                      + QStringLiteral("/overlays/") + QString::number(overlay.revision));
    QPointer<DiscMenuClient> self(this);
    core::ApiRequest request;
    request.method = "GET";
    request.path = overlayPath;
    api_->send(request, [self, generation, serial, overlay](const core::ApiResponse &response) {
        if (!self || generation != self->generation_ || serial != self->overlayLoadSerial_) return;
        if (!response.ok || response.body.isEmpty()) {
            self->fail(QStringLiteral("The disc menu overlay could not be loaded. Close it and open it again."));
            return;
        }
        const QString oldPath = self->overlayImagePath_;
        const QUrl url = self->writeMedia(QStringLiteral("overlay-%1").arg(overlay.revision), response.body);
        if (!url.isValid() || url.isEmpty()) {
            self->fail(QStringLiteral("The disc menu overlay could not be loaded. Close it and open it again."));
            return;
        }
        self->overlayImagePath_ = url.toLocalFile();
        self->overlayImage_ = url;
        self->overlayImageRevision_ = overlay.revision;
        self->overlayLoadedRevision_ = overlay.revision;
        if (!oldPath.isEmpty() && oldPath != self->overlayImagePath_) QFile::remove(oldPath);
        if (!overlay.actionUrl.isEmpty()) {
            self->loadActionOverlay(overlay.revision, generation, serial);
        } else {
            self->overlayActionRevision_ = 0;
            self->overlayActionImage_ = QUrl();
            if (!self->overlayActionImagePath_.isEmpty()) {
                QFile::remove(self->overlayActionImagePath_);
                self->overlayActionImagePath_.clear();
            }
        }
        emit self->overlayChanged();
    });
}

void DiscMenuClient::loadActionOverlay(int revision, int generation, int serial)
{
    if (api_ == nullptr || !session_) return;
    const QString sessionId = session_->id;
    const QString path = query(QStringLiteral("/api/disc-menus/") + encodedId(sessionId)
                               + QStringLiteral("/overlays/") + QString::number(revision)
                               + QStringLiteral("/action"));
    QPointer<DiscMenuClient> self(this);
    core::ApiRequest request;
    request.method = "GET";
    request.path = path;
    api_->send(request, [self, generation, serial, revision](const core::ApiResponse &response) {
        if (!self || generation != self->generation_ || serial != self->overlayLoadSerial_) return;
        if (!response.ok || response.body.isEmpty()) {
            self->fail(QStringLiteral("The disc menu overlay could not be loaded. Close it and open it again."));
            return;
        }
        const QString oldPath = self->overlayActionImagePath_;
        const QUrl url = self->writeMedia(QStringLiteral("action-%1").arg(revision), response.body);
        if (!url.isValid() || url.isEmpty()) {
            self->fail(QStringLiteral("The disc menu overlay could not be loaded. Close it and open it again."));
            return;
        }
        self->overlayActionImagePath_ = url.toLocalFile();
        self->overlayActionImage_ = url;
        self->overlayActionRevision_ = revision;
        if (!oldPath.isEmpty() && oldPath != self->overlayActionImagePath_) QFile::remove(oldPath);
        emit self->overlayChanged();
    });
}

void DiscMenuClient::clearOverlayImages()
{
    abortOverlayLoad();
    clearOverlayFiles();
    overlayLoadedRevision_ = 0;
    overlayImageRevision_ = 0;
    overlayActionRevision_ = 0;
    overlayImage_ = QUrl();
    overlayActionImage_ = QUrl();
    activatedRevision_ = 0;
}

void DiscMenuClient::clearPresentation()
{
    abortPresentationLoad();
    clearPresentationFile();
    presentationSource_ = QUrl();
    presentationSequence_ = 0;
    presentationMode_.clear();
    presentationLoop_ = false;
    presentationStillSeconds_ = 0;
}

void DiscMenuClient::abortOverlayLoad()
{
    ++overlayLoadSerial_;
}

QUrl DiscMenuClient::writeMedia(const QString &prefix, const QByteArray &bytes)
{
    if (!mediaDir_ || !mediaDir_->isValid()) mediaDir_ = std::make_unique<QTemporaryDir>();
    if (!mediaDir_ || !mediaDir_->isValid()) return {};
    const QString path = mediaDir_->filePath(QStringLiteral("%1-%2").arg(prefix).arg(++mediaFileSerial_));
    QFile file(path);
    if (!file.open(QIODevice::WriteOnly | QIODevice::Truncate)) return {};
    if (file.write(bytes) != bytes.size()) {
        file.close();
        QFile::remove(path);
        return {};
    }
    file.close();
    return QUrl::fromLocalFile(path);
}

DiscMenuPresentation DiscMenuClient::targetPresentation() const
{
    if (!session_ || session_->presentations.isEmpty()) return {};
    const QList<DiscMenuPresentation> &presentations = session_->presentations;
    if (cursor_.sequence <= 0) return presentations.first();
    const DiscMenuPresentation *current = nullptr;
    for (const DiscMenuPresentation &presentation : presentations) {
        if (presentation.sequence == cursor_.sequence) {
            current = &presentation;
            break;
        }
    }
    if (current == nullptr) return presentations.first();
    if (cursor_.ended && stillOrOncePasses(*current)) {
        for (const DiscMenuPresentation &presentation : presentations) {
            if (presentation.sequence > current->sequence && presentation.ready) return presentation;
        }
    }
    return *current;
}

bool DiscMenuClient::canSkip() const
{
    if (!live() || !session_) return false;
    const DiscMenuPresentation target = targetPresentation();
    const DiscMenuPresentation *last = nullptr;
    for (const DiscMenuPresentation &presentation : session_->presentations) {
        if (presentation.ready) last = &presentation;
    }
    return last != nullptr && last->sequence != target.sequence;
}

void DiscMenuClient::present()
{
    if (!live() || !session_ || api_ == nullptr) return;
    const DiscMenuPresentation target = targetPresentation();
    if (target.sequence <= 0 || !target.ready) {
        if (!presentationSource_.isEmpty() && presentationSequence_ != target.sequence) {
            abortPresentationLoad();
            clearPresentationFile();
            presentationSource_ = QUrl();
            presentationSequence_ = 0;
            presentationMode_.clear();
            presentationLoop_ = false;
            presentationStillSeconds_ = 0;
            emit presentationChanged();
        }
        return;
    }
    if (presentationSequence_ == target.sequence && !presentationSource_.isEmpty()) return;
    abortPresentationLoad();
    const int serial = presentationLoadSerial_;
    const int generation = generation_;
    const QString sessionId = session_->id;
    const QString path = query(QStringLiteral("/api/disc-menus/") + encodedId(sessionId)
                               + QStringLiteral("/presentations/") + QString::number(target.sequence));
    QPointer<DiscMenuClient> self(this);
    core::ApiRequest request;
    request.method = "GET";
    request.path = path;
    api_->send(request, [self, generation, serial, target](const core::ApiResponse &response) {
        if (!self || generation != self->generation_ || serial != self->presentationLoadSerial_) return;
        if (!response.ok || response.body.isEmpty()) {
            self->fail(QStringLiteral("The disc menu video could not be loaded. Close it and open it again."));
            return;
        }
        const QString oldPath = self->presentationPath_;
        const QUrl url = self->writeMedia(QStringLiteral("presentation-%1").arg(target.sequence), response.body);
        if (!url.isValid() || url.isEmpty()) {
            self->fail(QStringLiteral("The disc menu video could not be loaded. Close it and open it again."));
            return;
        }
        self->presentationPath_ = url.toLocalFile();
        self->presentationSource_ = url;
        self->presentationSequence_ = target.sequence;
        self->presentationMode_ = target.mode;
        self->presentationLoop_ = target.mode == QStringLiteral("loop");
        self->presentationStillSeconds_ = target.stillSeconds ? int(std::lround(*target.stillSeconds * 1000.0)) : 0;
        if (!oldPath.isEmpty() && oldPath != self->presentationPath_) QFile::remove(oldPath);
        if (self->presentationHandler_) self->presentationHandler_(url, target);
        emit self->presentationRequested(url, self->presentationLoop_, target.sequence);
        emit self->presentationChanged();
    });
}

void DiscMenuClient::abortPresentationLoad()
{
    ++presentationLoadSerial_;
}

bool DiscMenuClient::skipToMenu()
{
    if (!live() || !session_) return false;
    const DiscMenuPresentation *last = nullptr;
    for (const DiscMenuPresentation &presentation : session_->presentations) {
        if (presentation.ready) last = &presentation;
    }
    if (last == nullptr) return false;
    cursor_ = Cursor{last->sequence, false};
    present();
    emit presentationChanged();
    return true;
}

void DiscMenuClient::presentationEnded(int sequence)
{
    if (!live() || !session_) return;
    if (presentationSequence_ != sequence) return;
    const DiscMenuPresentation target = targetPresentation();
    if (target.sequence != sequence) return;
    cursor_ = Cursor{sequence, true};
    present();
    emit presentationChanged();
}

void DiscMenuClient::clearOverlayFiles()
{
    if (!overlayImagePath_.isEmpty()) QFile::remove(overlayImagePath_);
    if (!overlayActionImagePath_.isEmpty()) QFile::remove(overlayActionImagePath_);
    overlayImagePath_.clear();
    overlayActionImagePath_.clear();
}

void DiscMenuClient::clearPresentationFile()
{
    if (!presentationPath_.isEmpty()) QFile::remove(presentationPath_);
    presentationPath_.clear();
}

} // namespace baander::playback
