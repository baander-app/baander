#include "input/cec_wake.h"

#include <QFile>

#include <cerrno>
#include <cstring>

#ifdef __linux__
#include <fcntl.h>
#include <linux/cec.h>
#include <sys/ioctl.h>
#include <unistd.h>
#endif

namespace baander::input {

namespace {

constexpr int kCecLogicalAddressPlayback1 = 4;
constexpr int kCecLogicalAddressTv = 0;
constexpr int kCecLogicalAddressBroadcast = 15;

QByteArray headerAndOpcode(int initiator, int destination, int opcode)
{
    QByteArray bytes;
    bytes.append(static_cast<char>((initiator << 4) | destination));
    bytes.append(static_cast<char>(opcode));
    return bytes;
}

QString deviceError(const QString &action, int errorNumber)
{
    return QStringLiteral("Could not %1 the CEC device: %2")
        .arg(action, QString::fromLocal8Bit(std::strerror(errorNumber)));
}

} // namespace

bool parseCecPhysicalAddress(const QString &text, quint16 *address)
{
    const QStringList parts = text.trimmed().split(QLatin1Char('.'));
    if (parts.size() != 4) return false;
    quint16 value = 0;
    for (const QString &part : parts) {
        if (part.size() != 1) return false;
        bool ok = false;
        const uint digit = part.toUInt(&ok, 16);
        if (!ok || digit > 0xF) return false;
        value = static_cast<quint16>((value << 4) | digit);
    }
    if (value == 0 || value == 0xFFFF) return false;
    if (address != nullptr) *address = value;
    return true;
}

CecMessage cecImageViewOnMessage()
{
    // A playback device sends <Image View On> directly to the TV.
    return CecMessage{headerAndOpcode(kCecLogicalAddressPlayback1, kCecLogicalAddressTv, 0x04)};
}

CecMessage cecActiveSourceMessage(quint16 physicalAddress)
{
    QByteArray bytes = headerAndOpcode(kCecLogicalAddressPlayback1, kCecLogicalAddressBroadcast, 0x82);
    bytes.append(static_cast<char>((physicalAddress >> 8) & 0xFF));
    bytes.append(static_cast<char>(physicalAddress & 0xFF));
    return CecMessage{bytes};
}

std::unique_ptr<CecDevice> createLinuxCecDevice(const QString &path)
{
    return std::make_unique<LinuxCecDevice>(path);
}

LinuxCecDevice::LinuxCecDevice(QString path)
    : path_(std::move(path))
{
}

LinuxCecDevice::~LinuxCecDevice()
{
    closeDevice();
}

void LinuxCecDevice::closeDevice()
{
#ifdef __linux__
    if (fd_ >= 0) {
        ::close(fd_);
        fd_ = -1;
    }
#endif
}

bool LinuxCecDevice::transmit(const CecMessage &message, QString *error)
{
    const auto fail = [error](QString message) {
        if (error != nullptr) *error = std::move(message);
        return false;
    };
    if (message.bytes.isEmpty()) return fail(QStringLiteral("CEC message is empty."));
#ifdef __linux__
    if (message.bytes.size() > CEC_MAX_MSG_SIZE) {
        return fail(QStringLiteral("CEC message is longer than %1 bytes.").arg(CEC_MAX_MSG_SIZE));
    }
    if (fd_ < 0) {
        const QByteArray encoded = QFile::encodeName(path_);
        fd_ = ::open(encoded.constData(), O_RDWR | O_NONBLOCK | O_CLOEXEC);
        if (fd_ < 0) return fail(deviceError(QStringLiteral("open"), errno));
    }
    cec_msg cecMessage {};
    cecMessage.len = static_cast<__u32>(message.bytes.size());
    cecMessage.timeout = 0;
    cecMessage.reply = 0;
    std::memcpy(cecMessage.msg, message.bytes.constData(), static_cast<size_t>(message.bytes.size()));
    if (::ioctl(fd_, CEC_TRANSMIT, &cecMessage) < 0) {
        const int errorNumber = errno;
        if (errorNumber == ENODEV || errorNumber == EBADF) closeDevice();
        return fail(deviceError(QStringLiteral("transmit through"), errorNumber));
    }
    return true;
#else
    Q_UNUSED(message);
    return fail(QStringLiteral("Linux CEC is unavailable on this platform."));
#endif
}

CecWakeSender::CecWakeSender(QString physicalAddress, std::unique_ptr<CecDevice> device)
    : physicalAddressText_(std::move(physicalAddress))
    , device_(std::move(device))
{
    physicalAddressValid_ = parseCecPhysicalAddress(physicalAddressText_, &physicalAddress_);
    if (!physicalAddressValid_) {
        lastError_ = QStringLiteral("Invalid CEC physical address: %1").arg(physicalAddressText_);
    } else if (device_ == nullptr) {
        lastError_ = QStringLiteral("No CEC device is available.");
    }
}

CecWakeSender::~CecWakeSender() = default;

bool CecWakeSender::sendWake()
{
    if (!physicalAddressValid_ || device_ == nullptr) return false;
    QString error;
    if (!device_->transmit(cecImageViewOnMessage(), &error)) {
        lastError_ = error.isEmpty() ? QStringLiteral("Could not send <Image View On>.") : error;
        return false;
    }
    if (!device_->transmit(cecActiveSourceMessage(physicalAddress_), &error)) {
        lastError_ = error.isEmpty() ? QStringLiteral("Could not send <Active Source>.") : error;
        return false;
    }
    lastError_.clear();
    return true;
}

} // namespace baander::input
