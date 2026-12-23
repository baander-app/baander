#pragma once

#include <QString>

namespace baander::playback {

/**
 * The PEM file with the system's trusted roots, for the OpenSSL inside FFmpeg. That one looks for them in a folder of
 * the computer that built it, and reads neither the keychain of macOS nor the certificate store of Windows.
 */
QString trustedRootsFile();

/**
 * Writes that file before a player opens its first address. On Windows it does so for each new host, because the system
 * adds a root to its store when a connection first needs it. `SSL_CERT_FILE` counts too, as it does for Qt's connections.
 */
void refreshTrustedRoots(const QString &url);

} // namespace baander::playback
