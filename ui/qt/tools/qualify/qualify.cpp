#include "qualify.h"

#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonValue>
#include <QSet>

#include <algorithm>
#include <cmath>
#include <limits>

namespace baander::qualify {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString joinedReasons(const QStringList &reasons)
{
    return reasons.join(QStringLiteral("; "));
}

QString detailOr(const QString &detail, const QString &fallback)
{
    return detail.trimmed().isEmpty() ? fallback : detail.trimmed();
}

void appendDetail(QString &text, const QString &extra)
{
    if (extra.trimmed().isEmpty()) return;
    if (!text.isEmpty()) text += QStringLiteral("; ");
    text += extra.trimmed();
}

CheckResult skippedCheck(const QString &id, const QString &name, const QString &detail)
{
    CheckResult result;
    result.id = id;
    result.name = name;
    result.status = Status::Skip;
    result.detail = detail;
    return result;
}

} // namespace

QString statusName(Status status)
{
    switch (status) {
    case Status::Pass: return QStringLiteral("PASS");
    case Status::Fail: return QStringLiteral("FAIL");
    case Status::Skip: return QStringLiteral("SKIP");
    }
    return QStringLiteral("SKIP");
}

std::optional<Status> statusFromName(const QString &name)
{
    const QString upper = name.trimmed().toUpper();
    if (upper == QStringLiteral("PASS")) return Status::Pass;
    if (upper == QStringLiteral("FAIL")) return Status::Fail;
    if (upper == QStringLiteral("SKIP")) return Status::Skip;
    return std::nullopt;
}

int allowedDroppedFrames(double windowSeconds)
{
    if (!std::isfinite(windowSeconds) || windowSeconds <= 0.0) return 0;
    return static_cast<int>(std::floor(windowSeconds / 30.0));
}

QJsonObject CheckResult::toJson() const
{
    QJsonObject object;
    object.insert(QStringLiteral("id"), id);
    object.insert(QStringLiteral("name"), name);
    object.insert(QStringLiteral("status"), statusName(status));
    object.insert(QStringLiteral("detail"), detail);
    if (!metrics.isEmpty()) object.insert(QStringLiteral("metrics"), QJsonObject::fromVariantMap(metrics));
    return object;
}

int Report::count(Status status) const
{
    return static_cast<int>(std::count_if(checks.cbegin(), checks.cend(), [status](const CheckResult &check) {
        return check.status == status;
    }));
}

bool Report::hasFailures() const
{
    return count(Status::Fail) > 0;
}

QString Report::summaryText() const
{
    return QStringLiteral("%1 passed · %2 failed · %3 skipped")
        .arg(count(Status::Pass))
        .arg(count(Status::Fail))
        .arg(count(Status::Skip));
}

QString Report::toText() const
{
    QStringList lines;
    lines.append(QStringLiteral("Bånder TV box qualification"));
    for (const CheckResult &check : checks) {
        QString line = QStringLiteral("[%1] %2").arg(statusName(check.status), check.name);
        if (!check.detail.isEmpty()) line += QStringLiteral(": %1").arg(check.detail);
        lines.append(line);
    }
    lines.append(QString());
    lines.append(QStringLiteral("Result: %1 (%2)").arg(overallStatus(), summaryText()));
    return lines.join(QLatin1Char('\n')) + QLatin1Char('\n');
}

QJsonObject Report::toJson() const
{
    QJsonObject summary;
    summary.insert(QStringLiteral("pass"), count(Status::Pass));
    summary.insert(QStringLiteral("fail"), count(Status::Fail));
    summary.insert(QStringLiteral("skip"), count(Status::Skip));
    summary.insert(QStringLiteral("total"), static_cast<int>(checks.size()));

    QJsonArray checkArray;
    for (const CheckResult &check : checks) checkArray.append(check.toJson());

    QJsonObject object;
    object.insert(QStringLiteral("tool"), QStringLiteral("baander-qualify"));
    object.insert(QStringLiteral("schemaVersion"), 1);
    object.insert(QStringLiteral("status"), hasFailures() ? QStringLiteral("fail") : QStringLiteral("pass"));
    object.insert(QStringLiteral("summary"), summary);
    object.insert(QStringLiteral("checks"), checkArray);
    return object;
}

