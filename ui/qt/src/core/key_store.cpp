#include "core/key_store.h"

namespace baander::core {

QString keyBackendName(KeyBackend backend)
{
    switch (backend) {
    case KeyBackend::Tpm:
        return QStringLiteral("tpm");
    case KeyBackend::File:
        return QStringLiteral("file");
    }
    return QStringLiteral("file");
}

} // namespace baander::core
