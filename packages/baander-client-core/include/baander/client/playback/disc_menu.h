#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/platform/files.h"
#include "baander/client/playback/video_playback.h"

#include <deque>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** `Content` is a title that the menu started, which plays while the menu waits for the way back. */
enum class DiscMenuState { Idle, Opening, Preparing, Menu, Content, Failed, Closed };

/** `idle`, `opening`, `preparing`, `menu`, `content`, `failed` or `closed`. */
std::string_view discMenuStateName(DiscMenuState state);

/** One film of the menu's own, such as a warning, a transition or the picture behind the buttons. */
struct DiscMenuPresentation
{
    int sequence = 0;
    /** `once`, `loop`, or `still` for a picture that stands. */
    std::string mode;
    /** The shape it is shown in, `4:3` or `16:9`. The pixels of a DVD are not square. */
    std::string aspect;
    int width = 0;
    int height = 0;
    /** The server has encoded it. */
    bool ready = false;
    /** How long the disc shows a still; nothing for one that waits for the viewer. */
    std::optional<double> stillSeconds;

    friend bool operator==(const DiscMenuPresentation &, const DiscMenuPresentation &) = default;
};

struct DiscMenuButton
{
    int number = 0;
    int x1 = 0;
    int y1 = 0;
    int x2 = 0;
    int y2 = 0;

    friend bool operator==(const DiscMenuButton &, const DiscMenuButton &) = default;
};

/** The buttons, and the picture that marks the chosen one. */
struct DiscMenuOverlay
{
    int revision = 0;
    /** The presentation it lies on; 0 for a plane of its own, such as a pop-up menu's. */
    int presentation = 0;
    /** The number of the chosen button. */
    int button = 0;
    std::vector<DiscMenuButton> buttons;
    int width = 0;
    int height = 0;
    /** A menu over the title that plays. */
    bool popup = false;
    /** There is a picture of the chosen button being pressed. */
    bool hasPressedImage = false;

    friend bool operator==(const DiscMenuOverlay &, const DiscMenuOverlay &) = default;
};

/** A title that the disc started. */
struct DiscMenuTitle
{
    std::string videoId;
    int number = 0;
    /** Counts the starts, also those of the same title. */
    int sequence = 0;
    double startSeconds = 0;
    DiscTracks tracks;
};

/** One revision of the menu's session at the server. */
struct DiscMenuSession
{
    std::string id;
    DiscMenuState state = DiscMenuState::Preparing;
    int revision = 0;
    /** Those since the disc last went elsewhere, in the order they play. */
    std::vector<DiscMenuPresentation> presentations;
    std::optional<DiscMenuOverlay> overlay;
    std::optional<DiscMenuTitle> title;
    /** Why it failed, in the server's words. */
    std::string error;
};

/** The film to show, as an MP4 file. */
struct DiscMenuFilm
{
    DiscMenuPresentation presentation;
    std::string file;
};

/** The pictures to lay over the film, as PNG files. */
struct DiscMenuHighlight
{
    /** The one that the pictures were drawn for. The session may be further. */
    DiscMenuOverlay overlay;
    std::string image;
    /** With the chosen button pressed; empty when there is none, or while it is on its way. */
    std::string pressedImage;
};

/** What one action or event changed about the menu. */
struct DiscMenuChange
{
    /** The state, its error, the session, or what the menu takes from the viewer. */
    bool state = false;
    /** Another film is to be shown, or none. */
    bool film = false;
    /** Other pictures lie over the film, or none. */
    bool highlight = false;
    bool notice = false;
    /** The disc shows a menu again after a title. */
    bool menuReturned = false;
    /** The disc starts the title of the session, for which there is titleRequest(). */
    bool titleStarted = false;

    friend bool operator==(const DiscMenuChange &, const DiscMenuChange &) = default;
};

/**
 * The menu of a DVD or a Blu-ray, which the server runs for one player of a member. It opens the
 * session, follows its revisions on the live socket, and reads it over HTTP besides, which keeps the
 * session alive and takes over when the socket fails. It stores the menu's films and pictures as files,
 * sends what the viewer does in its order, and says which title the disc starts. The session stays open
 * while that title plays, so that the disc goes on when the title ends or the viewer calls the menu.
 *
 * A file that is replaced goes after `changed`, so a player may use it until then.
 */
class DiscMenu
{
public:
    /** The folder is for this menu alone, and nothing stays in it. */
    DiscMenu(Loop &loop, Files &files, std::string folder);
    ~DiscMenu();

    /** The member's client, which stays alive until it is replaced, or none. Another one closes the menu of the one before. */
    void setApiClient(ApiClient *api);
    /** The member's socket, which stays alive until it is replaced, or none. */
    void setLiveSocket(LiveSocket *socket);

    /** Opens the menu of the disc that this video comes from. `requestId` names the player at the server; an empty one is made. */
    void open(const std::string &videoId, const std::string &requestId = {});
    void close();

    /** `up`, `down`, `left`, `right` or `enter`. False when the menu does not take it, as for the other actions. */
    bool key(std::string_view name);
    /** Chooses the button under a point of the picture, unless it is the chosen one. */
    bool pointTo(int x, int y);
    /** Presses the button under a point of the picture. */
    bool activate(int x, int y);
    /** Goes on with the last film that is ready, past warnings and transitions. */
    bool skipToMenu();
    /** The film with this number has played to its end. */
    void presentationEnded(int sequence);
    /** The player cannot play the menu's film. */
    void failPresentation();

