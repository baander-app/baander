#include "core/member_store.h"

#include "core/secure_file.h"

#include <QCryptographicHash>
#include <QDateTime>
#include <QDir>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QStandardPaths>
#include <QString>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString backendToString(KeyBackend backend)
{
    return backend == KeyBackend::Tpm ? QStringLiteral("tpm") : QStringLiteral("file");
}

KeyBackend backendFromString(const QString &text)
{
    return text == QStringLiteral("tpm") ? KeyBackend::Tpm : KeyBackend::File;
}

QJsonObject memberToJson(const Member &member)
{
    return QJsonObject{
        {QStringLiteral("id"), member.id},
        {QStringLiteral("subject"), member.subject},
        {QStringLiteral("displayName"), member.displayName},
        {QStringLiteral("avatar"), member.avatar},
        {QStringLiteral("keyId"), member.keyId.isEmpty() ? member.id : member.keyId},
        {QStringLiteral("keyBackend"), backendToString(member.keyBackend)},
        {QStringLiteral("needsApproval"), member.needsApproval},
    };
}

Member memberFromJson(const QJsonObject &json)
{
    Member member;
    member.id = json.value(QStringLiteral("id")).toString();
    member.subject = json.value(QStringLiteral("subject")).toString();
    member.displayName = json.value(QStringLiteral("displayName")).toString();
    member.avatar = json.value(QStringLiteral("avatar")).toString();
    member.keyId = json.value(QStringLiteral("keyId")).toString();
    if (member.keyId.isEmpty()) member.keyId = member.id;
    member.keyBackend = backendFromString(json.value(QStringLiteral("keyBackend")).toString());
    member.needsApproval = json.value(QStringLiteral("needsApproval")).toBool();
    return member;
}

} // namespace

MemberStore::MemberStore(QString directory, QObject *parent)
    : QObject(parent)
    , directory_(directory.isEmpty()
                     ? QStandardPaths::writableLocation(QStandardPaths::AppDataLocation) + QStringLiteral("/members")
                     : std::move(directory))
{
    reload();
}

QString MemberStore::membersFilePath() const
{
    return QDir(directory_).filePath(QStringLiteral("members.json"));
}

QString MemberStore::tokenFilePath(const QString &memberId) const
{
    const QByteArray digest = QCryptographicHash::hash(memberId.toUtf8(), QCryptographicHash::Sha256).toHex();
    return QDir(directory_).filePath(QString::fromLatin1(digest) + QStringLiteral(".tokens.json"));
}

bool MemberStore::reload(QString *error)
{
    members_.clear();
    if (!QFile::exists(membersFilePath())) {
        setError(error, {});
        return true;
    }
    QString readError;
    const auto contents = readPrivateFile(membersFilePath(), &readError);
    if (!contents) {
        setError(error, readError);
        return false;
    }
    QJsonParseError parseError{};
    const QJsonDocument document = QJsonDocument::fromJson(*contents, &parseError);
    if (parseError.error != QJsonParseError::NoError || !document.isObject()) {
        setError(error, QStringLiteral("The member file %1 is malformed.").arg(membersFilePath()));
        return false;
    }
    const QJsonArray array = document.object().value(QStringLiteral("members")).toArray();
    for (const QJsonValue &value : array) {
        if (!value.isObject()) continue;
        Member member = memberFromJson(value.toObject());
        if (member.id.isEmpty() || member.subject.isEmpty()) continue;
        members_.append(member);
    }
    setError(error, {});
    return true;
}

std::optional<Member> MemberStore::find(const QString &id) const
{
    for (const Member &member : members_) {
        if (member.id == id) return member;
    }
    return std::nullopt;
}

std::optional<Member> MemberStore::findBySubject(const QString &subject) const
{
    for (const Member &member : members_) {
        if (member.subject == subject) return member;
    }
    return std::nullopt;
}

bool MemberStore::add(const Member &member, QString *error)
{
    if (member.id.isEmpty() || member.subject.isEmpty()) {
        setError(error, QStringLiteral("A member needs an id and a subject."));
        return false;
    }
    if (find(member.id)) {
        setError(error, QStringLiteral("A member with id %1 already exists.").arg(member.id));
        return false;
    }
    Member stored = member;
    if (stored.keyId.isEmpty()) stored.keyId = stored.id;
    members_.append(stored);
    if (!save(error)) {
        members_.removeLast();
        return false;
    }
    emit membersChanged();
    return true;
}