QVariantList Report::toVariantList() const
{
    QVariantList list;
    list.reserve(checks.size());
    for (const CheckResult &check : checks) {
        QVariantMap map;
        map.insert(QStringLiteral("id"), check.id);
        map.insert(QStringLiteral("name"), check.name);
        map.insert(QStringLiteral("status"), statusName(check.status));
        map.insert(QStringLiteral("detail"), check.detail);
        if (!check.metrics.isEmpty()) map.insert(QStringLiteral("metrics"), check.metrics);
        list.append(map);
    }
    return list;
}

std::optional<Report> Report::fromJson(const QJsonObject &json, QString *error)
{
    const QJsonValue checksValue = json.value(QStringLiteral("checks"));
    if (!checksValue.isArray()) {
        setError(error, QStringLiteral("The qualification result has no checks array."));
        return std::nullopt;
    }

    Report report;
    const QJsonArray checks = checksValue.toArray();
    for (qsizetype index = 0; index < checks.size(); ++index) {
        if (!checks.at(index).isObject()) {
            setError(error, QStringLiteral("Check %1 is not an object.").arg(index));
            return std::nullopt;
        }
        const QJsonObject object = checks.at(index).toObject();
        CheckResult result;
        result.id = object.value(QStringLiteral("id")).toString();
        result.name = object.value(QStringLiteral("name")).toString();
        result.detail = object.value(QStringLiteral("detail")).toString();
        const QString statusText = object.value(QStringLiteral("status")).toString();
        const auto status = statusFromName(statusText);
        if (result.id.isEmpty() || result.name.isEmpty() || !status) {
            setError(error, QStringLiteral("Check %1 needs an id, a name and PASS, FAIL or SKIP status.").arg(index));
            return std::nullopt;
        }
        result.status = *status;
        const QJsonValue metricsValue = object.value(QStringLiteral("metrics"));
        if (metricsValue.isObject()) result.metrics = metricsValue.toObject().toVariantMap();
        report.checks.append(result);
    }
    setError(error, {});
    return report;
}

QList<CheckResult> evaluateHdr(HdrProbe &probe)
{
    struct PhaseDefinition
    {
        HdrPhase phase;
        QString id;
        QString name;
    };
    const QList<PhaseDefinition> phases = {
        {HdrPhase::ColdBoot, QStringLiteral("hdr10-boot"), QStringLiteral("HDR10 output at cold boot")},
        {HdrPhase::Resume, QStringLiteral("hdr10-resume"), QStringLiteral("HDR10 output after resume")},
        {HdrPhase::RefreshCycle, QStringLiteral("hdr10-refresh-cycle"),
         QStringLiteral("HDR10 output across 23.976 and 60 Hz switch")},
    };

    QList<CheckResult> results;
    for (const PhaseDefinition &definition : phases) {
        const HdrObservation observation = probe.observe(definition.phase);
        CheckResult result;
        result.id = definition.id;
        result.name = definition.name;
        result.metrics = observation.metrics;
        result.metrics.insert(QStringLiteral("kwinOutputState"), observation.kwinOutputState);
        result.metrics.insert(QStringLiteral("hdrActive"), observation.hdrActive);
        result.metrics.insert(QStringLiteral("compositorColorManagement"),
                              observation.compositorColorManagement);
        result.metrics.insert(QStringLiteral("vulkan"), observation.vulkan);
        if (definition.phase == HdrPhase::RefreshCycle) {
            result.metrics.insert(QStringLiteral("refreshCycleVerified"), observation.refreshCycleVerified);
        }

        if (!observation.available) {
            result.status = Status::Skip;
            result.detail = detailOr(observation.unavailableReason,
                                     QStringLiteral("No KWin Wayland display session is available to inspect."));
            results.append(result);
            continue;
        }

        const QString state = detailOr(observation.kwinOutputState,
                                       QStringLiteral("not reported by kscreen-doctor"));
        QStringList reasons;
        if (!observation.compositorColorManagement) {
            reasons.append(QStringLiteral("compositor colour management unavailable"));
        }
        if (!observation.vulkan) reasons.append(QStringLiteral("Vulkan unavailable"));
        if (!observation.hdrActive) reasons.append(QStringLiteral("HDR10 output is not active"));
        if (definition.phase == HdrPhase::RefreshCycle && !observation.refreshCycleVerified) {
            reasons.append(QStringLiteral("refresh-rate switch to 23.976 Hz and back to 60 Hz did not verify HDR10"));
        }

        if (!reasons.isEmpty()) {
            result.status = Status::Fail;
            result.detail = QStringLiteral("HDR10 output unavailable: %1; KWin output state: %2")
                                .arg(joinedReasons(reasons), state);
            appendDetail(result.detail, observation.detail);
        } else {
            result.status = Status::Pass;
            result.detail = QStringLiteral("HDR10 output active; KWin output state: %1").arg(state);
            appendDetail(result.detail, observation.detail);
        }
        results.append(result);
    }
    return results;
}

