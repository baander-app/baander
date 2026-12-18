#pragma once

#include <QByteArray>
#include <QByteArrayView>
#include <QString>

#include <optional>

namespace baander::core {

/**
 * Converts a DER-encoded ECDSA signature (SEQUENCE of two INTEGERs) to the fixed-width r||s
 * form JWS requires. componentBytes is the curve's coordinate width: 32 for ES256.
 */
std::optional<QByteArray> ecdsaDerToRaw(QByteArrayView der, int componentBytes, QString *error = nullptr);

} // namespace baander::core
