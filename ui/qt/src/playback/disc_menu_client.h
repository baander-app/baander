#pragma once

#include "core/api_client.h"
#include "core/live_socket.h"
#include "playback/video_playback_engine.h"

#include <QDateTime>
#include <QJsonObject>
#include <QList>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QTimer>
#include <QUrl>
#include <QVariantList>
#include <QVariantMap>

#include <functional>
#include <memory>
#include <optional>

class QTemporaryDir;

namespace baander::playback {

class VideoPlayerSession;

struct DiscMenuPresentation
{
    int sequence = 0;
    QString mode = QStringLiteral("once");
    QString aspect = QStringLiteral("16:9");
    int width = 0;
    int height = 0;
    bool ready = false;
    std::optional<double> stillSeconds;
};

struct DiscMenuButton
{
    int number = 0;
    int x1 = 0;
    int y1 = 0;
    int x2 = 0;
    int y2 = 0;
};

struct DiscMenuOverlay
{
    int revision = 0;
    int presentation = 0;
    int button = 0;
    QList<DiscMenuButton> buttons;
    int width = 0;
    int height = 0;
    bool popup = false;
    QString actionUrl;
};

struct DiscMenuTitle
{
    QString videoPublicId;
    int number = 0;
    int sequence = 0;
    int chapter = 0;
    double startSeconds = 0;
    std::optional<int> audioStream;
    QString audioLanguage;
    std::optional<int> subtitleStream;
    QString subtitleLanguage;
};

struct DiscMenuSession
{
    QString id;
    QString status;
    int revision = 0;
    QList<DiscMenuPresentation> presentations;
    std::optional<DiscMenuOverlay> overlay;
    std::optional<DiscMenuTitle> title;
    QString error;
};

/**
 * One member's server-side disc menu session for the TV player. It creates the session over HTTP,
 * follows revisions over `disc_menu.watch` on the member's live socket with HTTP reads as the
 * fallback, downloads the overlay revision images and presentation videos with the member's
 * DPoP-bound client, serializes menu input, and hands each started disc title to the playback
 * engine seam. Closing releases the session with its `requestId`.
 */
class DiscMenuClient : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString status READ status NOTIFY sessionChanged)
    Q_PROPERTY(QString sessionId READ sessionId NOTIFY sessionChanged)
    Q_PROPERTY(int revision READ revision NOTIFY sessionChanged)
    Q_PROPERTY(QVariantList presentations READ presentations NOTIFY sessionChanged)
    Q_PROPERTY(QVariantMap overlay READ overlay NOTIFY sessionChanged)
    Q_PROPERTY(QVariantMap title READ title NOTIFY sessionChanged)
    Q_PROPERTY(int titleSequence READ titleSequence NOTIFY sessionChanged)
    Q_PROPERTY(int overlayRevision READ overlayRevision NOTIFY sessionChanged)
    Q_PROPERTY(int overlayImageRevision READ overlayImageRevision NOTIFY overlayChanged)
    Q_PROPERTY(QUrl overlayImage READ overlayImage NOTIFY overlayChanged)
    Q_PROPERTY(QUrl overlayActionImage READ overlayActionImage NOTIFY overlayChanged)
    Q_PROPERTY(bool actionActive READ actionActive NOTIFY overlayChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY stateChanged)
    Q_PROPERTY(QString notice READ notice NOTIFY noticeChanged)
    Q_PROPERTY(bool overlayVisible READ overlayVisible NOTIFY stateChanged)
    Q_PROPERTY(bool menuShown READ menuShown NOTIFY stateChanged)
    Q_PROPERTY(bool accepting READ accepting NOTIFY stateChanged)
    Q_PROPERTY(bool titlePlaying READ titlePlaying NOTIFY sessionChanged)
    Q_PROPERTY(bool popupSupported READ popupSupported NOTIFY popupSupportedChanged)
    /** The menu stopped working while a title it started played; the title plays on without it. */
    Q_PROPERTY(bool lostDuringTitle READ lostDuringTitle NOTIFY stateChanged)
    Q_PROPERTY(int currentPresentationSequence READ currentPresentationSequence NOTIFY presentationChanged)
    Q_PROPERTY(QUrl presentationSource READ presentationSource NOTIFY presentationChanged)
    Q_PROPERTY(bool presentationLoop READ presentationLoop NOTIFY presentationChanged)
    Q_PROPERTY(QString presentationMode READ presentationMode NOTIFY presentationChanged)
    Q_PROPERTY(bool canSkip READ canSkip NOTIFY presentationChanged)