QList<CheckResult> evaluateDecode(DecodeProbe &probe, double windowSeconds)
{
    const QList<DecodeTarget> targets = {
        {QStringLiteral("decode-hevc10"), QStringLiteral("HEVC 10-bit hardware decoding"),
         QStringLiteral("hevc"), 10},
        {QStringLiteral("decode-av1"), QStringLiteral("AV1 hardware decoding"), QStringLiteral("av1"), 10},
    };

    QList<CheckResult> results;
    for (const DecodeTarget &target : targets) {
        const DecodeObservation observation = probe.inspect(target, windowSeconds);
        CheckResult result;
        result.id = target.id;
        result.name = target.name;
        result.metrics = observation.metrics;
        result.metrics.insert(QStringLiteral("codec"), target.codec);
        result.metrics.insert(QStringLiteral("bitDepth"), target.bitDepth);
        result.metrics.insert(QStringLiteral("decoderPresent"), observation.decoderPresent);
        result.metrics.insert(QStringLiteral("hardwareDecodeActive"), observation.hardwareDecodeActive);
        result.metrics.insert(QStringLiteral("decoder"), observation.decoder);
        result.metrics.insert(QStringLiteral("droppedFramesStart"), observation.droppedFramesStart);
        result.metrics.insert(QStringLiteral("droppedFramesEnd"), observation.droppedFramesEnd);
        result.metrics.insert(QStringLiteral("windowSeconds"), windowSeconds);

        if (!observation.available) {
            result.status = Status::Skip;
            result.detail = detailOr(observation.skipReason,
                                     QStringLiteral("No GPU, Vulkan/VAAPI or display is available for video playback."));
            results.append(result);
            continue;
        }

        if (!observation.failureReason.isEmpty()) {
            result.status = Status::Fail;
            result.detail = observation.failureReason;
            appendDetail(result.detail, observation.detail);
            results.append(result);
            continue;
        }

        const int dropped = std::max(0, observation.droppedFramesEnd - observation.droppedFramesStart);
        const int allowed = allowedDroppedFrames(windowSeconds);
        QStringList reasons;
        if (!observation.decoderPresent) {
            reasons.append(QStringLiteral("no %1 decoder in mpv/libav").arg(target.codec.toUpper()));
        }
        if (!observation.hardwareDecodeActive) {
            const QString decoder = detailOr(observation.decoder, QStringLiteral("none"));
            reasons.append(QStringLiteral("hardware decoding is not active (hwdec-current: %1)").arg(decoder));
        }
        if (dropped > allowed) {
            reasons.append(QStringLiteral("dropped frames rose by %1 over %2 s (from %3 to %4; limit %5)")
                               .arg(dropped)
                               .arg(windowSeconds, 0, 'f', 1)
                               .arg(observation.droppedFramesStart)
                               .arg(observation.droppedFramesEnd)
                               .arg(allowed));
        }

        if (!reasons.isEmpty()) {
            result.status = Status::Fail;
            result.detail = joinedReasons(reasons);
            appendDetail(result.detail, observation.detail);
        } else {
            result.status = Status::Pass;
            result.detail = QStringLiteral("hardware decoder %1; %2 dropped frames over %3 s (from %4 to %5)")
                                .arg(detailOr(observation.decoder, QStringLiteral("unknown")))
                                .arg(dropped)
                                .arg(windowSeconds, 0, 'f', 1)
                                .arg(observation.droppedFramesStart)
                                .arg(observation.droppedFramesEnd);
            if (!observation.detail.trimmed().isEmpty()) result.detail += QStringLiteral("; %1").arg(observation.detail);
        }
        results.append(result);
    }
    return results;
}

