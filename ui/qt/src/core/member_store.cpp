#include "core/member_store.h"

#include "core/bridge/convert.h"

#include <QFileInfo>
#include <QStandardPaths>

#include <algorithm>

namespace baander::core {

namespace {

Member memberToQt(const client::Member &member)
{
    return {
        .id = toQt(member.id),
        .subject = toQt(member.subject),
        .displayName = toQt(member.displayName),
        .avatar = toQt(member.avatar),
        .keyId = toQt(member.key.id),
        .keyBackend = keyBackendFromName(toQt(member.key.store)).value_or(KeyBackend::File),
        .needsApproval = member.needsApproval,
    };
}

client::Member memberToCore(const Member &member)
{
    return {
        .id = toCore(member.id),
        .subject = toCore(member.subject),
        .displayName = toCore(member.displayName),
        .avatar = toCore(member.avatar),
        .key = {.id = toCore(member.keyId), .store = toCore(keyBackendName(member.keyBackend))},
        .needsApproval = member.needsApproval,
    };
}

bool succeeded(const std::expected<void, std::string> &result, QString *error)
{
    if (error != nullptr) *error = result ? QString() : toQt(result.error());
    return result.has_value();
}

/** The core names its entries from the data directory on. */
QString dataDirectory(const QString &membersDirectory)
{
    return membersDirectory.isEmpty() ? QStandardPaths::writableLocation(QStandardPaths::AppDataLocation)
                                      : QFileInfo(membersDirectory).path();
}

} // namespace

MemberStore::MemberStore(const QString &directory, QObject *parent)
    : QObject(parent)
    , storage_(dataDirectory(directory))
    , store_(storage_, log_)
{
    Q_ASSERT(directory.isEmpty() || QFileInfo(directory).fileName() == QStringLiteral("members"));
    scope_.connect(store_.changed, [this] {
        copyMembers();
        emit membersChanged();
    });
    copyMembers();
}

QString MemberStore::directory() const
{
    return storage_.path("members");
}

QString MemberStore::membersFilePath() const
{
    return storage_.path("members/members.json");
}

QString MemberStore::tokenFilePath(const QString &memberId) const
{
    return storage_.path(client::MemberStore::tokenEntry(toCore(memberId)));
}

void MemberStore::copyMembers()
{
    members_.clear();
    for (const client::Member &member : store_.members()) members_.append(memberToQt(member));
}

void MemberStore::setServerBaseUrl(const QUrl &url)
{
    store_.setServer(urlToCore(url).value_or(client::Url()));
}

bool MemberStore::reload(QString *error)
{
    const bool read = succeeded(store_.reload(), error);
    copyMembers();
    return read;
}

std::optional<Member> MemberStore::find(const QString &id) const
{
    const auto found = std::ranges::find(members_, id, &Member::id);
    return found == members_.end() ? std::nullopt : std::optional(*found);
}

std::optional<Member> MemberStore::findBySubject(const QString &subject) const
{
    const auto found = std::ranges::find(members_, subject, &Member::subject);
    return found == members_.end() ? std::nullopt : std::optional(*found);
}

bool MemberStore::add(const Member &member, QString *error)
{
    return succeeded(store_.add(memberToCore(member)), error);
}

bool MemberStore::update(const Member &member, QString *error)
{
    return succeeded(store_.update(memberToCore(member)), error);
}

bool MemberStore::setNeedsApproval(const QString &id, bool needsApproval, QString *error)
{
    return succeeded(store_.setNeedsApproval(toCore(id), needsApproval), error);
}

bool MemberStore::remove(const QString &id, QString *error)
{
    return succeeded(store_.remove(toCore(id)), error);
}

bool MemberStore::saveTokens(const QString &memberId, const TokenPair &tokens, QString *error)
{
    return succeeded(store_.saveTokens(toCore(memberId), tokensToCore(tokens)), error);
}

std::optional<TokenPair> MemberStore::loadTokens(const QString &memberId, QString *error) const
{
    const auto tokens = store_.loadTokens(toCore(memberId));
    if (error != nullptr) *error = tokens ? QString() : toQt(tokens.error());
    return tokens ? std::optional(tokensToQt(*tokens)) : std::nullopt;
}

} // namespace baander::core
