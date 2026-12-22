#include "core/dpop_proof.h"
#include "core/file_key_store.h"

#include <QCryptographicHash>
#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

#include <openssl/evp.h>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

QByteArray decoded(const QString &part)
{
    return QByteArray::fromBase64(part.toLatin1(), QByteArray::Base64UrlEncoding);
}

struct DecodedProof {
    QJsonObject header;
    QJsonObject claims;
    QByteArray signingInput;
    QByteArray signature;
};

DecodedProof decodeProof(const QString &proof)
{
    const QStringList parts = proof.split(u'.');
    if (parts.size() != 3) return {};
    return {
        .header = QJsonDocument::fromJson(decoded(parts.at(0))).object(),
        .claims = QJsonDocument::fromJson(decoded(parts.at(1))).object(),
        .signingInput = (parts.at(0) + u'.' + parts.at(1)).toLatin1(),
        .signature = decoded(parts.at(2)),
    };
}

bool verifyEd25519(const QByteArray &publicRaw, const QByteArray &signingInput, const QByteArray &signature)
{
    EVP_PKEY *key = EVP_PKEY_new_raw_public_key(EVP_PKEY_ED25519, nullptr,
                                                reinterpret_cast<const unsigned char *>(publicRaw.constData()),
                                                static_cast<size_t>(publicRaw.size()));
    if (key == nullptr) return false;
    EVP_MD_CTX *context = EVP_MD_CTX_new();
    const bool ok = context != nullptr
                    && EVP_DigestVerifyInit(context, nullptr, nullptr, nullptr, key) == 1
                    && EVP_DigestVerify(context, reinterpret_cast<const unsigned char *>(signature.constData()),
                                        static_cast<size_t>(signature.size()),
                                        reinterpret_cast<const unsigned char *>(signingInput.constData()),
                                        static_cast<size_t>(signingInput.size())) == 1;
    if (context != nullptr) EVP_MD_CTX_free(context);
    EVP_PKEY_free(key);
    return ok;
}

} // namespace

class DpopProofTest : public QObject
{
    Q_OBJECT

private slots:
    void proofCarriesMethodHtuWithoutQueryOrFragmentAndAth()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        QString error;
        const auto key = store.create(u"member-a"_s, &error);
        QVERIFY2(key != nullptr, qPrintable(error));

        const QUrl url(u"https://baander.app/api/user/player-preferences/?page=2#section"_s);
        DpopProofOptions options;
        options.accessToken = u"access-token-123"_s;
        const QString proof = buildDpopProof(*key, "get", url, options, &error);
        QVERIFY2(!proof.isEmpty(), qPrintable(error));

        const DecodedProof decoded = decodeProof(proof);
        QCOMPARE(decoded.header.value(u"typ"_s).toString(), u"dpop+jwt"_s);
        QCOMPARE(decoded.header.value(u"alg"_s).toString(), u"EdDSA"_s);
        const QJsonObject jwk = decoded.header.value(u"jwk"_s).toObject();
        QCOMPARE(jwk.value(u"kty"_s).toString(), u"OKP"_s);
        QCOMPARE(jwk.value(u"crv"_s).toString(), u"Ed25519"_s);
        QVERIFY(!jwk.value(u"x"_s).toString().isEmpty());
        QVERIFY(!jwk.contains(u"d"_s));

        QCOMPARE(decoded.claims.value(u"htm"_s).toString(), u"GET"_s);
        QCOMPARE(decoded.claims.value(u"htu"_s).toString(), u"https://baander.app/api/user/player-preferences/"_s);
        QVERIFY(!decoded.claims.value(u"jti"_s).toString().isEmpty());
        const qint64 iat = decoded.claims.value(u"iat"_s).toInteger();
        QVERIFY(qAbs(iat - QDateTime::currentSecsSinceEpoch()) <= 5);
        QCOMPARE(decoded.claims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-token-123"_s));
        const QByteArray expectedAth = QCryptographicHash::hash("access-token-123", QCryptographicHash::Sha256).toBase64(
            QByteArray::Base64UrlEncoding | QByteArray::OmitTrailingEquals);
        QCOMPARE(decoded.claims.value(u"ath"_s).toString(), QString::fromLatin1(expectedAth));
        QVERIFY(!decoded.claims.contains(u"nonce"_s));

        const QByteArray publicRaw = ::decoded(jwk.value(u"x"_s).toString());
        QCOMPARE(publicRaw.size(), 32);
        QVERIFY(verifyEd25519(publicRaw, decoded.signingInput, decoded.signature));

        DpopProofOptions withNonce;
        withNonce.nonce = u"server-nonce"_s;
        const DecodedProof second = decodeProof(buildDpopProof(*key, "GET", url, withNonce));
        QCOMPARE(second.claims.value(u"nonce"_s).toString(), u"server-nonce"_s);
        QVERIFY(!second.claims.contains(u"ath"_s));
        QVERIFY(second.claims.value(u"jti"_s).toString() != decoded.claims.value(u"jti"_s).toString());
    }

    void htuUsesARootPathForAnOriginOnlyUrl()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        const auto key = store.create(u"member-b"_s);
        QVERIFY(key != nullptr);
        const DecodedProof decoded = decodeProof(buildDpopProof(*key, "POST", QUrl(u"https://baander.app?x=1#y"_s)));
        QCOMPARE(decoded.claims.value(u"htu"_s).toString(), u"https://baander.app/"_s);
    }
};

QTEST_GUILESS_MAIN(DpopProofTest)
#include "tst_dpop_proof.moc"
