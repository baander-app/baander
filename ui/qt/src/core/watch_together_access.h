#pragma once

#include "core/api_client.h"
#include "core/member_store.h"

#include <QList>
#include <QObject>
#include <QPair>
#include <QString>
#include <QStringList>
#include <QVariantList>

#include <functional>

namespace baander::core {

/**
 * Checks whether each selected member can see a movie, series or episode in their own libraries
 * before playback starts. A member without access is excluded from the group's credit reports
 * and named in the pre-play warning.
 */
class WatchTogetherAccess : public QObject
{
    Q_OBJECT

public:
    using ApiResolver = std::function<ApiClient *(const QString &memberId)>;

    struct Result
    {
        QStringList allowedIds;
        QStringList deniedIds;
        QList<QPair<QString, QString>> deniedMembers; // member id, display name

        QString warningText() const;
        QVariantList excludedMembers() const;
    };

    WatchTogetherAccess(MemberStore &store, ApiResolver apiForMember, QObject *parent = nullptr);

    void setApiResolver(ApiResolver resolver) { apiForMember_ = std::move(resolver); }

    void checkAccess(const QString &titleKind, const QString &titleId, const QStringList &memberIds,
                     std::function<void(const Result &result)> callback);

    static QString requestPath(const QString &titleKind, const QString &titleId);
    static QString warningTextFor(const QList<QPair<QString, QString>> &deniedMembers);

private:
    MemberStore &store_;
    ApiResolver apiForMember_;
};

} // namespace baander::core
