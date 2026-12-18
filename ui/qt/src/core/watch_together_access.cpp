#include "core/watch_together_access.h"

#include <QJsonObject>
#include <QPointer>
#include <QUrl>
#include <QVariantMap>

#include <memory>

namespace baander::core {

namespace {

QString encodedId(const QString &value)
{
    return QString::fromLatin1(QUrl::toPercentEncoding(value));
}

QStringList joinedNames(const QList<QPair<QString, QString>> &members)
{
    QStringList names;
    for (const auto &entry : members) {
        const QString name = entry.second.trimmed().isEmpty() ? entry.first : entry.second;
        names.append(name);
    }
    return names;
}

} // namespace

QString WatchTogetherAccess::warningTextFor(const QList<QPair<QString, QString>> &deniedMembers)
{
    const QStringList names = joinedNames(deniedMembers);
    if (names.isEmpty()) return {};
    QString subject;
    if (names.size() == 1) {
        subject = names.first();
    } else if (names.size() == 2) {
        subject = names.at(0) + QStringLiteral(" and ") + names.at(1);
    } else {
        subject = QStringList(names.mid(0, names.size() - 1)).join(QStringLiteral(", "))
                  + QStringLiteral(" and ") + names.last();
    }
    const bool plural = names.size() > 1;
    return subject
           + (plural ? QStringLiteral(" cannot see this title in their libraries and will get no credit.")
                     : QStringLiteral(" cannot see this title in their library and will get no credit."));
}

QString WatchTogetherAccess::Result::warningText() const
{
    return warningTextFor(deniedMembers);
}

QVariantList WatchTogetherAccess::Result::excludedMembers() const
{
    QVariantList result;
    for (const auto &entry : deniedMembers) {
        const QString displayName = entry.second.trimmed().isEmpty() ? entry.first : entry.second;
        result.append(QVariantMap{
            {QStringLiteral("id"), entry.first},
            {QStringLiteral("displayName"), displayName},
        });
    }
    return result;
}

WatchTogetherAccess::WatchTogetherAccess(MemberStore &store, ApiResolver apiForMember, QObject *parent)
    : QObject(parent)
    , store_(store)
    , apiForMember_(std::move(apiForMember))
{
}

QString WatchTogetherAccess::requestPath(const QString &titleKind, const QString &titleId)
{
    if (titleId.isEmpty()) return {};
    if (titleKind == QStringLiteral("movie")) {
        return QStringLiteral("/api/movies/") + encodedId(titleId);
    }
    if (titleKind == QStringLiteral("series")) {
        return QStringLiteral("/api/tv/series/") + encodedId(titleId);
    }
    if (titleKind == QStringLiteral("episode")) {
        return QStringLiteral("/api/tv/episodes/") + encodedId(titleId);
    }
    return {};
}

void WatchTogetherAccess::checkAccess(const QString &titleKind, const QString &titleId,
                                      const QStringList &memberIds,
                                      std::function<void(const Result &result)> callback)
{
    QStringList ordered;
    for (const QString &id : memberIds) {
        if (!id.isEmpty() && !ordered.contains(id)) ordered.append(id);
    }
    const QString path = requestPath(titleKind, titleId);
    if (ordered.isEmpty()) {
        if (callback) callback(Result{});
        return;
    }

    struct State
    {
        int remaining = 0;
        QList<bool> allowed;
        QStringList ids;
    };
    auto state = std::make_shared<State>();
    state->remaining = static_cast<int>(ordered.size());
    state->ids = ordered;
    state->allowed.fill(false, ordered.size());

    auto finishIfDone = [self = QPointer<WatchTogetherAccess>(this), state,
                         callback = std::move(callback)]() mutable {
        if (state->remaining > 0) return;
        if (!self) return;
        Result result;
        for (int i = 0; i < state->ids.size(); ++i) {
            const QString &id = state->ids.at(i);
            if (state->allowed.value(i)) {
                result.allowedIds.append(id);
                continue;
            }
            result.deniedIds.append(id);
            const auto member = self->store_.find(id);
            const QString name = member && !member->displayName.isEmpty() ? member->displayName : id;
            result.deniedMembers.append(qMakePair(id, name));
        }
        if (callback) callback(result);
    };

    if (path.isEmpty()) {
        state->remaining = 0;
        finishIfDone();
        return;
    }

    for (int i = 0; i < ordered.size(); ++i) {
        const QString memberId = ordered.at(i);
        ApiClient *api = apiForMember_ ? apiForMember_(memberId) : nullptr;
        if (api == nullptr) {
            --state->remaining;
            finishIfDone();
            continue;
        }
        QPointer<WatchTogetherAccess> self(this);
        api->get(path, [self, state, i, finishIfDone](const ApiResponse &response) mutable {
            if (!self) return;
            state->allowed[i] = response.ok && response.status >= 200 && response.status < 300;
            --state->remaining;
            finishIfDone();
        });
    }
}

} // namespace baander::core
