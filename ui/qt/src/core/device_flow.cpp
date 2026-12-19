#include "core/device_flow.h"

#include "core/box_config.h"

#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonValue>
#include <QNetworkAccessManager>
#include <QString>
#include <QUrl>
#include <QUuid>

#include <cmath>
#include <functional>
#include <limits>

namespace baander::core {

namespace {

void setString(QString &field, const QString &value, const std::function<void()> &changed)
{
    if (field == value) return;
    field = value;
    changed();
}

} // namespace

DeviceFlow::DeviceFlow(ApiClient *api, KeyStorage &keyStorage, MemberStore &memberStore, QObject *parent)
    : QObject(parent)
    , api_(api)
    , keyStorage_(keyStorage)
    , memberStore_(memberStore)
{
    pollTimer_.setSingleShot(true);
    expiryTimer_.setSingleShot(true);
    retryTimer_.setSingleShot(true);
    connect(&pollTimer_, &QTimer::timeout, this, &DeviceFlow::handlePollTimeout);
    connect(&expiryTimer_, &QTimer::timeout, this, &DeviceFlow::handleExpiryTimeout);
    connect(&retryTimer_, &QTimer::timeout, this, &DeviceFlow::handleRetryTimeout);
    if (api_) api_->setClientId(QString::fromLatin1(kTvDeviceClientId));
}

DeviceFlow::~DeviceFlow()
{
    pollTimer_.stop();
    expiryTimer_.stop();
    retryTimer_.stop();
    removePendingKey();
    if (api_) {
        api_->setTokens(TokenPair{});
        api_->setDpopKey(nullptr);
    }
}

QString DeviceFlow::stateName() const
{
    switch (state_) {
    case State::Idle:
        return QStringLiteral("idle");
    case State::RequestingCode:
        return QStringLiteral("requesting");
    case State::WaitingForApproval:
        return QStringLiteral("waiting");
    case State::ServerUnreachable:
        return QStringLiteral("serverUnreachable");
    case State::SubjectMismatch:
        return QStringLiteral("mismatch");
    case State::Failed:
        return QStringLiteral("failed");
    case State::Completed:
        return QStringLiteral("completed");
    }
    return QStringLiteral("idle");
}

QString DeviceFlow::serverBaseUrl() const
{
    return api_ ? api_->baseUrl().toString() : QString();
}

void DeviceFlow::setActive(bool active)
{
    if (active_ == active) return;
    active_ = active;
    emit activeChanged();
    if (!active_) {
        pollTimer_.stop();
        expiryTimer_.stop();
        retryTimer_.stop();
        return;
    }
    if (retryAction_ != RetryAction::None) {
        dispatchRetry();
        return;
    }
    if (state_ != State::WaitingForApproval || deviceCode_.isEmpty()) return;
    if (codeExpiresAtMs_ > 0 && nowMs() >= codeExpiresAtMs_) {
        renewCode();
        return;
    }
    const qint64 remaining = pollDueAtMs_ > 0 ? pollDueAtMs_ - nowMs() : 0;
    pollTimer_.start(remaining <= 0 ? 0 : qMax<qint64>(1, qRound64(remaining * timeScale_)));
    scheduleExpiry();
}

void DeviceFlow::setTimeScale(double scale)
{
    if (!(scale > 0.0) || !std::isfinite(scale)) return;
    if (qFuzzyCompare(timeScale_, scale)) return;
    timeScale_ = scale;
}

void DeviceFlow::setRetryIntervalSeconds(int seconds)
{
    if (seconds <= 0 || retryIntervalSeconds_ == seconds) return;
    retryIntervalSeconds_ = seconds;
    if (state_ == State::ServerUnreachable && active_) scheduleRetry();
}

void DeviceFlow::startNewMemberSignIn(const QString &deviceName)
{
    clearAttempt(true);
    target_ = Target::NewMember;
    targetMemberId_.clear();
    deviceName_ = deviceName.isEmpty() ? defaultDeviceName() : deviceName;

    const QString keyId = QUuid::createUuid().toString(QUuid::WithoutBraces);
    KeyBackend backend = KeyBackend::File;
    QString error;
    const auto key = keyStorage_.createKey(keyId, &backend, &error);
    if (!key) {
        fail(error.isEmpty() ? QStringLiteral("Could not create a sign-in key.") : error);
        return;
    }
    pendingKeyId_ = keyId;
    pendingKeyBackend_ = backend;
    pendingKeyCreated_ = true;
    pendingKeyKept_ = false;
    key_ = key;
    beginAuthorization();
}

void DeviceFlow::startReapproval(const QString &memberId, const QString &deviceName)
{
    clearAttempt(true);
    target_ = Target::Reapproval;
    targetMemberId_ = memberId;
    deviceName_ = deviceName.isEmpty() ? defaultDeviceName() : deviceName;

    const auto member = memberStore_.find(memberId);
    if (!member) {
        fail(QStringLiteral("The member entry does not exist."));
        return;
    }
    QString error;
    const auto key = keyStorage_.loadKey(member->keyId, member->keyBackend, &error);
    if (!key) {
        fail(error.isEmpty() ? QStringLiteral("Could not load the member's sign-in key.") : error);
        return;
    }
    key_ = key;
    beginAuthorization();
}

void DeviceFlow::retryNow()
{
    if (state_ == State::ServerUnreachable) {
        retryTimer_.stop();
        dispatchRetry();
        return;
    }
    if (state_ == State::Idle || state_ == State::Failed || state_ == State::SubjectMismatch) {
        if (target_ == Target::Reapproval && !targetMemberId_.isEmpty()) {
            startReapproval(targetMemberId_, deviceName_);
        } else {
            startNewMemberSignIn(deviceName_);
        }
    }
}

void DeviceFlow::cancel()
{
    clearAttempt(true);
    target_ = Target::NewMember;
    targetMemberId_.clear();
    deviceName_.clear();
}

void DeviceFlow::beginAuthorization()
{
    if (!api_) {
        fail(QStringLiteral("No API client is available."));
        return;
    }
    if (!api_->baseUrl().isValid() || api_->baseUrl().isEmpty()) {
        fail(QStringLiteral("No server address is configured."));
        return;
    }
    api_->setClientId(QString::fromLatin1(kTvDeviceClientId));
    api_->setDpopKey(key_);
    api_->setTokens(TokenPair{});
    pendingTokens_ = TokenPair{};
    havePendingTokens_ = false;
    retryAction_ = RetryAction::None;
    setString(errorMessage_, QString(), [this] { emit errorChanged(); });
    state_ = State::RequestingCode;
    emit stateChanged();

    const QJsonObject body{
        {QStringLiteral("client_id"), QString::fromLatin1(kTvDeviceClientId)},
        {QStringLiteral("scope"), QString::fromLatin1(kTvDeviceScopes)},
        {QStringLiteral("device_name"), deviceName_.isEmpty() ? defaultDeviceName() : deviceName_},
    };
    ApiRequest request;
    request.method = "POST";
    request.path = QStringLiteral("/api/oauth/device/authorize");
    request.body = QJsonDocument(body).toJson(QJsonDocument::Compact);
    request.contentType = "application/json";
    request.authenticated = false;
    request.dpop = true;

    const quint64 generation = ++requestGeneration_;
    QPointer<DeviceFlow> self(this);
    api_->send(request, [self, generation](const ApiResponse &response) {
        if (!self || self->requestGeneration_ != generation) return;
        self->handleAuthorize(response);
    });
}

void DeviceFlow::handleAuthorize(const ApiResponse &response)
{
    if (requestUnreachable(response)) {
        enterUnreachable(response, RetryAction::Authorize);
        return;
    }
    if (!response.ok) {
        fail(oauthMessage(response, QStringLiteral("The server refused the sign-in request.")));
        return;
    }
    const QJsonObject object = response.json.object();
    const QString deviceCode = object.value(QStringLiteral("device_code")).toString();
    const QString userCode = object.value(QStringLiteral("user_code")).toString();
    const QString verificationUri = object.value(QStringLiteral("verification_uri")).toString();
    QString verificationUriComplete = object.value(QStringLiteral("verification_uri_complete")).toString();
    if (verificationUriComplete.isEmpty()) verificationUriComplete = verificationUri;
    const QJsonValue expiresValue = object.value(QStringLiteral("expires_in"));
    const QJsonValue intervalValue = object.value(QStringLiteral("interval"));
    const int expiresIn = expiresValue.isDouble() ? expiresValue.toInt() : 0;
    const int interval = intervalValue.isDouble() ? intervalValue.toInt() : 0;
    if (deviceCode.isEmpty() || userCode.isEmpty() || verificationUri.isEmpty()
        || verificationUriComplete.isEmpty() || expiresIn <= 0 || interval <= 0) {
        fail(QStringLiteral("The server's sign-in response is incomplete."));
        return;
    }

    QString qrError;
    const QrCode qr = QrCode::encodeText(verificationUriComplete, 4, &qrError);
    if (!qr.isValid()) {
        fail(qrError.isEmpty() ? QStringLiteral("Could not render the sign-in QR code.") : qrError);
        return;
    }

    deviceCode_ = deviceCode;
    userCode_ = userCode;
    verificationUri_ = verificationUri;
    verificationUriComplete_ = verificationUriComplete;
    qr_ = qr;
    expiresInSeconds_ = expiresIn;
    intervalSeconds_ = interval;
    emit intervalSecondsChanged();
    emit codeChanged();
    setString(errorMessage_, QString(), [this] { emit errorChanged(); });
    retryAction_ = RetryAction::None;
    state_ = State::WaitingForApproval;
    emit stateChanged();

    const qint64 now = nowMs();
    codeExpiresAtMs_ = now + qint64(expiresInSeconds_) * 1000;
    scheduleExpiry();
    schedulePoll(intervalSeconds_);
}

void DeviceFlow::poll()
{
    if (!active_ || deviceCode_.isEmpty()) return;
    if (!api_) {
        fail(QStringLiteral("No API client is available."));
        return;
    }
    setString(errorMessage_, QString(), [this] { emit errorChanged(); });
    retryAction_ = RetryAction::None;
    if (state_ != State::WaitingForApproval) {
        state_ = State::WaitingForApproval;
        emit stateChanged();
    }

    const QJsonObject parameters{
        {QStringLiteral("grant_type"), QStringLiteral("urn:ietf:params:oauth:grant-type:device_code")},
        {QStringLiteral("client_id"), QString::fromLatin1(kTvDeviceClientId)},
        {QStringLiteral("device_code"), deviceCode_},
    };
    const quint64 generation = ++requestGeneration_;
    QPointer<DeviceFlow> self(this);
    api_->tokenRequest(parameters, [self, generation](const ApiResponse &response) {
        if (!self || self->requestGeneration_ != generation) return;
        self->handlePoll(response);
    });
}

void DeviceFlow::handlePoll(const ApiResponse &response)
{
    if (requestUnreachable(response)) {
        enterUnreachable(response, RetryAction::Poll);
        return;
    }
    if (response.ok) {
        QString parseError;
        const auto pair = tokenPairFromJson(response.json.object(), QDateTime::currentDateTimeUtc(), {}, &parseError);
        if (!pair) {
            fail(parseError.isEmpty() ? QStringLiteral("The token response is incomplete.") : parseError);
            return;
        }
        pendingTokens_ = *pair;
        havePendingTokens_ = true;
        if (api_) api_->setTokens(pendingTokens_);
        fetchIdentity();
        return;
    }

    const QString error = response.oauthError();
    if (error == QStringLiteral("authorization_pending")) {
        schedulePoll(intervalSeconds_);
        return;
    }
    if (error == QStringLiteral("slow_down")) {
        intervalSeconds_ += 5;
        emit intervalSecondsChanged();
        schedulePoll(intervalSeconds_);
        return;
    }
    if (error == QStringLiteral("access_denied")) {
        setString(notice_, QStringLiteral("The sign-in request was denied. Showing a new code."),
                  [this] { emit noticeChanged(); });
        emit codeDenied();
        clearCode();
        beginAuthorization();
        return;
    }
    if (error == QStringLiteral("expired_token")) {
        clearCode();
        beginAuthorization();
        return;
    }
    fail(oauthMessage(response, QStringLiteral("The server refused the sign-in.")));
}

void DeviceFlow::fetchIdentity()
{
    if (!havePendingTokens_ || !api_) {
        fail(QStringLiteral("No sign-in tokens are available."));
        return;
    }
    api_->setTokens(pendingTokens_);
    retryAction_ = RetryAction::None;
    setString(errorMessage_, QString(), [this] { emit errorChanged(); });
    const quint64 generation = ++requestGeneration_;
    QPointer<DeviceFlow> self(this);
    api_->get(QStringLiteral("/api/auth/me"), [self, generation](const ApiResponse &response) {
        if (!self || self->requestGeneration_ != generation) return;
        self->handleIdentity(response);
    });
}

void DeviceFlow::handleIdentity(const ApiResponse &response)
{
    if (requestUnreachable(response)) {
        enterUnreachable(response, RetryAction::FetchIdentity);
        return;
    }
    if (!response.ok) {
        fail(oauthMessage(response, QStringLiteral("Could not read the approved account.")));
        return;
    }
    const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
    const QString subject = data.value(QStringLiteral("publicId")).toString();
    QString displayName = data.value(QStringLiteral("name")).toString();
    if (subject.isEmpty()) {
        fail(QStringLiteral("The approved account has no public id."));
        return;
    }
    if (displayName.isEmpty()) displayName = subject;
    QString avatar = data.value(QStringLiteral("avatar")).toString();
    if (avatar.isEmpty()) avatar = data.value(QStringLiteral("avatarUrl")).toString();
    completeSignIn(subject, displayName, avatar);
}

void DeviceFlow::completeSignIn(const QString &subject, const QString &displayName, const QString &avatar)
{
    if (target_ == Target::Reapproval) {
        const auto existing = memberStore_.find(targetMemberId_);
        if (!existing) {
            fail(QStringLiteral("The member entry no longer exists."));
            return;
        }
        if (existing->subject != subject) {
            refuseMismatch(subject, displayName);
            return;
        }
        Member member = *existing;
        member.displayName = displayName;
        member.avatar = avatar;
        member.needsApproval = false;
        QString error;
        if (!memberStore_.saveTokens(member.id, pendingTokens_, &error)) {
            fail(error);
            return;
        }
        if (!memberStore_.update(member, &error)) {
            fail(error);
            return;
        }
        finishWithMember(member.id);
        return;
    }

    const auto sameSubject = memberStore_.findBySubject(subject);
    if (sameSubject) {
        Member member = *sameSubject;
        member.displayName = displayName;
        member.avatar = avatar;
        member.needsApproval = false;
        const QString oldKeyId = member.keyId;
        const KeyBackend oldBackend = member.keyBackend;
        member.keyId = pendingKeyId_;
        member.keyBackend = pendingKeyBackend_;
        QString error;
        if (!memberStore_.saveTokens(member.id, pendingTokens_, &error)) {
            fail(error);
            return;
        }
        if (!memberStore_.update(member, &error)) {
            fail(error);
            return;
        }
        if (!oldKeyId.isEmpty() && oldKeyId != pendingKeyId_) {
            QString ignored;
            keyStorage_.removeKey(oldKeyId, oldBackend, &ignored);
        }
        pendingKeyKept_ = true;
        finishWithMember(member.id);
        return;
    }

    Member member;
    member.id = pendingKeyId_;
    member.subject = subject;
    member.displayName = displayName;
    member.avatar = avatar;
    member.keyId = pendingKeyId_;
    member.keyBackend = pendingKeyBackend_;
    member.needsApproval = false;
    QString error;
    if (!memberStore_.add(member, &error)) {
        fail(error);
        return;
    }
    if (!memberStore_.saveTokens(member.id, pendingTokens_, &error)) {
        QString ignored;
        memberStore_.remove(member.id, &ignored);
        fail(error);
        return;
    }
    // The initial add announced the member before its tokens existed; a fresh notification lets
    // the box open that member's live session now that both the entry and its tokens are stored.
    if (!memberStore_.update(member, &error)) {
        QString ignored;
        memberStore_.remove(member.id, &ignored);
        keyStorage_.removeKey(member.keyId, member.keyBackend, &ignored);
        fail(error);
        return;
    }
    pendingKeyKept_ = true;
    finishWithMember(member.id);
}

void DeviceFlow::finishWithMember(const QString &memberId)
{
    pendingTokens_ = TokenPair{};
    havePendingTokens_ = false;
    if (api_) api_->setTokens(TokenPair{});
    key_.reset();
    if (api_) api_->setDpopKey(nullptr);
    pollTimer_.stop();
    expiryTimer_.stop();
    retryTimer_.stop();
    retryAction_ = RetryAction::None;
    clearCode();
    setString(errorMessage_, QString(), [this] { emit errorChanged(); });
    setString(notice_, QString(), [this] { emit noticeChanged(); });
    mismatchMemberId_.clear();
    mismatchSubject_.clear();
    setString(mismatchDisplayName_, QString(), [this] { emit mismatchChanged(); });
    offerAddMember_ = false;
    emit mismatchChanged();
    state_ = State::Completed;
    emit stateChanged();
    emit memberSignedIn(memberId);
}

void DeviceFlow::refuseMismatch(const QString &subject, const QString &displayName)
{
    mismatchMemberId_ = targetMemberId_;
    mismatchSubject_ = subject;
    mismatchDisplayName_ = displayName;
    offerAddMember_ = true;
    emit mismatchChanged();

    if (api_ && havePendingTokens_) {
        api_->setTokens(pendingTokens_);
        const QString token = pendingTokens_.refreshToken.isEmpty() ? pendingTokens_.accessToken
                                                                   : pendingTokens_.refreshToken;
        QPointer<DeviceFlow> self(this);
        api_->postJson(QStringLiteral("/api/oauth/revoke"), QJsonObject{{QStringLiteral("token"), token}},
                       [self](const ApiResponse &) {});
        api_->setTokens(TokenPair{});
    }
    pendingTokens_ = TokenPair{};
    havePendingTokens_ = false;
    key_.reset();
    if (api_) api_->setDpopKey(nullptr);
    pollTimer_.stop();
    expiryTimer_.stop();
    retryTimer_.stop();
    retryAction_ = RetryAction::None;
    clearCode();
    setString(errorMessage_, QString(), [this] { emit errorChanged(); });
    state_ = State::SubjectMismatch;
    emit stateChanged();
    emit subjectMismatch(mismatchMemberId_, subject, displayName);
}

void DeviceFlow::enterUnreachable(const ApiResponse &response, RetryAction action)
{
    retryAction_ = action;
    const QString detail = response.error.isEmpty()
                               ? QStringLiteral("The server cannot be reached.")
                               : QStringLiteral("The server cannot be reached: %1").arg(response.error);
    setString(errorMessage_, detail, [this] { emit errorChanged(); });
    state_ = State::ServerUnreachable;
    emit stateChanged();
    emit serverUnreachable(serverBaseUrl(), detail);
    scheduleRetry();
}

void DeviceFlow::scheduleRetry()
{
    retryTimer_.stop();
    if (!active_ || retryAction_ == RetryAction::None) return;
    retryTimer_.start(scaledDelayMs(retryIntervalSeconds_));
}

void DeviceFlow::dispatchRetry()
{
    const RetryAction action = retryAction_;
    retryAction_ = RetryAction::None;
    switch (action) {
    case RetryAction::Authorize:
        beginAuthorization();
        break;
    case RetryAction::Poll:
        poll();
        break;
    case RetryAction::FetchIdentity:
        fetchIdentity();
        break;
    case RetryAction::None:
        break;
    }
}

void DeviceFlow::fail(const QString &message)
{
    pollTimer_.stop();
    expiryTimer_.stop();
    retryTimer_.stop();
    retryAction_ = RetryAction::None;
    pendingTokens_ = TokenPair{};
    havePendingTokens_ = false;
    removePendingKey();
    key_.reset();
    if (api_) {
        api_->setTokens(TokenPair{});
        api_->setDpopKey(nullptr);
    }
    clearCode();
    setString(errorMessage_, message, [this] { emit errorChanged(); });
    state_ = State::Failed;
    emit stateChanged();
    emit failed(message);
}

void DeviceFlow::renewCode()
{
    clearCode();
    beginAuthorization();
}

void DeviceFlow::schedulePoll(int seconds)
{
    if (!active_) return;
    pollDueAtMs_ = nowMs() + qint64(seconds) * 1000;
    pollTimer_.start(scaledDelayMs(seconds));
}

void DeviceFlow::scheduleExpiry()
{
    if (!active_ || codeExpiresAtMs_ <= 0) return;
    const qint64 remaining = codeExpiresAtMs_ - nowMs();
    if (remaining <= 0) {
        expiryTimer_.start(0);
        return;
    }
    expiryTimer_.start(qMax<qint64>(1, qRound64(remaining * timeScale_)));
}

void DeviceFlow::handlePollTimeout()
{
    if (active_) poll();
}

void DeviceFlow::handleExpiryTimeout()
{
    if (!active_ || state_ != State::WaitingForApproval) return;
    renewCode();
}

void DeviceFlow::handleRetryTimeout()
{
    if (active_) dispatchRetry();
}

void DeviceFlow::clearCode()
{
    const bool hadCode = !deviceCode_.isEmpty() || !qr_.matrix().isEmpty();
    deviceCode_.clear();
    userCode_.clear();
    verificationUri_.clear();
    verificationUriComplete_.clear();
    qr_ = QrCode();
    codeExpiresAtMs_ = 0;
    pollDueAtMs_ = 0;
    intervalSeconds_ = 0;
    pollTimer_.stop();
    expiryTimer_.stop();
    if (hadCode) {
        emit codeChanged();
        emit intervalSecondsChanged();
    }
}

void DeviceFlow::clearAttempt(bool removePendingKeyNow)
{
    pollTimer_.stop();
    expiryTimer_.stop();
    retryTimer_.stop();
    ++requestGeneration_;
    if (removePendingKeyNow) removePendingKey();
    pendingKeyCreated_ = false;
    pendingKeyKept_ = false;
    pendingKeyId_.clear();
    key_.reset();
    if (api_) {
        api_->setTokens(TokenPair{});
        api_->setDpopKey(nullptr);
    }
    pendingTokens_ = TokenPair{};
    havePendingTokens_ = false;
    retryAction_ = RetryAction::None;
    clearCode();
    setString(errorMessage_, QString(), [this] { emit errorChanged(); });
    setString(notice_, QString(), [this] { emit noticeChanged(); });
    mismatchMemberId_.clear();
    mismatchSubject_.clear();
    setString(mismatchDisplayName_, QString(), [this] { emit mismatchChanged(); });
    offerAddMember_ = false;
    emit mismatchChanged();
    state_ = State::Idle;
    emit stateChanged();
}

void DeviceFlow::removePendingKey()
{
    if (!pendingKeyCreated_ || pendingKeyKept_ || pendingKeyId_.isEmpty()) return;
    QString ignored;
    keyStorage_.removeKey(pendingKeyId_, pendingKeyBackend_, &ignored);
    pendingKeyCreated_ = false;
    pendingKeyKept_ = false;
    pendingKeyId_.clear();
}

bool DeviceFlow::requestUnreachable(const ApiResponse &response) const
{
    return response.status == 0 || response.status == 503;
}

QString DeviceFlow::oauthMessage(const ApiResponse &response, const QString &fallback) const
{
    const QString description = response.oauthErrorDescription();
    if (!description.isEmpty()) return description;
    const QString error = response.oauthError();
    if (!error.isEmpty()) return error;
    if (!response.error.isEmpty()) return response.error;
    return fallback;
}

qint64 DeviceFlow::nowMs() const
{
    return QDateTime::currentMSecsSinceEpoch();
}

int DeviceFlow::scaledDelayMs(int seconds) const
{
    const double scaled = double(seconds) * 1000.0 * timeScale_;
    if (scaled <= 1.0) return 1;
    if (scaled >= double(std::numeric_limits<int>::max())) return std::numeric_limits<int>::max();
    return static_cast<int>(qRound64(scaled));
}

} // namespace baander::core
