#pragma once

#include "core/api_client.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_files.h"
#include "core/live_socket.h"
#include "playback/video_playback_engine.h"

#include "baander/client/base/scope.h"
#include "baander/client/playback/disc_menu.h"

#include <QObject>
#include <QString>
#include <QTemporaryDir>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <string>
#include <utility>

namespace baander::playback {

/** A film of the menu's own, as the player is asked for it. */
struct DiscMenuPresentation
{
    int sequence = 0;
    /** `once`, `loop` or `still`. */
    QString mode;
};

/** The client core's DiscMenu on this computer's files, for QML and the app. */
class DiscMenuClient : public QObject
{
    Q_OBJECT
    /** idle, opening, preparing, menu, content, failed or closed. */
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QVariantList presentations READ presentations NOTIFY sessionChanged)
    Q_PROPERTY(QVariantMap overlay READ overlay NOTIFY sessionChanged)
    Q_PROPERTY(QUrl overlayImage READ overlayImage NOTIFY overlayChanged)
    Q_PROPERTY(QUrl overlayActionImage READ overlayActionImage NOTIFY overlayChanged)
    Q_PROPERTY(bool actionActive READ actionActive NOTIFY overlayChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY stateChanged)
    Q_PROPERTY(QString notice READ notice NOTIFY noticeChanged)
    Q_PROPERTY(bool overlayVisible READ overlayVisible NOTIFY stateChanged)
    Q_PROPERTY(bool accepting READ accepting NOTIFY stateChanged)
    Q_PROPERTY(bool titlePlaying READ titlePlaying NOTIFY sessionChanged)
    Q_PROPERTY(bool popupSupported READ popupSupported NOTIFY popupSupportedChanged)
    /** The menu stopped working while a title it started played; the title plays on without it. */
    Q_PROPERTY(bool lostDuringTitle READ lostDuringTitle NOTIFY stateChanged)
    Q_PROPERTY(QUrl presentationSource READ presentationSource NOTIFY presentationChanged)
    Q_PROPERTY(bool canSkip READ canSkip NOTIFY presentationChanged)

public:
    using TitlePlaybackHandler = std::function<void(const VideoPlaybackRequest &)>;
    using PresentationHandler = std::function<void(const QUrl &source, const DiscMenuPresentation &presentation)>;

    explicit DiscMenuClient(QObject *parent = nullptr);

    void setApiClient(core::ApiClient *api);
    void setLiveSocket(core::LiveSocket *socket);
    /** Whether the disc has pop-up menus over its titles, which only a Blu-ray does. */
    void setPopupSupported(bool supported);
    /** Names the player of the menus that are opened from now on. */
    void setRequestId(const QString &requestId) { requestId_ = requestId; }
    void setTitlePlaybackHandler(TitlePlaybackHandler handler) { titleHandler_ = std::move(handler); }
    void setPresentationHandler(PresentationHandler handler) { presentationHandler_ = std::move(handler); }

    QString state() const { return core::toQt(client::discMenuStateName(menu_.state())); }
    QVariantList presentations() const;
    QVariantMap overlay() const;
    QUrl overlayImage() const { return menu_.highlight() ? fileUrl(menu_.highlight()->image) : QUrl(); }
    QUrl overlayActionImage() const { return menu_.highlight() ? fileUrl(menu_.highlight()->pressedImage) : QUrl(); }
    bool actionActive() const { return menu_.isPressed(); }
    QString errorMessage() const { return core::toQt(menu_.errorMessage()); }
    QString notice() const { return core::toQt(menu_.notice()); }
    bool overlayVisible() const { return menu_.isShown(); }
    bool accepting() const { return menu_.takesInput(); }
    bool titlePlaying() const { return menu_.isTitlePlaying(); }
    bool popupSupported() const { return popupSupported_; }
    bool lostDuringTitle() const { return menu_.lostDuringTitle(); }
    QUrl presentationSource() const { return menu_.film() ? fileUrl(menu_.film()->file) : QUrl(); }
    bool canSkip() const { return menu_.canSkip(); }

    Q_INVOKABLE void open(const QString &videoPublicId) { menu_.open(core::toCore(videoPublicId), core::toCore(requestId_)); }
    Q_INVOKABLE void close() { menu_.close(); }
    Q_INVOKABLE bool key(const QString &key) { return menu_.key(core::toCore(key)); }
    Q_INVOKABLE bool pointTo(int x, int y) { return menu_.pointTo(x, y); }
    Q_INVOKABLE bool activate(int x, int y) { return menu_.activate(x, y); }
    Q_INVOKABLE bool skipToMenu() { return menu_.skipToMenu(); }
    Q_INVOKABLE void presentationEnded(int sequence) { menu_.presentationEnded(sequence); }
    Q_INVOKABLE bool returnToMenu(double seconds) { return menu_.returnToMenu(seconds); }
    Q_INVOKABLE bool togglePopup(double seconds) { return menu_.togglePopup(seconds); }
    Q_INVOKABLE void titleEnded() { menu_.titleEnded(); }
    /** The player cannot play the menu's film. */
    Q_INVOKABLE void failPlayback() { menu_.failPresentation(); }

signals:
    void stateChanged();
    void sessionChanged();
    void overlayChanged();
    void noticeChanged();
    void presentationChanged();
    void titleRequested(const QVariantMap &request);
    void menuReappeared();
    void popupSupportedChanged();

private:
    static QUrl fileUrl(const std::string &file) { return file.empty() ? QUrl() : QUrl::fromLocalFile(core::toQt(file)); }
    void menuChanged(const client::DiscMenuChange &change);
    void startTitle();

    TitlePlaybackHandler titleHandler_;
    PresentationHandler presentationHandler_;
    QString requestId_;
    bool popupSupported_ = false;
    QMetaObject::Connection apiDestroyed_;
    QMetaObject::Connection socketDestroyed_;

    QTemporaryDir folder_;
    core::QtFiles files_;
    client::DiscMenu menu_;
    client::Scope scope_;
};

} // namespace baander::playback