QList<CheckResult> evaluatePassthrough(PassthroughProbe &probe)
{
    struct CodecDefinition
    {
        QString id;
        QString codec;
        QString label;
    };
    const QList<CodecDefinition> codecs = {
        {QStringLiteral("passthrough-ac3"), QStringLiteral("ac3"), QStringLiteral("AC-3")},
        {QStringLiteral("passthrough-eac3"), QStringLiteral("eac3"), QStringLiteral("E-AC-3")},
        {QStringLiteral("passthrough-dtshd"), QStringLiteral("dts-hd"), QStringLiteral("DTS-HD")},
        {QStringLiteral("passthrough-truehd"), QStringLiteral("truehd"), QStringLiteral("TrueHD")},
    };

    const PassthroughObservation observation = probe.inspect();
    QList<CheckResult> results;
    for (const CodecDefinition &definition : codecs) {
        CheckResult result;
        result.id = definition.id;
        result.name = QStringLiteral("%1 bitstream passthrough").arg(definition.label);
        result.metrics = observation.metrics;
        result.metrics.insert(QStringLiteral("outputDevice"), observation.outputDevice);

        if (!observation.available) {
            result.status = Status::Skip;
            result.detail = detailOr(observation.skipReason, QStringLiteral("No audio output device found."));
            results.append(result);
            continue;
        }

        const bool listed = std::any_of(observation.codecs.cbegin(), observation.codecs.cend(),
                                        [&definition](const QString &codec) {
                                            return codec.compare(definition.codec, Qt::CaseInsensitive) == 0;
                                        });
        if (!listed) {
            result.status = Status::Fail;
            result.detail = QStringLiteral("bitstream passthrough for %1 is not offered on %2 (offered: %3)")
                                .arg(definition.label,
                                     detailOr(observation.outputDevice, QStringLiteral("unknown audio output")),
                                     observation.codecs.isEmpty() ? QStringLiteral("none")
                                                                  : observation.codecs.join(QStringLiteral(", ")));
            appendDetail(result.detail, observation.detail);
        } else {
            result.status = Status::Pass;
            result.detail = QStringLiteral("bitstream passthrough for %1 available on %2")
                                .arg(definition.label,
                                     detailOr(observation.outputDevice, QStringLiteral("audio output")));
            appendDetail(result.detail, observation.detail);
        }
        results.append(result);
    }
    return results;
}

QList<CheckResult> evaluateBitPerfect(BitPerfectProbe &probe)
{
    QList<CheckResult> results;
    for (const int rate : {44100, 96000}) {
        const BitPerfectObservation observation = probe.inspect(rate);
        CheckResult result;
        result.id = QStringLiteral("bit-perfect-%1").arg(rate);
        result.name = QStringLiteral("Bit-perfect output at %1 kHz").arg(rate == 44100 ? QStringLiteral("44.1")
                                                                                        : QStringLiteral("96"));
        result.metrics = observation.metrics;
        result.metrics.insert(QStringLiteral("sampleRate"), rate);
        result.metrics.insert(QStringLiteral("outputMode"), observation.outputMode);
        result.metrics.insert(QStringLiteral("bitPerfect"), observation.bitPerfect);
        result.metrics.insert(QStringLiteral("outputDevice"), observation.outputDevice);

        if (!observation.available) {
            result.status = Status::Skip;
            result.detail = detailOr(observation.skipReason, QStringLiteral("No audio output device found."));
            results.append(result);
            continue;
        }

        if (!observation.failureReason.isEmpty()) {
            result.status = Status::Fail;
            result.detail = observation.failureReason;
            if (!observation.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.detail);
        } else if (!observation.bitPerfect) {
            result.status = Status::Fail;
            result.detail = QStringLiteral("MusicEngine reported %1 output at %2 Hz on %3")
                                .arg(detailOr(observation.outputMode, QStringLiteral("processed")))
                                .arg(rate)
                                .arg(detailOr(observation.outputDevice, QStringLiteral("audio output")));
            if (!observation.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.detail);
        } else {
            result.status = Status::Pass;
            result.detail = QStringLiteral("MusicEngine reported bit-perfect output at %1 Hz on %2")
                                .arg(rate)
                                .arg(detailOr(observation.outputDevice, QStringLiteral("audio output")));
            if (!observation.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.detail);
        }
        results.append(result);
    }
    return results;
}