    /** Calls the disc's menu from this position in the title. */
    bool returnToMenu(double seconds);
    /** Opens the pop-up menu of a Blu-ray over the title, or closes it. */
    bool togglePopup(double seconds);
    /** The title has played to its end, after which the disc decides what follows. */
    void titleEnded();

    DiscMenuState state() const { return state_; }
    const std::string &errorMessage() const { return errorMessage_; }
    /** An input that did not reach the menu, which goes on. */
    const std::string &notice() const { return notice_; }
    /** The last revision, also of a session that has ended. */
    const std::optional<DiscMenuSession> &session() const { return session_; }
    const std::optional<DiscMenuFilm> &film() const { return film_; }
    const std::optional<DiscMenuHighlight> &highlight() const { return highlight_; }
    /** The highlight shows its button pressed, until the next one takes its place. */
    bool isPressed() const;
    /** The menu, its wait or its failure is to be seen, and not the player alone. */
    bool isShown() const;
    /** A menu or a pop-up menu takes keys and the pointer. */
    bool takesInput() const;
    bool canSkip() const;
    bool isTitlePlaying() const { return state_ == DiscMenuState::Content && session_->title.has_value(); }
    /** The menu ended while a title of its own played, which goes on without it. */
    bool lostDuringTitle() const { return lostDuringTitle_; }
    /** What the player is asked for when the disc has started a title. */
    VideoRequest titleRequest() const;

    Signal<const DiscMenuChange &> changed;

private:
    /** Tells the listeners once what a whole action or event changed, when it is over. */
    class Update
    {
    public:
        explicit Update(DiscMenu &menu) : menu_(menu) { ++menu_.updates_; }
        ~Update() { menu_.endUpdate(); }
        Update(const Update &) = delete;
        Update &operator=(const Update &) = delete;

    private:
        DiscMenu &menu_;
    };

    /** Whether the server still has the session, which is then to be closed there. */
    enum class AtServer { Open, Ended };

    /** The place in the list of presentations. */
    struct Cursor
    {
        int sequence = 0;
        /** It has played, and gives way to the next one. */
        bool ended = false;
    };

    /** What was last pointed to, before the server has answered with an overlay that says so. */
    struct Pointed
    {
        int revision = 0;
        int button = 0;
    };

    /** The course of one session. */
    struct Run
    {
        /** The server pushes the revisions. */
        bool pushed = false;
        bool reading = false;
        bool readAgain = false;
        bool readFailing = false;
        MonotonicTime lastRead{};
        std::deque<Json> inputs;
        bool sending = false;
        /** The menu was called, and the disc has not answered yet. */
        bool callingMenu = false;
        Cursor cursor;
        Pointed pointed;
        /** The overlay whose button was pressed. */
        int pressed = 0;
        /** The titles that the player was last asked for, and that last ended there. */
        int startedTitle = 0;
        int endedTitle = 0;
        /** That end did not reach the server. */
        bool endUnsent = false;
    };

    /** A file on its way from the server. */
    struct Load
    {
        int number = 0;
        std::string file;
        std::unique_ptr<FileWriter> writer;
        Connection request;
    };

    void endUpdate();
    /** The server has a session that goes on. */
    bool isLive() const;
    void opened(const ApiAnswer &answer);
    void apply(DiscMenuSession next);
    /** Ends the work for the session, and the session at the server. */
    void end(AtServer session);
    /** Ends the session with nothing left to show of it. */
    void reset();
    void fail(std::string message, AtServer session = AtServer::Open);
    std::string sessionPath(std::string_view rest = {}) const;

    void read();
    void readAnswered(const ApiAnswer &answer);
    void scheduleRead();

    void watch();
    void receive(const Json &message);
    void pushEnded();

    bool takes(const Json &input) const;
    bool give(Json input);
    void sendNext();
    void inputAnswered(const std::string &kind, const ApiAnswer &answer);
    void giveEnd();
    void press();

    /** The presentation that the cursor asks for. */
    const DiscMenuPresentation *target() const;
    /** The menu's film that is ready to be skipped to. */
    const DiscMenuPresentation *lastReady() const;
    void showFilm();
    void showHighlight();
    /** Stores a file of the session. The menu fails with the message when there is none to be had. */
    void load(std::optional<Load> &slot, int number, const std::string &path, const char *ending, const char *failure,
              std::function<void(std::string file)> done);
    void drop(std::optional<Load> &slot);
    void dropFilm();
    void dropHighlight();
    void setNotice(const std::string &notice);

    Loop &loop_;
    Files &files_;
    const std::string folder_;
    ApiClient *api_ = nullptr;
    LiveSocket *socket_ = nullptr;

    DiscMenuState state_ = DiscMenuState::Idle;
    std::string errorMessage_;
    std::string notice_;
    bool lostDuringTitle_ = false;
    std::string requestId_;
    std::optional<DiscMenuSession> session_;
    Run run_;

    std::optional<DiscMenuFilm> film_;
    std::optional<DiscMenuHighlight> highlight_;
    std::optional<Load> filmLoad_;
    std::optional<Load> highlightLoad_;
    int lastFile_ = 0;
    /** Files that nothing here names any more, which go when the listeners have heard of it. */
    std::vector<std::string> dropped_;

    int updates_ = 0;
    DiscMenuChange change_;

    Timer poll_;
    /** The time of one socket. */
    Scope watching_;
    /** The time of one session, from the request that opens it. */
    Scope opening_;
};

} // namespace baander::client