bool MemberStore::update(const Member &member, QString *error)
{
    for (qsizetype i = 0; i < members_.size(); ++i) {
        if (members_.at(i).id != member.id) continue;
        Member stored = member;
        if (stored.keyId.isEmpty()) stored.keyId = stored.id;
        const Member previous = members_.at(i);
        members_[i] = stored;
        if (!save(error)) {
            members_[i] = previous;
            return false;
        }
        emit membersChanged();
        return true;
    }
    setError(error, QStringLiteral("Member %1 does not exist.").arg(member.id));
    return false;
}

bool MemberStore::setNeedsApproval(const QString &id, bool needsApproval, QString *error)
{
    for (qsizetype i = 0; i < members_.size(); ++i) {
        if (members_.at(i).id != id) continue;
        if (members_.at(i).needsApproval == needsApproval) {
            setError(error, {});
            return true;
        }
        members_[i].needsApproval = needsApproval;
        if (!save(error)) {
            members_[i].needsApproval = !needsApproval;
            return false;
        }
        emit membersChanged();
        return true;
    }
    setError(error, QStringLiteral("Member %1 does not exist.").arg(id));
    return false;
}

bool MemberStore::remove(const QString &id, QString *error)
{
    for (qsizetype i = 0; i < members_.size(); ++i) {
        if (members_.at(i).id != id) continue;
        const Member removed = members_.takeAt(i);
        const QString tokenPath = tokenFilePath(removed.id);
        if (QFile::exists(tokenPath) && !QFile::remove(tokenPath)) {
            members_.insert(i, removed);
            setError(error, QStringLiteral("Could not remove the token file %1.").arg(tokenPath));
            return false;
        }
        if (!save(error)) {
            members_.insert(i, removed);
            return false;
        }
        emit membersChanged();
        return true;
    }
    setError(error, QStringLiteral("Member %1 does not exist.").arg(id));
    return false;
}

bool MemberStore::saveTokens(const QString &memberId, const TokenPair &tokens, QString *error)
{
    if (!find(memberId)) {
        setError(error, QStringLiteral("Member %1 does not exist.").arg(memberId));
        return false;
    }
    const QJsonObject json{
        {QStringLiteral("accessToken"), tokens.accessToken},
        {QStringLiteral("refreshToken"), tokens.refreshToken},
        {QStringLiteral("expiresAt"), tokens.expiresAt.toUTC().toString(Qt::ISODateWithMs)},
        {QStringLiteral("scope"), tokens.scope},
    };
    return writePrivateFile(tokenFilePath(memberId), QJsonDocument(json).toJson(QJsonDocument::Compact), true, error);
}

std::optional<TokenPair> MemberStore::loadTokens(const QString &memberId, QString *error) const
{
    QString readError;
    const auto contents = readPrivateFile(tokenFilePath(memberId), &readError);
    if (!contents) {
        setError(error, readError);
        return std::nullopt;
    }
    QJsonParseError parseError{};
    const QJsonDocument document = QJsonDocument::fromJson(*contents, &parseError);
    if (parseError.error != QJsonParseError::NoError || !document.isObject()) {
        setError(error, QStringLiteral("The token file for member %1 is malformed.").arg(memberId));
        return std::nullopt;
    }
    const QJsonObject json = document.object();
    TokenPair tokens;
    tokens.accessToken = json.value(QStringLiteral("accessToken")).toString();
    tokens.refreshToken = json.value(QStringLiteral("refreshToken")).toString();
    tokens.expiresAt = QDateTime::fromString(json.value(QStringLiteral("expiresAt")).toString(), Qt::ISODateWithMs);
    tokens.scope = json.value(QStringLiteral("scope")).toString();
    if (tokens.accessToken.isEmpty() && tokens.refreshToken.isEmpty()) {
        setError(error, QStringLiteral("The token file for member %1 holds no token.").arg(memberId));
        return std::nullopt;
    }
    setError(error, {});
    return tokens;
}

bool MemberStore::save(QString *error)
{
    if (members_.isEmpty()) {
        const QString path = membersFilePath();
        if (QFile::exists(path) && !QFile::remove(path)) {
            setError(error, QStringLiteral("Could not remove the member file %1.").arg(path));
            return false;
        }
        setError(error, {});
        return true;
    }
    QJsonArray array;
    for (const Member &member : members_) array.append(memberToJson(member));
    const QJsonObject root{{QStringLiteral("version"), 1}, {QStringLiteral("members"), array}};
    return writePrivateFile(membersFilePath(), QJsonDocument(root).toJson(QJsonDocument::Compact), true, error);
}

} // namespace baander::core