QList<CheckResult> evaluateCec(CecProbe &probe)
{
    const CecObservation observation = probe.inspect();
    QList<CheckResult> results;
    for (const bool keys : {true, false}) {
        const QString id = keys ? QStringLiteral("cec-keys") : QStringLiteral("cec-wake");
        const QString name = keys ? QStringLiteral("HDMI-CEC remote keys") : QStringLiteral("HDMI-CEC TV wake");
        if (!observation.available) {
            results.append(skippedCheck(
                id, name,
                detailOr(observation.unavailableReason, QStringLiteral("No HDMI-CEC device (/dev/cec*) found."))));
            continue;
        }
        const ProbeOutcome &outcome = keys ? observation.keys : observation.wake;
        CheckResult result;
        result.id = id;
        result.name = name;
        result.status = outcome.status;
        result.metrics = outcome.metrics;
        result.metrics.insert(QStringLiteral("device"), observation.device);
        result.detail = outcome.detail;
        if (result.detail.trimmed().isEmpty()) {
            switch (result.status) {
            case Status::Pass: result.detail = keys ? QStringLiteral("CEC remote keys arrived.") : QStringLiteral("CEC TV wake sent."); break;
            case Status::Fail: result.detail = keys ? QStringLiteral("CEC remote keys failed.") : QStringLiteral("CEC TV wake failed."); break;
            case Status::Skip: result.detail = QStringLiteral("CEC probe skipped."); break;
            }
        }
        results.append(result);
    }
    return results;
}

QList<CheckResult> evaluateGamepad(GamepadProbe &probe)
{
    const GamepadObservation observation = probe.inspect();
    CheckResult result;
    result.id = QStringLiteral("gamepad");
    result.name = QStringLiteral("Gamepad");
    result.metrics = observation.metrics;
    result.metrics.insert(QStringLiteral("device"), observation.device);
    if (!observation.available) {
        result.status = Status::Skip;
        result.detail = detailOr(observation.skipReason, QStringLiteral("No gamepad detected."));
    } else if (!observation.failureReason.isEmpty()) {
        result.status = Status::Fail;
        result.detail = observation.failureReason;
        if (!observation.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.detail);
    } else if (!observation.detected) {
        result.status = Status::Skip;
        result.detail = detailOr(observation.skipReason, QStringLiteral("No gamepad detected."));
    } else {
        result.status = Status::Pass;
        result.detail = QStringLiteral("Gamepad detected: %1")
                            .arg(detailOr(observation.device, QStringLiteral("SDL3 gamepad")));
        if (!observation.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.detail);
    }
    return {result};
}

