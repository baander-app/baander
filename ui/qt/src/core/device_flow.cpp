#include "core/device_flow.h"

#include "core/box_config.h"
#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

namespace baander::core {

namespace {

std::string deviceNameOr(const QString &name)
{
    return toCore(name.isEmpty() ? defaultDeviceName() : name);
}

} // namespace

QVariantList qrRows(const client::QrCode &code)
{
    QVariantList rows;
    for (const auto &row : code) {
        QVariantList cells;
        for (const bool dark : row) cells.append(dark);
        rows.append(QVariant(cells));
    }
    return rows;
}

DeviceFlow::DeviceFlow(ApiClient *api, KeyStorage &keyStorage, MemberStore &memberStore, QObject *parent)
    : QObject(parent)
    , api_(api)
    , flow_(appLoop(), api->coreClient(), keyStorage.core(), memberStore.core(),
            {.id = kTvDeviceClientId.data(), .scopes = kTvDeviceScopes.data(), .deviceName = deviceNameOr({})})
{
    scope_.connect(flow_.stateChanged, [this] { emit stateChanged(); });
    scope_.connect(flow_.codeChanged, [this] {
        qrMatrix_ = flow_.code() ? qrRows(flow_.code()->qr) : QVariantList();
        emit codeChanged();
    });
    scope_.connect(flow_.errorChanged, [this] { emit errorChanged(); });
    scope_.connect(flow_.noticeChanged, [this] { emit noticeChanged(); });
    scope_.connect(flow_.mismatchChanged, [this] { emit mismatchChanged(); });
    scope_.connect(flow_.memberSignedIn, [this](const std::string &memberId) { emit memberSignedIn(toQt(memberId)); });
    scope_.connect(flow_.subjectMismatch, [this](const std::string &memberId, const std::string &subject, const std::string &displayName) {
        emit subjectMismatch(toQt(memberId), toQt(subject), toQt(displayName));
    });
    scope_.connect(flow_.failed, [this](const std::string &message) { emit failed(toQt(message)); });
}

QString DeviceFlow::stateName() const
{
    switch (state()) {
    case State::Idle: return QStringLiteral("idle");
    case State::RequestingCode: return QStringLiteral("requesting");
    case State::WaitingForApproval: return QStringLiteral("waiting");
    case State::ServerUnreachable: return QStringLiteral("serverUnreachable");
    case State::SubjectMismatch: return QStringLiteral("mismatch");
    case State::Failed: return QStringLiteral("failed");
    case State::Completed: return QStringLiteral("completed");
    }
    return {};
}

QString DeviceFlow::userCode() const { return flow_.code() ? toQt(flow_.code()->userCode) : QString(); }
QString DeviceFlow::verificationUri() const { return flow_.code() ? toQt(flow_.code()->verificationUri) : QString(); }
QString DeviceFlow::verificationUriComplete() const { return flow_.code() ? toQt(flow_.code()->verificationUriComplete) : QString(); }
QString DeviceFlow::errorMessage() const { return toQt(flow_.error()); }
QString DeviceFlow::notice() const { return toQt(flow_.notice()); }
QString DeviceFlow::mismatchDisplayName() const { return toQt(flow_.mismatchDisplayName()); }

void DeviceFlow::startNewMemberSignIn(const QString &deviceName)
{
    flow_.setDeviceName(deviceNameOr(deviceName));
    flow_.startNewMemberSignIn();
}

void DeviceFlow::startReapproval(const QString &memberId, const QString &deviceName)
{
    flow_.setDeviceName(deviceNameOr(deviceName));
    flow_.startReapproval(toCore(memberId));
}

} // namespace baander::core