public:
    using TitlePlaybackHandler = std::function<void(const VideoPlaybackRequest &)>;
    using PresentationHandler = std::function<void(const QUrl &source, const DiscMenuPresentation &presentation)>;

    explicit DiscMenuClient(QObject *parent = nullptr);
    ~DiscMenuClient() override;

    void setApiClient(core::ApiClient *api);
    core::ApiClient *apiClient() const { return api_.data(); }
    void setLiveSocket(core::LiveSocket *socket);
    core::LiveSocket *liveSocket() const { return socket_.data(); }

    /** Whether the disc has pop-up menus over its titles, which only a Blu-ray does. */
    void setPopupSupported(bool supported);
    bool popupSupported() const { return popupSupported_; }

    void setRequestId(const QString &requestId);
    QString requestId() const { return requestId_; }

    void setTitlePlaybackHandler(TitlePlaybackHandler handler);
    void setPresentationHandler(PresentationHandler handler);
    void setPlayerSession(VideoPlayerSession *session);
    void setPollIntervals(int fastMs, int pushedMs, int contentMs, int lostAfterMs);

    QString state() const { return state_; }
    QString status() const { return session_ ? session_->status : QString(); }
    QString sessionId() const { return session_ ? session_->id : QString(); }
    int revision() const { return session_ ? session_->revision : 0; }
    QVariantList presentations() const;
    QVariantMap overlay() const;
    QVariantMap title() const;
    int titleSequence() const { return session_ && session_->title ? session_->title->sequence : 0; }
    int overlayRevision() const
    {
        return session_ && session_->overlay ? session_->overlay->revision : 0;
    }
    int overlayImageRevision() const { return overlayImageRevision_; }
    QUrl overlayImage() const { return overlayImage_; }
    QUrl overlayActionImage() const { return overlayActionImage_; }
    bool actionActive() const;
    QString errorMessage() const { return errorMessage_; }
    QString notice() const { return notice_; }
    bool overlayVisible() const;
    bool menuShown() const;
    bool accepting() const;
    bool titlePlaying() const;
    bool lostDuringTitle() const { return lostDuringTitle_; }
    int currentPresentationSequence() const { return presentationSequence_; }
    QUrl presentationSource() const { return presentationSource_; }
    bool presentationLoop() const { return presentationLoop_; }
    QString presentationMode() const { return presentationMode_; }
    bool canSkip() const;

    Q_INVOKABLE void open(const QString &videoPublicId);
    Q_INVOKABLE void close();
    Q_INVOKABLE bool key(const QString &key);
    Q_INVOKABLE bool pointTo(int x, int y);
    Q_INVOKABLE bool activate(int x, int y);
    Q_INVOKABLE bool skipToMenu();
    Q_INVOKABLE void presentationEnded(int sequence);
    Q_INVOKABLE bool returnToMenu(double seconds);
    Q_INVOKABLE bool togglePopup(double seconds);
    Q_INVOKABLE void titleEnded();
    Q_INVOKABLE void failPlayback();

signals:
    void stateChanged();
    void sessionChanged();
    void overlayChanged();
    void noticeChanged();
    void presentationChanged();
    void titleRequested(const QVariantMap &request);
    void presentationRequested(const QUrl &source, bool loop, int sequence);
    void menuReappeared();
    void popupSupportedChanged();

private:
    enum class InputKind {
        Key,
        Pointer,
        Activate,
        Menu,
        Ended,
        Popup,
    };

    struct QueuedInput
    {
        InputKind kind = InputKind::Key;
        QJsonObject body;
    };

    struct Cursor
    {
        int sequence = 0;
        bool ended = false;
    };

    void invalidate();
    void halt();
    void releaseSession(const QString &sessionId);
    void sendDelete(const QString &sessionId);
    void fail(const QString &message);
    void failClosed();
    bool live() const;
    bool popupOpen() const;
    bool applySession(const QJsonObject &data);
    void handOffTitle(const DiscMenuTitle &title);
    void schedulePoll();
    int pollInterval() const;
    void poll();
    void resendEnd();
    void sendWatch();
    void unwatch();
    void onSocketConnected();
    void onSocketDisconnected();
    void handleMessage(const QJsonObject &message);
    void pushDown();
    bool takes(InputKind kind) const;
    bool enqueue(const QueuedInput &input);
    void drain();
    void flash();
    void loadOverlay();
    void loadActionOverlay(int revision, int generation, int serial);
    void clearOverlayImages();
    void clearPresentation();
    void abortOverlayLoad();
    void present();
    void abortPresentationLoad();
    void clearOverlayFiles();
    void clearPresentationFile();
    QString showPath() const;
    QString query(const QString &path) const;
    QUrl writeMedia(const QString &prefix, const QByteArray &bytes);
    DiscMenuPresentation targetPresentation() const;
    QString closedMessage() const;
    QString lostMessage() const;

    QPointer<core::ApiClient> api_;
    QPointer<core::LiveSocket> socket_;
    VideoPlayerSession *playerSession_ = nullptr;
    TitlePlaybackHandler titleHandler_;
    PresentationHandler presentationHandler_;

    QString requestId_;
    QString state_ = QStringLiteral("idle");
    QString errorMessage_;
    QString notice_;
    std::optional<DiscMenuSession> session_;
    bool closed_ = false;
    bool released_ = false;
    bool pushLive_ = false;
    bool polling_ = false;
    bool pollAgain_ = false;
    bool readFailing_ = false;
    bool sending_ = false;
    bool endUnsent_ = false;
    bool callingMenu_ = false;
    bool lostDuringTitle_ = false;
    bool popupSupported_ = false;
    int generation_ = 0;
    int handedOffTitle_ = 0;
    int endedTitle_ = 0;
    qint64 lastReadMs_ = 0;

    QTimer pollTimer_;
    int fastPollMs_ = 250;
    int pushedPollMs_ = 5000;
    int contentPollMs_ = 2000;
    int lostAfterMs_ = 45000;

    QList<QueuedInput> inputs_;

    Cursor cursor_;
    int pointerRevision_ = 0;
    int pointerButton_ = 0;
    int activatedRevision_ = 0;

    int overlayLoadSerial_ = 0;
    int overlayImageRevision_ = 0;
    int overlayLoadedRevision_ = 0;
    int overlayActionRevision_ = 0;
    QUrl overlayImage_;
    QUrl overlayActionImage_;
    QString overlayImagePath_;
    QString overlayActionImagePath_;

    int presentationLoadSerial_ = 0;
    int presentationSequence_ = 0;
    int presentationStillSeconds_ = 0;
    QUrl presentationSource_;
    QString presentationPath_;
    bool presentationLoop_ = false;
    QString presentationMode_;

    std::unique_ptr<QTemporaryDir> mediaDir_;
    int mediaFileSerial_ = 0;
};

} // namespace baander::playback
