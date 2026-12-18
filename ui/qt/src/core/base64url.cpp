#include "core/base64url.h"

#include <QStringView>

namespace baander::core {

QString base64UrlEncode(QByteArrayView bytes)
{
    if (bytes.isEmpty()) return {};
    const QByteArray encoded = QByteArray::fromRawData(bytes.data(), bytes.size())
                                   .toBase64(QByteArray::Base64UrlEncoding | QByteArray::OmitTrailingEquals);
    return QString::fromLatin1(encoded);
}

QByteArray base64UrlDecode(QStringView text, bool *ok)
{
    const auto fail = [ok]() {
        if (ok != nullptr) *ok = false;
        return QByteArray();
    };
    for (const QChar ch : text) {
        const ushort u = ch.unicode();
        const bool valid = (u >= 'A' && u <= 'Z') || (u >= 'a' && u <= 'z') || (u >= '0' && u <= '9') || u == '-' || u == '_';
        if (!valid) return fail();
    }
    if (text.size() % 4 == 1) return fail();
    QByteArray padded = text.toString().toLatin1();
    while (padded.size() % 4 != 0) padded.append('=');
    const QByteArray decoded = QByteArray::fromBase64(padded, QByteArray::Base64UrlEncoding);
    if (ok != nullptr) *ok = true;
    return decoded;
}

} // namespace baander::core