QList<CheckResult> evaluateTpm(TpmProbe &probe)
{
    const TpmObservation observation = probe.inspect();
    CheckResult result;
    result.id = QStringLiteral("tpm");
    result.name = QStringLiteral("TPM 2.0 key storage");
    result.metrics = observation.metrics;
    result.metrics.insert(QStringLiteral("state"), core::tpmProbeStateName(observation.result.state));
    result.metrics.insert(QStringLiteral("proofs"), observation.result.proofs);
    result.metrics.insert(QStringLiteral("elapsedMs"), observation.result.elapsedMs);
    result.metrics.insert(QStringLiteral("summary"), observation.summary);

    switch (observation.result.state) {
    case core::TpmProbeState::Missing:
        result.status = Status::Skip;
        result.detail = observation.result.detail.isEmpty()
            ? QStringLiteral("No TPM 2.0 device found; sign-in keys use 0600 files.")
            : QStringLiteral("%1 Sign-in keys use 0600 files.").arg(observation.result.detail);
        break;
    case core::TpmProbeState::Unopenable:
        result.status = Status::Fail;
        result.detail = QStringLiteral("TPM present but not accessible to the app user: %1")
                            .arg(detailOr(observation.result.detail,
                                          detailOr(observation.summary, QStringLiteral("could not open the TPM"))));
        break;
    case core::TpmProbeState::TooSlow:
        result.status = Status::Fail;
        result.detail = QStringLiteral("TPM signed %1 proofs in %2 ms, over the %3 ms limit; sign-in keys use files.")
                            .arg(observation.result.proofs)
                            .arg(observation.result.elapsedMs, 0, 'f', 1)
                            .arg(core::kTpmProbeBudgetMs);
        if (!observation.result.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.result.detail);
        break;
    case core::TpmProbeState::Ready:
        result.status = Status::Pass;
        result.detail = QStringLiteral("TPM accessible; %1 proofs signed in %2 ms (limit %3 ms)")
                            .arg(observation.result.proofs)
                            .arg(observation.result.elapsedMs, 0, 'f', 1)
                            .arg(core::kTpmProbeBudgetMs);
        break;
    }
    appendDetail(result.detail, observation.detail);
    return {result};
}

QList<CheckResult> evaluateKiosk(KioskProbe &probe)
{
    const KioskObservation observation = probe.inspect();
    CheckResult result;
    result.id = QStringLiteral("kiosk-boot");
    result.name = QStringLiteral("Kiosk boot session");
    result.metrics = observation.metrics;
    result.metrics.insert(QStringLiteral("sessionMarker"), observation.sessionMarker);
    result.metrics.insert(QStringLiteral("wayland"), observation.wayland);
    result.metrics.insert(QStringLiteral("kwinRunning"), observation.kwinRunning);
    result.metrics.insert(QStringLiteral("plasmashellRunning"), observation.plasmashellRunning);

    if (!observation.boxSession) {
        result.status = Status::Skip;
        result.detail = detailOr(observation.skipReason,
                                 QStringLiteral("Not booted into the Bånder TV kiosk session."));
        return {result};
    }

    QStringList reasons;
    if (!observation.wayland) reasons.append(QStringLiteral("session is not Wayland"));
    if (!observation.kwinRunning) reasons.append(QStringLiteral("kwin_wayland is not running"));
    if (observation.plasmashellRunning) reasons.append(QStringLiteral("plasmashell is running (desktop visible)"));
    if (!reasons.isEmpty()) {
        result.status = Status::Fail;
        result.detail = QStringLiteral("Kiosk boot check failed: %1").arg(joinedReasons(reasons));
        if (!observation.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.detail);
    } else {
        result.status = Status::Pass;
        result.detail = QStringLiteral("Kiosk session active (%1; KWin Wayland; no plasmashell)")
                            .arg(detailOr(observation.sessionMarker, QStringLiteral("box session marker")));
        if (!observation.detail.trimmed().isEmpty()) appendDetail(result.detail, observation.detail);
    }
    return {result};
}

