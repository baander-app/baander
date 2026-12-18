#pragma once

#include <QByteArray>
#include <QByteArrayView>
#include <QString>

namespace baander::core {

/** Base64url without padding, as JWS and JWK use it (RFC 7515 section 2). */
QString base64UrlEncode(QByteArrayView bytes);

/** Decodes unpadded base64url; sets ok to false for a malformed or non-canonical string. */
QByteArray base64UrlDecode(QStringView text, bool *ok = nullptr);

} // namespace baander::core
