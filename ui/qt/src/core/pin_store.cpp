#include "core/pin_store.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <QFileInfo>
#include <QStandardPaths>

namespace baander::core {

namespace {

/** The core names its entries from the data directory on. */
QString dataDirectory(const QString &pinsDirectory)
{
    return pinsDirectory.isEmpty() ? QStandardPaths::writableLocation(QStandardPaths::AppDataLocation)
                                   : QFileInfo(pinsDirectory).path();
}

PinStore::Status statusOf(client::PinResult::Status status)
{
    using enum client::PinResult::Status;
    switch (status) {
    case Ok: return PinStore::Status::Ok;
    case NoPin: return PinStore::Status::NoPin;
    case Wrong: return PinStore::Status::Wrong;
    case Locked: return PinStore::Status::Locked;
    case Invalid: return PinStore::Status::InvalidPin;
    case Failed: break;
    }
    return PinStore::Status::Error;
}

PinStore::Result resultOf(const client::PinResult &result)
{
    return {
        .status = statusOf(result.status),
        .remainingAttempts = result.attemptsLeft,
        .lockedForSeconds = static_cast<int>(result.lockedFor.count()),
        .error = toQt(result.message),
    };
}

} // namespace

PinStore::PinStore(const QString &directory, QObject *parent)
    : QObject(parent)
    , storage_(dataDirectory(directory))
    , pins_(storage_, hasher_, appLoop())
{
    Q_ASSERT(directory.isEmpty() || QFileInfo(directory).fileName() == QStringLiteral("pins"));
    scope_.connect(pins_.changed, [this](const std::string &memberId) { emit pinChanged(toQt(memberId)); });
}

QString PinStore::pinFilePath(const QString &memberId) const
{
    return storage_.path(client::PinStore::entry(toCore(memberId)));
}

bool PinStore::hasPin(const QString &memberId) const
{
    return pins_.has(toCore(memberId));
}

PinStore::Result PinStore::verifyPin(const QString &memberId, const QString &pin)
{
    return resultOf(pins_.check(toCore(memberId), toCore(pin)));
}

PinStore::Result PinStore::changePin(const QString &memberId, const QString &currentPin, const QString &newPin)
{
    return resultOf(pins_.change(toCore(memberId), toCore(currentPin), toCore(newPin)));
}

bool PinStore::erasePin(const QString &memberId, QString *error)
{
    const auto erased = pins_.erase(toCore(memberId));
    if (error != nullptr) *error = erased ? QString() : toQt(erased.error());
    return erased.has_value();
}

bool PinStore::isLocked(const QString &memberId, int *lockedForSeconds) const
{
    const auto left = pins_.lockedFor(toCore(memberId));
    if (lockedForSeconds != nullptr) *lockedForSeconds = static_cast<int>(left.count());
    return left.count() > 0;
}

int PinStore::remainingAttempts(const QString &memberId) const
{
    return pins_.attemptsLeft(toCore(memberId));
}

} // namespace baander::core
