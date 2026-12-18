#pragma once

#include "core/key_store.h"

#include <QByteArray>
#include <QByteArrayView>
#include <QString>
#include <QUrl>

namespace baander::core {

struct DpopProofOptions {
    QString accessToken;
    QString nonce;
};

/** Base64url(SHA-256(access token)), the `ath` claim of a DPoP proof. */
QString dpopAccessTokenHash(const QString &accessToken);

/**
 * Builds a fresh DPoP proof JWT for a request. The proof carries typ, alg and the public jwk
 * header, jti, htm, htu (URL without query or fragment), iat, the server nonce when known,
 * and ath when the request carries an access token.
 */
QString buildDpopProof(DpopKey &key, QByteArrayView method, const QUrl &url,
                       const DpopProofOptions &options = {}, QString *error = nullptr);

} // namespace baander::core
