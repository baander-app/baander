#pragma once

#include "core/api_client.h"
#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/tv_client.h"

#include "baander/client/auth/device_flow.h"

#include <QObject>
#include <QPointer>
#include <QString>
#include <QVariantList>

namespace baander::core {

/** The rows of a QR code as lists of booleans, dark modules true. */
QVariantList qrRows(const client::QrCode &code);

/** The client core's DeviceFlow as the built-in TV client, in Qt's types and signals. */
class DeviceFlow : public QObject
{
    Q_OBJECT

public:
    using State = client::DeviceFlow::State;

    DeviceFlow(ApiClient *api, KeyStorage &keyStorage, MemberStore &memberStore, QObject *parent = nullptr);

    client::DeviceFlow &core() { return flow_; }

    State state() const { return flow_.state(); }
    QString stateName() const;
    QString serverBaseUrl() const { return api_->baseUrl().toString(); }
    QString userCode() const;
    QString verificationUri() const;
    QString verificationUriComplete() const;
    QVariantList qrMatrix() const { return qrMatrix_; }
    int intervalSeconds() const { return static_cast<int>(flow_.interval().count()); }
    QString errorMessage() const;
    QString notice() const;
    QString mismatchDisplayName() const;

    void setActive(bool active) { flow_.setActive(active); }
    void setTimeScale(double scale) { flow_.setTimeScale(scale); }

    /** The server lists the sign-in under the device's name, by default that of a TV. */
    void startNewMemberSignIn(const QString &deviceName = {});
    void startReapproval(const QString &memberId, const QString &deviceName = {});
    void retryNow() { flow_.retryNow(); }
    void cancel() { flow_.cancel(); }

signals:
    void stateChanged();
    void serverBaseUrlChanged();
    void codeChanged();
    void errorChanged();
    void noticeChanged();
    void mismatchChanged();
    void memberSignedIn(const QString &memberId);
    void subjectMismatch(const QString &memberId, const QString &subject, const QString &displayName);
    void failed(const QString &message);

private:
    QPointer<ApiClient> api_;
    client::DeviceFlow flow_;
    QVariantList qrMatrix_;
    client::Scope scope_;
};

} // namespace baander::core