Report runQualification(const QualificationProbeSet &probes, double windowSeconds)
{
    if (!std::isfinite(windowSeconds) || windowSeconds <= 0.0) {
        windowSeconds = kDefaultPlaybackWindowSeconds;
    }
    Report report;
    if (probes.hdr) {
        report.checks.append(evaluateHdr(*probes.hdr));
    } else {
        report.checks.append(skippedCheck(QStringLiteral("hdr10-boot"), QStringLiteral("HDR10 output at cold boot"),
                                          QStringLiteral("HDR probe is not configured.")));
        report.checks.append(skippedCheck(QStringLiteral("hdr10-resume"), QStringLiteral("HDR10 output after resume"),
                                          QStringLiteral("HDR probe is not configured.")));
        report.checks.append(skippedCheck(QStringLiteral("hdr10-refresh-cycle"),
                                          QStringLiteral("HDR10 output across 23.976 and 60 Hz switch"),
                                          QStringLiteral("HDR probe is not configured.")));
    }
    if (probes.decode) {
        report.checks.append(evaluateDecode(*probes.decode, windowSeconds));
    } else {
        report.checks.append(skippedCheck(QStringLiteral("decode-hevc10"), QStringLiteral("HEVC 10-bit hardware decoding"),
                                          QStringLiteral("Decode probe is not configured.")));
        report.checks.append(skippedCheck(QStringLiteral("decode-av1"), QStringLiteral("AV1 hardware decoding"),
                                          QStringLiteral("Decode probe is not configured.")));
    }
    if (probes.passthrough) {
        report.checks.append(evaluatePassthrough(*probes.passthrough));
    } else {
        for (const auto &entry : QList<QPair<QString, QString>>{
                 {QStringLiteral("passthrough-ac3"), QStringLiteral("AC-3 bitstream passthrough")},
                 {QStringLiteral("passthrough-eac3"), QStringLiteral("E-AC-3 bitstream passthrough")},
                 {QStringLiteral("passthrough-dtshd"), QStringLiteral("DTS-HD bitstream passthrough")},
                 {QStringLiteral("passthrough-truehd"), QStringLiteral("TrueHD bitstream passthrough")},
             }) {
            report.checks.append(skippedCheck(entry.first, entry.second,
                                              QStringLiteral("Passthrough probe is not configured.")));
        }
    }
    if (probes.bitPerfect) {
        report.checks.append(evaluateBitPerfect(*probes.bitPerfect));
    } else {
        report.checks.append(skippedCheck(QStringLiteral("bit-perfect-44100"),
                                          QStringLiteral("Bit-perfect output at 44.1 kHz"),
                                          QStringLiteral("Bit-perfect probe is not configured.")));
        report.checks.append(skippedCheck(QStringLiteral("bit-perfect-96000"),
                                          QStringLiteral("Bit-perfect output at 96 kHz"),
                                          QStringLiteral("Bit-perfect probe is not configured.")));
    }
    if (probes.cec) {
        report.checks.append(evaluateCec(*probes.cec));
    } else {
        report.checks.append(skippedCheck(QStringLiteral("cec-keys"), QStringLiteral("HDMI-CEC remote keys"),
                                          QStringLiteral("CEC probe is not configured.")));
        report.checks.append(skippedCheck(QStringLiteral("cec-wake"), QStringLiteral("HDMI-CEC TV wake"),
                                          QStringLiteral("CEC probe is not configured.")));
    }
    if (probes.gamepad) {
        report.checks.append(evaluateGamepad(*probes.gamepad));
    } else {
        report.checks.append(skippedCheck(QStringLiteral("gamepad"), QStringLiteral("Gamepad"),
                                          QStringLiteral("Gamepad probe is not configured.")));
    }
    if (probes.tpm) {
        report.checks.append(evaluateTpm(*probes.tpm));
    } else {
        report.checks.append(skippedCheck(QStringLiteral("tpm"), QStringLiteral("TPM 2.0 key storage"),
                                          QStringLiteral("TPM probe is not configured.")));
    }
    if (probes.kiosk) {
        report.checks.append(evaluateKiosk(*probes.kiosk));
    } else {
        report.checks.append(skippedCheck(QStringLiteral("kiosk-boot"), QStringLiteral("Kiosk boot session"),
                                          QStringLiteral("Kiosk probe is not configured.")));
    }
    return report;
}

