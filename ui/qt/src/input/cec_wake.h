#pragma once

#include <QByteArray>
#include <QString>

#include <memory>

namespace baander::input {

/** One HDMI-CEC message, including its initiator/destination header byte. */
struct CecMessage
{
    QByteArray bytes;

    bool operator==(const CecMessage &other) const = default;
};

/** A transmitter for kernel CEC messages; the Linux backend opens `/dev/cecN` lazily. */
class CecDevice
{
public:
    virtual ~CecDevice() = default;
    virtual bool transmit(const CecMessage &message, QString *error) = 0;
};

/** Sends CEC messages with CEC_TRANSMIT on a non-blocking `/dev/cecN` descriptor. */
class LinuxCecDevice : public CecDevice
{
public:
    explicit LinuxCecDevice(QString path);
    ~LinuxCecDevice() override;

    LinuxCecDevice(const LinuxCecDevice &) = delete;
    LinuxCecDevice &operator=(const LinuxCecDevice &) = delete;

    bool transmit(const CecMessage &message, QString *error) override;

private:
    void closeDevice();

    QString path_;
    int fd_ = -1;
};

std::unique_ptr<CecDevice> createLinuxCecDevice(const QString &path);

/** Parses an HDMI physical address such as `1.0.0.0` into its 16-bit CEC encoding. */
bool parseCecPhysicalAddress(const QString &text, quint16 *address);

CecMessage cecImageViewOnMessage();
CecMessage cecActiveSourceMessage(quint16 physicalAddress);

/**
 * Writes the One Touch Play sequence to wake the TV: <Image View On> to the TV
 * followed by a broadcast <Active Source> carrying the box's physical address.
 * Failures leave the error on lastError() and never throw.
 */
class CecWakeSender
{
public:
    CecWakeSender(QString physicalAddress, std::unique_ptr<CecDevice> device);
    ~CecWakeSender();

    CecWakeSender(const CecWakeSender &) = delete;
    CecWakeSender &operator=(const CecWakeSender &) = delete;

    bool sendWake();
    bool configured() const { return physicalAddressValid_; }
    const QString &lastError() const { return lastError_; }

private:
    QString physicalAddressText_;
    std::unique_ptr<CecDevice> device_;
    quint16 physicalAddress_ = 0;
    bool physicalAddressValid_ = false;
    QString lastError_;
};

} // namespace baander::input
