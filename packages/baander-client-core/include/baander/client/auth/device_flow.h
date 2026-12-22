#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/auth/member_store.h"
#include "baander/client/auth/pending_key.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/qr_code.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <expected>
#include <memory>
#include <optional>
#include <string>
#include <utility>

namespace baander::client {

/**
 * The sign-in of a shared device such as a television (RFC 8628). It shows a code that a member approves
 * on another device, asks the server at the interval it wants whether they did, and stores the member. A
 * code that expires or is denied is replaced, and a server that cannot be reached is asked again.
 *
 * It uses its API client alone: the client's key and tokens are those of the sign-in.
 */
class DeviceFlow
{
public:
    enum class State {
        Idle,
        RequestingCode,
        WaitingForApproval,
        ServerUnreachable,
        /** Another account than the expected one approved, and is not signed in. */
        SubjectMismatch,
        Failed,
        Completed,
    };

    /** The client as the server knows it. */
    struct Client
    {
        std::string id;
        /** Separated by spaces. */
        std::string scopes;
        /** The server lists the sign-in under it. */
        std::string deviceName;
    };

    /** What the device shows while it waits. */
    struct Code
    {
        std::string userCode;
        std::string verificationUri;
        /** With the code in it. */
        std::string verificationUriComplete;
        /** Of the complete address. */
        QrCode qr;

        friend bool operator==(const Code &, const Code &) = default;
    };

    DeviceFlow(Loop &loop, ApiClient &api, KeyStorage &keys, MemberStore &members, Client client);
    ~DeviceFlow();

    State state() const { return state_; }
    const std::optional<Code> &code() const { return code_; }
    /** The time between two polls, 0 without a code. */
    seconds interval() const { return interval_; }
    const std::string &error() const { return error_; }
    const std::string &notice() const { return notice_; }
    /** The account that approved instead of the expected one. */
    const std::string &mismatchDisplayName() const { return mismatchDisplayName_; }

    void setDeviceName(std::string name) { client_.deviceName = std::move(name); }
    void startNewMemberSignIn();
    /** Signs in a stored member again with the key they have. */
    void startReapproval(std::string memberId);
    /** Asks a server that could not be reached at once, or starts the last sign-in again. */
    void retryNow();
    void cancel();
    /** A device that does not show the code does not ask either. */
    void setActive(bool active);
    /** Shortens every delay, for tests of an app whose loop runs on a real clock. */
    void setTimeScale(double scale) { timeScale_ = scale; }

    Signal<> stateChanged;
    /** The code or the interval. */
    Signal<> codeChanged;
    Signal<> errorChanged;
    Signal<> noticeChanged;
    Signal<> mismatchChanged;
    Signal<const std::string &> memberSignedIn;
    /** The expected member's id, and the public id and name of the account that approved. */
    Signal<const std::string &, const std::string &, const std::string &> subjectMismatch;
    Signal<const std::string &> failed;

private:
    using Step = void (DeviceFlow::*)();

    void start(std::shared_ptr<DpopKey> key);
    void requestCode();
    void showCode(const ApiAnswer &answer);
    void poll();
    void polled(const ApiAnswer &answer);
    void identify();
    void identified(const ApiAnswer &answer);
    void refuseMismatch(const Member &expected, const Member &approved);
    /** The member's id, or the reason why the member could not be stored. */
    std::expected<std::string, std::string> store(Member approved);
    /** Whether the server could not be asked. The step is then repeated until it can. */
    bool isUnreachable(const ApiAnswer &answer, Step step);
    void fail(const std::string &message);

    void send(ApiRequest request, void (DeviceFlow::*answered)(const ApiAnswer &));
    /** Leaves nothing of the sign-in but what was stored. */
    void release();
    void clearCode();
    void schedulePoll();
    /** Starts the timers of the code that is shown. */
    void resume();
    void pause();
    void startTimer(Timer &timer, milliseconds delay);

    Loop &loop_;
    ApiClient &api_;
    KeyStorage &keys_;
    MemberStore &members_;
    Client client_;

    /** The member who signs in again, empty for a new one. */
    std::string memberId_;
    /** The key of a new member. */
    std::optional<PendingKey> newKey_;

    State state_ = State::Idle;
    std::string deviceCode_;
    std::optional<Code> code_;
    seconds interval_{0};
    /** Nothing while an answer is on its way. */
    std::optional<MonotonicTime> pollDue_;
    MonotonicTime codeExpires_{};
    std::string error_;
    std::string notice_;
    std::string mismatchDisplayName_;

    /** What to repeat while the server cannot be reached. */
    Step retryStep_ = nullptr;
    bool active_ = true;
    double timeScale_ = 1;

    Timer pollTimer_;
    Timer expiryTimer_;
    Timer retryTimer_;
    /** Ends with every new request: the answer of the one before is late. */
    Scope request_;
};

} // namespace baander::client