Report sampleReport()
{
    auto make = [](const QString &id, const QString &name, Status status, const QString &detail,
                   const QVariantMap &metrics = {}) {
        CheckResult check;
        check.id = id;
        check.name = name;
        check.status = status;
        check.detail = detail;
        check.metrics = metrics;
        return check;
    };
    const QString hdrState = QStringLiteral("HDMI-A-1 3840x2160@60.000 Hz; HDR enabled");
    Report report;
    report.checks = {
        make(QStringLiteral("hdr10-boot"), QStringLiteral("HDR10 output at cold boot"), Status::Pass,
             QStringLiteral("HDR10 output active; KWin output state: %1").arg(hdrState)),
        make(QStringLiteral("hdr10-resume"), QStringLiteral("HDR10 output after resume"), Status::Pass,
             QStringLiteral("HDR10 output active; KWin output state: %1").arg(hdrState)),
        make(QStringLiteral("hdr10-refresh-cycle"),
             QStringLiteral("HDR10 output across 23.976 and 60 Hz switch"), Status::Pass,
             QStringLiteral("HDR10 output active; KWin output state: HDMI-A-1 3840x2160@23.976 Hz; HDR enabled -> "
                            "HDMI-A-1 3840x2160@60.000 Hz; HDR enabled")),
        make(QStringLiteral("decode-hevc10"), QStringLiteral("HEVC 10-bit hardware decoding"), Status::Pass,
             QStringLiteral("hardware decoder vaapi; 0 dropped frames over 60.0 s (from 0 to 0)")),
        make(QStringLiteral("decode-av1"), QStringLiteral("AV1 hardware decoding"), Status::Pass,
             QStringLiteral("hardware decoder vaapi; 0 dropped frames over 60.0 s (from 0 to 0)")),
        make(QStringLiteral("passthrough-ac3"), QStringLiteral("AC-3 bitstream passthrough"), Status::Pass,
             QStringLiteral("bitstream passthrough for AC-3 available on HDA Intel PCH HDMI")),
        make(QStringLiteral("passthrough-eac3"), QStringLiteral("E-AC-3 bitstream passthrough"), Status::Pass,
             QStringLiteral("bitstream passthrough for E-AC-3 available on HDA Intel PCH HDMI")),
        make(QStringLiteral("passthrough-dtshd"), QStringLiteral("DTS-HD bitstream passthrough"), Status::Pass,
             QStringLiteral("bitstream passthrough for DTS-HD available on HDA Intel PCH HDMI")),
        make(QStringLiteral("passthrough-truehd"), QStringLiteral("TrueHD bitstream passthrough"), Status::Pass,
             QStringLiteral("bitstream passthrough for TrueHD available on HDA Intel PCH HDMI")),
        make(QStringLiteral("bit-perfect-44100"), QStringLiteral("Bit-perfect output at 44.1 kHz"), Status::Pass,
             QStringLiteral("MusicEngine reported bit-perfect output at 44100 Hz on PipeWire HDMI")),
        make(QStringLiteral("bit-perfect-96000"), QStringLiteral("Bit-perfect output at 96 kHz"), Status::Pass,
             QStringLiteral("MusicEngine reported bit-perfect output at 96000 Hz on PipeWire HDMI")),
        make(QStringLiteral("cec-keys"), QStringLiteral("HDMI-CEC remote keys"), Status::Pass,
             QStringLiteral("CEC remote keys arrived from /dev/cec0")),
        make(QStringLiteral("cec-wake"), QStringLiteral("HDMI-CEC TV wake"), Status::Pass,
             QStringLiteral("CEC TV wake sent from /dev/cec0")),
        make(QStringLiteral("gamepad"), QStringLiteral("Gamepad"), Status::Skip,
             QStringLiteral("No gamepad detected (no /dev/input/event* devices).")),
        make(QStringLiteral("tpm"), QStringLiteral("TPM 2.0 key storage"), Status::Pass,
             QStringLiteral("TPM accessible; 40 proofs signed in 180.0 ms (limit 500 ms)")),
        make(QStringLiteral("kiosk-boot"), QStringLiteral("Kiosk boot session"), Status::Pass,
             QStringLiteral("Kiosk session active (XDG_SESSION_DESKTOP=baander-tv; KWin Wayland; no plasmashell)")),
    };
    return report;
}

} // namespace baander::qualify
