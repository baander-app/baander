#pragma once

#include "core/tpm_key_store.h"

#include <QJsonObject>
#include <QList>
#include <QString>
#include <QStringList>
#include <QVariantList>
#include <QVariantMap>

#include <memory>
#include <optional>

namespace baander::qualify {

enum class Status {
    Pass,
    Fail,
    Skip,
};

QString statusName(Status status);
std::optional<Status> statusFromName(const QString &name);

struct CheckResult
{
    QString id;
    QString name;
    Status status = Status::Skip;
    QString detail;
    QVariantMap metrics;

    QJsonObject toJson() const;
};

struct Report
{
    QList<CheckResult> checks;

    int count(Status status) const;
    bool hasFailures() const;
    bool passed() const { return !hasFailures(); }
    int exitCode() const { return hasFailures() ? 1 : 0; }
    QString overallStatus() const { return hasFailures() ? QStringLiteral("FAIL") : QStringLiteral("PASS"); }
    QString summaryText() const;
    QString toText() const;
    QJsonObject toJson() const;
    QVariantList toVariantList() const;

    /** Loads a recorded result, such as the output of `--json` or `--fixture`. */
    static std::optional<Report> fromJson(const QJsonObject &json, QString *error = nullptr);
};

enum class HdrPhase {
    ColdBoot,
    Resume,
    RefreshCycle,
};

/**
 * What the KWin/compositor probe observed for one HDR phase. `available` is false when
 * there is no KWin Wayland display session to inspect; that phase is skipped. A failure
 * names `kwinOutputState` so the TV line shows the output state the probe observed.
 */
struct HdrObservation
{
    bool available = false;
    QString unavailableReason;
    bool compositorColorManagement = false;
    bool vulkan = false;
    bool hdrActive = false;
    bool refreshCycleVerified = true;
    QString kwinOutputState;
    QString detail;
    QVariantMap metrics;
};

class HdrProbe
{
public:
    virtual ~HdrProbe() = default;
    virtual HdrObservation observe(HdrPhase phase) = 0;
};

struct DecodeTarget
{
    QString id;
    QString name;
    QString codec;
    int bitDepth = 8;
};

/**
 * One codec's decode observation. `available` is false when no hardware decode path
 * (libmpv/libav, GPU, VAAPI/Vulkan or display) is present, which skips the check.
 */
struct DecodeObservation
{
    bool available = false;
    QString skipReason;
    bool decoderPresent = false;
    bool hardwareDecodeActive = false;
    QString decoder;
    int droppedFramesStart = 0;
    int droppedFramesEnd = 0;
    QString failureReason;
    QString detail;
    QVariantMap metrics;
};

class DecodeProbe
{
public:
    virtual ~DecodeProbe() = default;
    virtual DecodeObservation inspect(const DecodeTarget &target, double windowSeconds) = 0;
};

/** A window allows at most one dropped frame per 30 seconds. */
int allowedDroppedFrames(double windowSeconds);

struct PassthroughObservation
{
    bool available = false;
    QString skipReason;
    QString outputDevice;
    QStringList codecs;
    QString detail;
    QVariantMap metrics;
};

class PassthroughProbe
{
public:
    virtual ~PassthroughProbe() = default;
    virtual PassthroughObservation inspect() = 0;
};

struct BitPerfectObservation
{
    bool available = false;
    QString skipReason;
    bool bitPerfect = false;
    QString outputMode;
    QString outputDevice;
    QString failureReason;
    QString detail;
    QVariantMap metrics;
};

class BitPerfectProbe
{
public:
    virtual ~BitPerfectProbe() = default;
    virtual BitPerfectObservation inspect(int sampleRate) = 0;
};

struct ProbeOutcome
{
    Status status = Status::Skip;
    QString detail;
    QVariantMap metrics;
};

/**
 * HDMI-CEC adapter seam. The input layer owns CEC keys and wake; a probe implementing
 * this interface plugs its results in without the qualification tool opening a CEC
 * device or duplicating input code.
 */
struct CecObservation
{
    bool available = false;
    QString unavailableReason;
    QString device;
    ProbeOutcome keys;
    ProbeOutcome wake;
};

class CecProbe
{
public:
    virtual ~CecProbe() = default;
    virtual CecObservation inspect() = 0;
};

struct GamepadObservation
{
    bool available = false;
    QString skipReason;
    bool detected = false;
    QString device;
    QString failureReason;
    QString detail;
    QVariantMap metrics;
};

class GamepadProbe
{
public:
    virtual ~GamepadProbe() = default;
    virtual GamepadObservation inspect() = 0;
};

struct TpmObservation
{
    core::TpmProbeResult result;
    QString summary;
    QString detail;
    QVariantMap metrics;
};

class TpmProbe
{
public:
    virtual ~TpmProbe() = default;
    virtual TpmObservation inspect() = 0;
};

struct KioskObservation
{
    bool boxSession = false;
    QString skipReason;
    QString sessionMarker;
    bool wayland = false;
    bool kwinRunning = false;
    bool plasmashellRunning = false;
    QString detail;
    QVariantMap metrics;
};

class KioskProbe
{
public:
    virtual ~KioskProbe() = default;
    virtual KioskObservation inspect() = 0;
};

struct QualificationProbeSet
{
    std::shared_ptr<HdrProbe> hdr;
    std::shared_ptr<DecodeProbe> decode;
    std::shared_ptr<PassthroughProbe> passthrough;
    std::shared_ptr<BitPerfectProbe> bitPerfect;
    std::shared_ptr<CecProbe> cec;
    std::shared_ptr<GamepadProbe> gamepad;
    std::shared_ptr<TpmProbe> tpm;
    std::shared_ptr<KioskProbe> kiosk;
};

inline constexpr double kDefaultPlaybackWindowSeconds = 60.0;

QList<CheckResult> evaluateHdr(HdrProbe &probe);
QList<CheckResult> evaluateDecode(DecodeProbe &probe, double windowSeconds);
QList<CheckResult> evaluatePassthrough(PassthroughProbe &probe);
QList<CheckResult> evaluateBitPerfect(BitPerfectProbe &probe);
QList<CheckResult> evaluateCec(CecProbe &probe);
QList<CheckResult> evaluateGamepad(GamepadProbe &probe);
QList<CheckResult> evaluateTpm(TpmProbe &probe);
QList<CheckResult> evaluateKiosk(KioskProbe &probe);

/** Runs every probe in display order. Missing probes report a skip with their reason. */
Report runQualification(const QualificationProbeSet &probes,
                        double windowSeconds = kDefaultPlaybackWindowSeconds);

/** A recorded pass/skip example used for formatting previews and offscreen screen tests. */
Report sampleReport();

} // namespace baander::qualify
