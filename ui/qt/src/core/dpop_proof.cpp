#include "core/dpop_proof.h"

#include "core/bridge/convert.h"

#include "baander/client/auth/dpop_proof.h"
#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"

#include <QUuid>

#include <chrono>

namespace baander::core {

QString dpopAccessTokenHash(const QString &accessToken)
{
    return toQt(client::base64UrlEncode(client::sha256(toCore(accessToken))));
}

QString buildDpopProof(DpopKey &key, QByteArrayView method, const QUrl &url,
                       const DpopProofOptions &options, QString *error)
{
    const std::string accessToken = toCore(options.accessToken);
    const std::string nonce = toCore(options.nonce);
    const auto proof = client::dpopProof(key, {
        .method = bytesToCore(method),
        .url = urlToCore(url).value_or(client::Url()),
        .accessToken = accessToken,
        .nonce = nonce,
        .id = toCore(QUuid::createUuid().toString(QUuid::WithoutBraces)),
        .issuedAt = std::chrono::floor<client::milliseconds>(std::chrono::system_clock::now()),
    });
    if (!proof && error != nullptr) *error = toQt(proof.error());
    return toQt(proof.value_or(std::string()));
}

} // namespace baander::core
