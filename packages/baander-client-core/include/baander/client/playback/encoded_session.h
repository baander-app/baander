#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/timer.h"
#include "baander/client/media/stream_signing.h"

#include <expected>
#include <functional>
#include <optional>
#include <set>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

/**
 * The server's session for a stream that needsSigning(). It asks for the session, waits until the
 * stream can be played, moves it to another position and keeps it from expiring while it plays.
 *
 * An answer causes one event at most, as its last act, so an event may open another session or
 * delete this one.
 */
class EncodedSession
{
public:
    static constexpr milliseconds kPollInterval{500};
    /** While a worker prepares the subtitle that the picture will hold. */
    static constexpr milliseconds kSubtitlePollInterval{2000};
    /** For the first playable segments, after an open and after each move. Preparing a subtitle does not count. */
    static constexpr milliseconds kReadyTimeout{90'000};
    /** The server ends a session that nobody asks for. */
    static constexpr milliseconds kHeartbeatInterval{30'000};

    struct Events
    {
        /** The stream plays from its address, for the position and the pause it was last asked for with. */
        std::function<void(const SignedStream &)> ready;
        /** The server is not ready. The stage says what it does, and is empty when it names nothing. */
        std::function<void(const std::string &stage)> preparing;
        /**
         * The server has ended the session because nobody asked for it, for example while the device
         * slept. `proven` means that it had been kept alive before.
         */
        std::function<void(const Failure &, bool proven)> expired;
        /** `outage` means that the server had gone when the session was given up. */
        std::function<void(const Failure &, bool outage)> failed;
        /** The server has answered to the end of every session, or cannot be reached. */
        std::function<void()> released{};
    };

    EncodedSession(Loop &loop, Events events);
    ~EncodedSession() { release(); }

    /** The member's client, which stays alive until it is replaced, or none. Forgets the session of the one before. */
    void setApiClient(ApiClient *api);

    /**
     * Opens a session in place of the one there is, where the request says. The one that the server has `begun` already,
     * for the jobs that the request then names, goes on instead.
     */
    void open(StreamSignRequest request, const std::string &begun = {});
    /** Continues at another position; `ready` follows with the new stream. A later move replaces one on its way. */
    void moveTo(double position, bool paused);
    /** Tells the server that the viewer paused or went on here. */
    void setPaused(bool paused, double position);
    /** Ends the session at the server, also one that the server has yet to name. Only `released` follows. */
    void release();
    /** Ends a session that the server has begun for this request, although nobody waits for it any more. */
    void abandon(const std::string &sessionId, const std::string &requestId);
    /**
     * Calls back once no end of a session of this request is on its way. The server ends all of them with any one, so
     * whatever begins before that is lost. A later call replaces the one that waits.
     */
    void afterEnd(const std::string &requestId, std::function<void()> next);
    /** The server has yet to answer to the end of a session. A program that quits before may leave it running. */
    bool isReleasing() const { return releasing_ > 0; }

    /** open() was called, and nothing has ended the session. */
    bool isOpen() const { return request_.has_value(); }
    /** The server has a session. */
    bool isRunning() const { return !sessionId_.empty() && !jobIds_.empty(); }

private:
    void sign();
    void signAnswered(const std::expected<SignedStream, SignRefusal> &answer);
    void signRefused(const SignRefusal &refusal);
    /** The answer to an opening request comes after release(). */
    void openedTooLate(const std::string &sessionId, const std::string &requestId);
    void endAtServer(const std::string &sessionId, const std::string &requestId);
    void releaseAnswered();
    void keep(const SignedStream &stream);
    void waitForNextSign(const std::string &stage, bool outage = false);
    void move();
    void moveAnswered(const ApiAnswer &answer, double sentPosition);
    void tellPause();
    void sendHeartbeat();
    /** Ends the session here and tells the reason, with nothing after it. */
    void end(const Failure &failure, bool outage = false);
    void sendControl(const char *action, double position, bool identified, ApiClient::Callback done);

    Loop &loop_;
    Events events_;
    ApiClient *api_ = nullptr;

    std::optional<StreamSignRequest> request_;
    std::string sessionId_;
    std::vector<std::string> jobIds_;
    /** The server has yet to answer the request that opens the session. */
    bool opening_ = false;
    MonotonicTime deadline_{};
    /** The viewer moved before the server had a session to move. */
    bool movePending_ = false;
    bool moving_ = false;
    bool proven_ = false;
    /** The server began the session itself, and has yet to say whether it is paused as the viewer wants it. */
    bool pauseUntold_ = false;
    int releasing_ = 0;
    /** The requests of the sessions whose end the server has yet to confirm, and what waits for one of them. */
    std::multiset<std::string> ending_;
    std::pair<std::string, std::function<void()>> afterEnd_;

    Timer poll_;
    Timer heartbeat_;
    /** The one request that prepares the stream. */
    Scope preparation_;
    Scope heartbeats_;
    Scope releases_;
};

} // namespace baander::client
