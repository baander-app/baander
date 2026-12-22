#pragma once

#include "core/api_client.h"
#include "core/bridge/qt_storage.h"
#include "core/key_store.h"

#include "baander/client/auth/member_store.h"

#include <QList>
#include <QObject>
#include <QString>
#include <QUrl>

#include <optional>

namespace baander::core {

/** A member kept on the box: identity, DPoP key choice and re-approval mark. */
struct Member
{
    QString id;
    QString subject;
    QString displayName;
    QString avatar;
    QString keyId;
    KeyBackend keyBackend = KeyBackend::File;
    bool needsApproval = false;
};

/** The client core's MemberStore over 0600 files, in Qt's types. */
class MemberStore : public QObject
{
    Q_OBJECT

public:
    /** The directory is the `members` folder of the client's data; by default that of this user. */
    explicit MemberStore(const QString &directory = {}, QObject *parent = nullptr);

    client::MemberStore &core() { return store_; }

    QString directory() const;
    QString membersFilePath() const;
    QString tokenFilePath(const QString &memberId) const;

    /** Members of another server are not listed until its address returns. */
    void setServerBaseUrl(const QUrl &url);

    bool reload(QString *error = nullptr);
    const QList<Member> &members() const { return members_; }
    int count() const { return static_cast<int>(members_.size()); }
    std::optional<Member> find(const QString &id) const;
    std::optional<Member> findBySubject(const QString &subject) const;

    bool add(const Member &member, QString *error = nullptr);
    bool update(const Member &member, QString *error = nullptr);
    bool setNeedsApproval(const QString &id, bool needsApproval, QString *error = nullptr);
    bool remove(const QString &id, QString *error = nullptr);

    bool saveTokens(const QString &memberId, const TokenPair &tokens, QString *error = nullptr);
    std::optional<TokenPair> loadTokens(const QString &memberId, QString *error = nullptr) const;

signals:
    void membersChanged();

private:
    void copyMembers();

    QtPrivateStorage storage_;
    QtLog log_;
    client::MemberStore store_;
    QList<Member> members_;
    client::Scope scope_;
};

} // namespace baander::core
