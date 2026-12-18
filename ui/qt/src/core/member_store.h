#pragma once

#include "core/api_client.h"
#include "core/key_store.h"

#include <QJsonObject>
#include <QList>
#include <QObject>
#include <QString>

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

/**
 * Persists members beside the key store and each member's token chain in a 0600 file.
 * The metadata file holds only identity, key backend and approval state; tokens never sit
 * in it. Removing a member deletes their token file with the entry.
 */
class MemberStore : public QObject
{
    Q_OBJECT

public:
    explicit MemberStore(QString directory = {}, QObject *parent = nullptr);

    QString directory() const { return directory_; }
    QString membersFilePath() const;
    QString tokenFilePath(const QString &memberId) const;

    bool reload(QString *error = nullptr);
    QList<Member> members() const { return members_; }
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
    bool save(QString *error = nullptr);

    QString directory_;
    QList<Member> members_;
};

} // namespace baander::core
