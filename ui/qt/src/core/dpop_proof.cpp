#include "core/dpop_proof.h"

#include "core/base64url.h"

#include <QCryptographicHash>
#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QUuid>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString proofHtu(const QUrl &url)
{
    QUrl htu = url.adjusted(QUrl::RemoveQuery | QUrl::RemoveFragment | QUrl::RemoveUserInfo);
    if (htu.path().isEmpty()) htu.setPath(QStringLiteral("/"));
    return htu.toString(QUrl::FullyEncoded);
}

} // namespace

QString dpopAccessTokenHash(const QString &accessToken)
{
    const QByteArray digest = QCryptographicHash::hash(accessToken.toUtf8(), QCryptographicHash::Sha256);
    return base64UrlEncode(digest);
}

QString buildDpopProof(DpopKey &key, QByteArrayView method, const QUrl &url,
                       const DpopProofOptions &options, QString *error)
{
    QJsonObject header{
        {QStringLiteral("typ"), QStringLiteral("dpop+jwt")},
        {QStringLiteral("alg"), key.algorithm()},
        {QStringLiteral("jwk"), key.publicJwk()},
    };
    QJsonObject payload{
        {QStringLiteral("jti"), QUuid::createUuid().toString(QUuid::WithoutBraces)},
        {QStringLiteral("htm"), QString::fromLatin1(method).toUpper()},
        {QStringLiteral("htu"), proofHtu(url)},
        {QStringLiteral("iat"), static_cast<qint64>(QDateTime::currentSecsSinceEpoch())},
    };
    if (!options.nonce.isEmpty()) payload.insert(QStringLiteral("nonce"), options.nonce);
    if (!options.accessToken.isEmpty()) {
        payload.insert(QStringLiteral("ath"), dpopAccessTokenHash(options.accessToken));
    }

    const QString encodedHeader = base64UrlEncode(QJsonDocument(header).toJson(QJsonDocument::Compact));
    const QString encodedPayload = base64UrlEncode(QJsonDocument(payload).toJson(QJsonDocument::Compact));
    const QByteArray signingInput = encodedHeader.toLatin1() + '.' + encodedPayload.toLatin1();

    QString signingError;
    const QByteArray signature = key.sign(signingInput, &signingError);
    if (signature.isEmpty()) {
        setError(error, signingError.isEmpty() ? QStringLiteral("The DPoP key produced no signature.")
                                               : signingError);
        return {};
    }
    return QString::fromLatin1(signingInput) + QLatin1Char('.') + base64UrlEncode(signature);
}

} // namespace baander::core
