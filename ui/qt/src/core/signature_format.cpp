#include "core/signature_format.h"

#include <QByteArray>

#include <cstring>
#include <optional>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

bool readLength(const QByteArrayView &der, qsizetype &offset, qsizetype &length, QString *error)
{
    if (offset >= der.size()) {
        setError(error, QStringLiteral("DER signature is truncated."));
        return false;
    }
    const auto first = static_cast<quint8>(der.at(offset++));
    if (first < 0x80) {
        length = first;
        return true;
    }
    const int byteCount = first & 0x7f;
    if (byteCount == 0 || byteCount > 2) {
        setError(error, QStringLiteral("DER signature uses an unsupported length encoding."));
        return false;
    }
    if (offset + byteCount > der.size()) {
        setError(error, QStringLiteral("DER signature is truncated."));
        return false;
    }
    qsizetype value = 0;
    for (int i = 0; i < byteCount; ++i) {
        value = (value << 8) | static_cast<quint8>(der.at(offset++));
    }
    if (value < 0x80) {
        setError(error, QStringLiteral("DER signature uses a non-minimal length encoding."));
        return false;
    }
    length = value;
    return true;
}

std::optional<QByteArray> readInteger(const QByteArrayView &der, qsizetype &offset, int componentBytes, QString *error)
{
    if (offset >= der.size() || static_cast<quint8>(der.at(offset)) != 0x02) {
        setError(error, QStringLiteral("DER signature INTEGER is missing."));
        return std::nullopt;
    }
    ++offset;
    qsizetype length = 0;
    if (!readLength(der, offset, length, error)) return std::nullopt;
    if (length <= 0 || offset + length > der.size()) {
        setError(error, QStringLiteral("DER signature INTEGER has an invalid length."));
        return std::nullopt;
    }
    QByteArrayView value = der.sliced(offset, length);
    offset += length;

    // DER integers are signed: a leading zero byte keeps a positive value positive.
    if (static_cast<quint8>(value.at(0)) & 0x80) {
        setError(error, QStringLiteral("DER signature INTEGER is negative."));
        return std::nullopt;
    }
    if (value.size() > 1 && static_cast<quint8>(value.at(0)) == 0x00) {
        value = value.sliced(1);
        if (static_cast<quint8>(value.at(0)) & 0x80) {
            // The zero only removes the sign bit.
        } else {
            setError(error, QStringLiteral("DER signature INTEGER is not minimally encoded."));
            return std::nullopt;
        }
    }
    if (value.size() > componentBytes) {
        setError(error, QStringLiteral("ECDSA signature component is wider than %1 bytes.").arg(componentBytes));
        return std::nullopt;
    }

    QByteArray out(componentBytes, '\0');
    std::memcpy(out.data() + (componentBytes - value.size()), value.data(), static_cast<size_t>(value.size()));
    return out;
}

} // namespace

std::optional<QByteArray> ecdsaDerToRaw(QByteArrayView der, int componentBytes, QString *error)
{
    if (componentBytes <= 0) {
        setError(error, QStringLiteral("ECDSA component width must be positive."));
        return std::nullopt;
    }
    qsizetype offset = 0;
    if (offset >= der.size() || static_cast<quint8>(der.at(offset)) != 0x30) {
        setError(error, QStringLiteral("DER signature is not a SEQUENCE."));
        return std::nullopt;
    }
    ++offset;
    qsizetype sequenceLength = 0;
    if (!readLength(der, offset, sequenceLength, error)) return std::nullopt;
    if (offset + sequenceLength != der.size()) {
        setError(error, QStringLiteral("DER signature SEQUENCE length does not match its contents."));
        return std::nullopt;
    }

    const auto r = readInteger(der, offset, componentBytes, error);
    if (!r) return std::nullopt;
    const auto s = readInteger(der, offset, componentBytes, error);
    if (!s) return std::nullopt;
    if (offset != der.size()) {
        setError(error, QStringLiteral("DER signature carries trailing bytes."));
        return std::nullopt;
    }
    return *r + *s;
}

} // namespace baander::core
