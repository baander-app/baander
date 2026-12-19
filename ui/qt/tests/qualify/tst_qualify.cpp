#include "qualify.h"
#include "qualify_clips.h"
#include "system_probes.h"

#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QProcess>
#include <QProcessEnvironment>
#include <QSet>
#include <QTemporaryDir>
#include <QTest>

#include <functional>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::qualify;

namespace {

HdrObservation passingHdr()
{
    HdrObservation observation;
    observation.available = true;
    observation.compositorColorManagement = true;
    observation.vulkan = true;
    observation.hdrActive = true;
    observation.refreshCycleVerified = true;
    observation.kwinOutputState = u"HDMI-A-1 3840x2160@60.000 Hz; HDR enabled"_s;
    return observation;
}

DecodeObservation passingDecode()
{
    DecodeObservation observation;
    observation.available = true;
    observation.decoderPresent = true;
    observation.hardwareDecodeActive = true;
    observation.decoder = u"vaapi"_s;
    observation.droppedFramesStart = 0;
    observation.droppedFramesEnd = 0;
    observation.detail = u"hwdec-current=vaapi"_s;
    return observation;
}

PassthroughObservation passingPassthrough()
{
    PassthroughObservation observation;
    observation.available = true;
    observation.outputDevice = u"HDA Intel PCH HDMI"_s;
    observation.codecs = {u"ac3"_s, u"eac3"_s, u"dts-hd"_s, u"truehd"_s};
    return observation;
}

BitPerfectObservation passingBitPerfect()
{
    BitPerfectObservation observation;
    observation.available = true;
    observation.bitPerfect = true;
    observation.outputMode = u"bit-perfect"_s;
    observation.outputDevice = u"PipeWire HDMI"_s;
    return observation;
}

TpmObservation readyTpm()
{
    TpmObservation observation;
    observation.result = baander::core::TpmProbeResult::ready(180.0, 40);
    observation.summary = u"TPM (40 proofs in 180.0 ms)"_s;
    return observation;
}

struct FakeHdrProbe final : HdrProbe
{
    HdrObservation boot = passingHdr();
    HdrObservation resume = passingHdr();
    HdrObservation cycle = passingHdr();
    int calls = 0;

    HdrObservation observe(HdrPhase phase) override
    {
        ++calls;
        if (phase == HdrPhase::ColdBoot) return boot;
        if (phase == HdrPhase::Resume) return resume;
        return cycle;
    }
};

struct FakeDecodeProbe final : DecodeProbe
{
    std::function<DecodeObservation(const DecodeTarget &, double)> handler;
    double lastWindowSeconds = 0.0;
    QStringList targets;

    DecodeObservation inspect(const DecodeTarget &target, double windowSeconds) override
    {
        lastWindowSeconds = windowSeconds;
        targets.append(target.codec);
        if (handler) return handler(target, windowSeconds);
        return passingDecode();
    }
};

struct FakePassthroughProbe final : PassthroughProbe
{
    PassthroughObservation observation = passingPassthrough();
    int calls = 0;

    PassthroughObservation inspect() override
    {
        ++calls;
        return observation;
    }
};

struct FakeBitPerfectProbe final : BitPerfectProbe
{
    QMap<int, BitPerfectObservation> observations;
    QStringList rates;

    FakeBitPerfectProbe()
    {
        observations.insert(44100, passingBitPerfect());
        observations.insert(96000, passingBitPerfect());
    }

    BitPerfectObservation inspect(int sampleRate) override
    {
        rates.append(QString::number(sampleRate));
        return observations.value(sampleRate, passingBitPerfect());
    }
};

struct FakeCecProbe final : CecProbe
{
    CecObservation observation;
    int calls = 0;

    FakeCecProbe()
    {
        observation.available = true;
        observation.device = u"/dev/cec0"_s;
        observation.keys = ProbeOutcome{Status::Pass, u"CEC remote keys arrived from /dev/cec0"_s, {}};
        observation.wake = ProbeOutcome{Status::Pass, u"CEC TV wake sent from /dev/cec0"_s, {}};
    }

    CecObservation inspect() override
    {
        ++calls;
        return observation;
    }
};

struct FakeGamepadProbe final : GamepadProbe
{
    GamepadObservation observation;

    FakeGamepadProbe()
    {
        observation.available = true;
        observation.detected = true;
        observation.device = u"1 SDL3 gamepad"_s;
    }

    GamepadObservation inspect() override { return observation; }
};

struct FakeTpmProbe final : TpmProbe
{
    TpmObservation observation = readyTpm();
    TpmObservation inspect() override { return observation; }
};

struct FakeKioskProbe final : KioskProbe
{
    KioskObservation observation;

    FakeKioskProbe()
    {
        observation.boxSession = true;
        observation.sessionMarker = u"XDG_SESSION_DESKTOP=baander-tv"_s;
        observation.wayland = true;
        observation.kwinRunning = true;
    }

    KioskObservation inspect() override { return observation; }
};

struct FakeProbes
{
    std::shared_ptr<FakeHdrProbe> hdr = std::make_shared<FakeHdrProbe>();
    std::shared_ptr<FakeDecodeProbe> decode = std::make_shared<FakeDecodeProbe>();
    std::shared_ptr<FakePassthroughProbe> passthrough = std::make_shared<FakePassthroughProbe>();
    std::shared_ptr<FakeBitPerfectProbe> bitPerfect = std::make_shared<FakeBitPerfectProbe>();
    std::shared_ptr<FakeCecProbe> cec = std::make_shared<FakeCecProbe>();
    std::shared_ptr<FakeGamepadProbe> gamepad = std::make_shared<FakeGamepadProbe>();
    std::shared_ptr<FakeTpmProbe> tpm = std::make_shared<FakeTpmProbe>();
    std::shared_ptr<FakeKioskProbe> kiosk = std::make_shared<FakeKioskProbe>();

    QualificationProbeSet set() const
    {
        QualificationProbeSet probes;
        probes.hdr = hdr;
        probes.decode = decode;
        probes.passthrough = passthrough;
        probes.bitPerfect = bitPerfect;
        probes.cec = cec;
        probes.gamepad = gamepad;
        probes.tpm = tpm;
        probes.kiosk = kiosk;
        return probes;
    }
};

const CheckResult *findCheck(const Report &report, const QString &id)
{
    for (const CheckResult &check : report.checks) {
        if (check.id == id) return &check;
    }
    return nullptr;
}

QString checkStatus(const Report &report, const QString &id)
{
    const CheckResult *check = findCheck(report, id);
    if (check == nullptr) return u"missing"_s;
    return statusName(check->status);
}

QString checkDetail(const Report &report, const QString &id)
{
    const CheckResult *check = findCheck(report, id);
    return check == nullptr ? QString() : check->detail;
}

} // namespace

class QualifyTest : public QObject
{
    Q_OBJECT

private slots:
    void defaultChecksPassAndReportJsonShapeIsStable()
    {
        FakeProbes fake;
        const QualificationProbeSet probes = fake.set();
        const Report report = runQualification(probes);
        QCOMPARE(report.checks.size(), 16);
        QCOMPARE(report.count(Status::Pass), 16);
        QCOMPARE(report.count(Status::Fail), 0);
        QCOMPARE(report.count(Status::Skip), 0);
        QVERIFY(report.passed());
        QCOMPARE(report.exitCode(), 0);
        QCOMPARE(report.overallStatus(), u"PASS"_s);
        QCOMPARE(report.summaryText(), u"16 passed · 0 failed · 0 skipped"_s);

        const QSet<QString> expectedIds{
            u"hdr10-boot"_s, u"hdr10-resume"_s, u"hdr10-refresh-cycle"_s,
            u"decode-hevc10"_s, u"decode-av1"_s,
            u"passthrough-ac3"_s, u"passthrough-eac3"_s, u"passthrough-dtshd"_s, u"passthrough-truehd"_s,
            u"bit-perfect-44100"_s, u"bit-perfect-96000"_s,
            u"cec-keys"_s, u"cec-wake"_s, u"gamepad"_s, u"tpm"_s, u"kiosk-boot"_s,
        };
        QSet<QString> actualIds;
        for (const CheckResult &check : report.checks) {
            actualIds.insert(check.id);
            QVERIFY(!check.name.isEmpty());
            QVERIFY(!check.detail.isEmpty());
        }
        QCOMPARE(actualIds, expectedIds);

        const QJsonObject json = report.toJson();
        QCOMPARE(json.value(u"tool"_s).toString(), u"baander-qualify"_s);
        QCOMPARE(json.value(u"schemaVersion"_s).toInt(), 1);
        QCOMPARE(json.value(u"status"_s).toString(), u"pass"_s);
        const QJsonObject summary = json.value(u"summary"_s).toObject();
        QCOMPARE(summary.value(u"pass"_s).toInt(), 16);
        QCOMPARE(summary.value(u"fail"_s).toInt(), 0);
        QCOMPARE(summary.value(u"skip"_s).toInt(), 0);
        QCOMPARE(summary.value(u"total"_s).toInt(), 16);
        const QJsonArray checks = json.value(u"checks"_s).toArray();
        QCOMPARE(checks.size(), 16);
        const QJsonObject first = checks.first().toObject();
        QCOMPARE(first.value(u"id"_s).toString(), u"hdr10-boot"_s);
        QCOMPARE(first.value(u"name"_s).toString(), u"HDR10 output at cold boot"_s);
        QCOMPARE(first.value(u"status"_s).toString(), u"PASS"_s);
        QVERIFY(!first.value(u"detail"_s).toString().isEmpty());

        const QString text = report.toText();
        QVERIFY(text.contains(u"[PASS] HDR10 output at cold boot"_s));
        QVERIFY(text.contains(u"16 passed · 0 failed · 0 skipped"_s));
        QVERIFY(text.contains(u"Result: PASS"_s));

        const QVariantList variant = report.toVariantList();
        QCOMPARE(variant.size(), 16);
        QCOMPARE(variant.first().toMap().value(u"status"_s).toString(), u"PASS"_s);
    }

    void simulatedDesktopSkipsOnlyCecAndTpmAndRunsTheRest()
    {
        FakeProbes fake;
        fake.cec->observation = CecObservation{};
        fake.cec->observation.available = false;
        fake.cec->observation.unavailableReason = u"No HDMI-CEC device (/dev/cec*) found."_s;
        fake.tpm->observation = TpmObservation{};
        fake.tpm->observation.result = baander::core::TpmProbeResult::missing(u"No TPM device node found."_s);

        const Report report = runQualification(fake.set(), 5.0);
        QSet<QString> skipped;
        for (const CheckResult &check : report.checks) {
            if (check.status == Status::Skip) skipped.insert(check.id);
            else QVERIFY2(check.status == Status::Pass || check.status == Status::Fail,
                          qPrintable(check.id));
        }
        QCOMPARE(skipped, QSet<QString>({u"cec-keys"_s, u"cec-wake"_s, u"tpm"_s}));
        QCOMPARE(report.count(Status::Skip), 3);
        QCOMPARE(report.count(Status::Pass), 13);
        QCOMPARE(report.exitCode(), 0);
        QVERIFY(report.passed());
        QCOMPARE(fake.decode->targets, QStringList({u"hevc"_s, u"av1"_s}));
        QCOMPARE(fake.decode->lastWindowSeconds, 5.0);
        QCOMPARE(fake.hdr->calls, 3);
        QCOMPARE(fake.passthrough->calls, 1);
        QCOMPARE(fake.cec->calls, 1);
        QCOMPARE(fake.bitPerfect->rates, QStringList({u"44100"_s, u"96000"_s}));
        QVERIFY(checkDetail(report, u"cec-keys"_s).contains(u"/dev/cec"_s));
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"0600 files"_s));
    }

    void missingProbesReportSkipAndExitZero()
    {
        const Report report = runQualification(QualificationProbeSet{});
        QCOMPARE(report.checks.size(), 16);
        QCOMPARE(report.count(Status::Skip), 16);
        QCOMPARE(report.exitCode(), 0);
        QVERIFY(report.toText().contains(u"[SKIP]"_s));
        QVERIFY(report.toText().contains(u"not configured"_s));
    }

    void everyDomainCanFailAndExitStatusIsNonZero()
    {
        FakeProbes fake;
        fake.hdr->boot.available = true;
        fake.hdr->boot.compositorColorManagement = false;
        fake.hdr->boot.vulkan = false;
        fake.hdr->boot.hdrActive = false;
        fake.hdr->boot.kwinOutputState = u"HDMI-A-1 3840x2160@60.000 Hz; HDR disabled"_s;
        fake.decode->handler = [](const DecodeTarget &, double) {
            DecodeObservation observation = passingDecode();
            observation.hardwareDecodeActive = false;
            observation.decoder = u"no"_s;
            return observation;
        };
        fake.passthrough->observation.codecs = {u"ac3"_s};
        fake.bitPerfect->observations[44100] = BitPerfectObservation{true, {}, false, u"processed"_s,
                                                                     u"PipeWire HDMI"_s, {}, {}, {}};
        fake.cec->observation.wake = ProbeOutcome{Status::Fail, u"wake message refused"_s, {}};
        fake.gamepad->observation.failureReason = u"SDL3 reported a gamepad error"_s;
        fake.tpm->observation.result = baander::core::TpmProbeResult::tooSlow(820.0, 40);
        fake.kiosk->observation.plasmashellRunning = true;

        const Report report = runQualification(fake.set());
        QVERIFY(report.hasFailures());
        QCOMPARE(report.exitCode(), 1);
        QCOMPARE(report.overallStatus(), u"FAIL"_s);
        QCOMPARE(report.toJson().value(u"status"_s).toString(), u"fail"_s);
        QVERIFY(checkStatus(report, u"hdr10-boot"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"decode-hevc10"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"decode-av1"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"passthrough-ac3"_s) == u"PASS"_s);
        QVERIFY(checkStatus(report, u"passthrough-eac3"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"bit-perfect-44100"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"bit-perfect-96000"_s) == u"PASS"_s);
        QVERIFY(checkStatus(report, u"cec-wake"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"gamepad"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"tpm"_s) == u"FAIL"_s);
        QVERIFY(checkStatus(report, u"kiosk-boot"_s) == u"FAIL"_s);
        QVERIFY(checkDetail(report, u"passthrough-eac3"_s).contains(u"offered: ac3"_s));
    }

    void failedHdrCheckNamesTheObservedKwinOutputState()
    {
        FakeProbes fake;
        fake.hdr->boot.available = true;
        fake.hdr->boot.compositorColorManagement = true;
        fake.hdr->boot.vulkan = true;
        fake.hdr->boot.hdrActive = false;
        fake.hdr->boot.kwinOutputState = u"HDMI-A-1 3840x2160@60.000 Hz; HDR disabled"_s;
        fake.hdr->cycle.available = true;
        fake.hdr->cycle.compositorColorManagement = true;
        fake.hdr->cycle.vulkan = true;
        fake.hdr->cycle.hdrActive = false;
        fake.hdr->cycle.refreshCycleVerified = false;
        fake.hdr->cycle.kwinOutputState = u"23.976 Hz: HDMI-A-1 3840x2160@23.976 Hz; HDR disabled"_s;
        fake.hdr->cycle.detail = u"output was not at 23.976 Hz"_s;

        const Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"hdr10-boot"_s), u"FAIL"_s);
        const QString bootDetail = checkDetail(report, u"hdr10-boot"_s);
        QVERIFY2(bootDetail.contains(u"HDMI-A-1 3840x2160@60.000 Hz"_s), qPrintable(bootDetail));
        QVERIFY2(bootDetail.contains(u"HDR disabled"_s), qPrintable(bootDetail));
        QVERIFY2(bootDetail.contains(u"KWin output state"_s), qPrintable(bootDetail));
        QVERIFY2(bootDetail.contains(u"HDR10 output is not active"_s), qPrintable(bootDetail));

        QCOMPARE(checkStatus(report, u"hdr10-refresh-cycle"_s), u"FAIL"_s);
        const QString cycleDetail = checkDetail(report, u"hdr10-refresh-cycle"_s);
        QVERIFY2(cycleDetail.contains(u"23.976 Hz: HDMI-A-1"_s), qPrintable(cycleDetail));
        QVERIFY2(cycleDetail.contains(u"output was not at 23.976 Hz"_s), qPrintable(cycleDetail));
        QVERIFY2(cycleDetail.contains(u"refresh-rate switch"_s), qPrintable(cycleDetail));
    }

    void hdrWithoutKwinSessionSkipsWithReason()
    {
        FakeProbes fake;
        fake.hdr->boot = HdrObservation{};
        fake.hdr->boot.available = false;
        fake.hdr->boot.unavailableReason = u"No KWin Wayland display session detected."_s;
        const Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"hdr10-boot"_s), u"SKIP"_s);
        QVERIFY(checkDetail(report, u"hdr10-boot"_s).contains(u"No KWin Wayland display session"_s));
    }

    void describeKwinOutputStateReportsModeAndHdrState()
    {
        const QString enabled = QStringLiteral(
            "Output: 1 HDMI-A-1\n"
            "\tenabled\n"
            "\tModes: 1:3840x2160@60.000* 2:3840x2160@23.976\n"
            "\tHDR: enabled\n");
        bool hdr = false;
        const QString enabledText = describeKwinOutputState(enabled, &hdr);
        QVERIFY(hdr);
        QVERIFY2(enabledText.contains(u"HDMI-A-1"_s), qPrintable(enabledText));
        QVERIFY2(enabledText.contains(u"3840x2160@60.000 Hz"_s), qPrintable(enabledText));
        QVERIFY2(enabledText.contains(u"HDR: enabled"_s), qPrintable(enabledText));

        const QString disabled = QStringLiteral(
            "Output: 1 DP-2\n"
            "\tModes: 1:2560x1440@59.94*\n"
            "\tHDR: disabled\n");
        const QString disabledText = describeKwinOutputState(disabled, &hdr);
        QVERIFY(!hdr);
        QVERIFY2(disabledText.contains(u"DP-2"_s), qPrintable(disabledText));
        QVERIFY2(disabledText.contains(u"HDR: disabled"_s), qPrintable(disabledText));

        const QString unreported = QStringLiteral(
            "Output: 1 HDMI-A-1\n"
            "\tModes: 1:1920x1080@60.00*\n");
        const QString unreportedText = describeKwinOutputState(unreported, &hdr);
        QVERIFY(!hdr);
        QVERIFY2(unreportedText.contains(u"HDR state not reported"_s), qPrintable(unreportedText));
    }

    void decodeWindowsAndDroppedFramesAreApplied()
    {
        FakeProbes fake;
        fake.decode->handler = [](const DecodeTarget &target, double windowSeconds) {
            Q_UNUSED(windowSeconds);
            DecodeObservation observation = passingDecode();
            if (target.codec == u"hevc"_s) {
                observation.droppedFramesStart = 2;
                observation.droppedFramesEnd = 4;
            } else {
                observation.droppedFramesStart = 0;
                observation.droppedFramesEnd = 7;
            }
            return observation;
        };
        Report report = runQualification(fake.set(), 60.0);
        QCOMPARE(checkStatus(report, u"decode-hevc10"_s), u"PASS"_s);
        QVERIFY(checkDetail(report, u"decode-hevc10"_s).contains(u"2 dropped frames over 60.0 s"_s));
        QCOMPARE(checkStatus(report, u"decode-av1"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"decode-av1"_s).contains(u"dropped frames rose by 7"_s));
        QCOMPARE(allowedDroppedFrames(60.0), 2);
        QCOMPARE(allowedDroppedFrames(30.0), 1);
        QCOMPARE(allowedDroppedFrames(29.0), 0);

        fake.decode->handler = [](const DecodeTarget &, double) {
            DecodeObservation observation = passingDecode();
            observation.decoderPresent = false;
            observation.hardwareDecodeActive = false;
            return observation;
        };
        report = runQualification(fake.set(), 60.0);
        QCOMPARE(checkStatus(report, u"decode-hevc10"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"decode-hevc10"_s).contains(u"no HEVC decoder"_s));
        QCOMPARE(checkStatus(report, u"decode-av1"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"decode-av1"_s).contains(u"no AV1 decoder"_s));

        fake.decode->handler = [](const DecodeTarget &, double) {
            DecodeObservation observation;
            observation.available = false;
            observation.skipReason = u"No GPU render node found."_s;
            return observation;
        };
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"decode-hevc10"_s), u"SKIP"_s);
        QVERIFY(checkDetail(report, u"decode-hevc10"_s).contains(u"No GPU render node"_s));
    }

    void passthroughReportsEachCodec()
    {
        FakeProbes fake;
        fake.passthrough->observation.available = true;
        fake.passthrough->observation.outputDevice = u"HDA HDMI"_s;
        fake.passthrough->observation.codecs = {u"ac3"_s, u"dts-hd"_s};
        Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"passthrough-ac3"_s), u"PASS"_s);
        QCOMPARE(checkStatus(report, u"passthrough-eac3"_s), u"FAIL"_s);
        QCOMPARE(checkStatus(report, u"passthrough-dtshd"_s), u"PASS"_s);
        QCOMPARE(checkStatus(report, u"passthrough-truehd"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"passthrough-truehd"_s).contains(u"offered: ac3, dts-hd"_s));

        fake.passthrough->observation = PassthroughObservation{};
        fake.passthrough->observation.available = false;
        fake.passthrough->observation.skipReason = u"No audio output device found."_s;
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"passthrough-ac3"_s), u"SKIP"_s);
        QVERIFY(checkDetail(report, u"passthrough-ac3"_s).contains(u"No audio output"_s));
    }

    void bitPerfectReportsBothRatesAndSkipsWithoutAudio()
    {
        FakeProbes fake;
        fake.bitPerfect->observations[44100] = passingBitPerfect();
        fake.bitPerfect->observations[96000] = BitPerfectObservation{
            true, {}, false, u"processed"_s, u"PipeWire HDMI"_s, {}, u"PipeWire resampled"_s, {}};
        Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"bit-perfect-44100"_s), u"PASS"_s);
        QCOMPARE(checkStatus(report, u"bit-perfect-96000"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"bit-perfect-96000"_s).contains(u"processed output"_s));
        QVERIFY(checkDetail(report, u"bit-perfect-96000"_s).contains(u"PipeWire resampled"_s));

        fake.bitPerfect->observations.clear();
        for (const int rate : {44100, 96000}) {
            BitPerfectObservation observation;
            observation.available = false;
            observation.skipReason = u"No audio output device found."_s;
            fake.bitPerfect->observations.insert(rate, observation);
        }
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"bit-perfect-44100"_s), u"SKIP"_s);
        QCOMPARE(checkStatus(report, u"bit-perfect-96000"_s), u"SKIP"_s);
    }

    void cecSeamHandlesPassFailSkipAndMissingDevice()
    {
        FakeProbes fake;
        fake.cec->observation.keys = ProbeOutcome{Status::Fail, u"no CEC_RECEIVE events"_s, {}};
        fake.cec->observation.wake = ProbeOutcome{Status::Skip, u"wake probe not available"_s, {}};
        Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"cec-keys"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"cec-keys"_s).contains(u"no CEC_RECEIVE events"_s));
        QCOMPARE(checkStatus(report, u"cec-wake"_s), u"SKIP"_s);

        fake.cec->observation = CecObservation{};
        fake.cec->observation.available = false;
        fake.cec->observation.unavailableReason = u"No HDMI-CEC device (/dev/cec*) found."_s;
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"cec-keys"_s), u"SKIP"_s);
        QCOMPARE(checkStatus(report, u"cec-wake"_s), u"SKIP"_s);
        QVERIFY(checkDetail(report, u"cec-wake"_s).contains(u"/dev/cec"_s));
    }

    void gamepadReportsDetectedMissingAndErrors()
    {
        FakeProbes fake;
        Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"gamepad"_s), u"PASS"_s);
        QVERIFY(checkDetail(report, u"gamepad"_s).contains(u"1 SDL3 gamepad"_s));

        fake.gamepad->observation.available = false;
        fake.gamepad->observation.skipReason = u"No gamepad detected."_s;
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"gamepad"_s), u"SKIP"_s);
        QVERIFY(checkDetail(report, u"gamepad"_s).contains(u"No gamepad detected"_s));

        fake.gamepad->observation.available = true;
        fake.gamepad->observation.failureReason = u"SDL3 reported a gamepad error"_s;
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"gamepad"_s), u"FAIL"_s);
    }

    void tpmReportsPresenceAccessAndSigningLatency()
    {
        FakeProbes fake;
        fake.tpm->observation = TpmObservation{};
        fake.tpm->observation.result = baander::core::TpmProbeResult::missing(u"No TPM device node found."_s);
        Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"tpm"_s), u"SKIP"_s);
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"0600 files"_s));

        fake.tpm->observation = readyTpm();
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"tpm"_s), u"PASS"_s);
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"40 proofs"_s));
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"180.0 ms"_s));

        fake.tpm->observation.result = baander::core::TpmProbeResult::tooSlow(750.0, 40);
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"tpm"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"750.0 ms"_s));
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"500 ms"_s));

        fake.tpm->observation.result = baander::core::TpmProbeResult::unopenable(u"Permission denied"_s);
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"tpm"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"app user"_s));
        QVERIFY(checkDetail(report, u"tpm"_s).contains(u"Permission denied"_s));
    }

    void kioskInspectionChecksMarkersWaylandKwinAndPlasmashell()
    {
        QProcessEnvironment unmarked;
        KioskObservation none = inspectKiosk(unmarked, {u"kwin_wayland"_s});
        QVERIFY(!none.boxSession);
        QVERIFY(!none.skipReason.isEmpty());

        QProcessEnvironment box;
        box.insert(u"XDG_SESSION_DESKTOP"_s, u"baander-tv"_s);
        box.insert(u"XDG_SESSION_TYPE"_s, u"wayland"_s);
        KioskObservation good = inspectKiosk(box, {u"kwin_wayland"_s, u"baander"_s});
        QVERIFY(good.boxSession);
        QVERIFY(good.wayland);
        QVERIFY(good.kwinRunning);
        QVERIFY(!good.plasmashellRunning);
        QCOMPARE(good.sessionMarker, u"XDG_SESSION_DESKTOP=baander-tv"_s);

        KioskObservation desktop = inspectKiosk(box, {u"kwin_wayland"_s, u"plasmashell"_s});
        QVERIFY(desktop.plasmashellRunning);

        QProcessEnvironment missingKwin;
        missingKwin.insert(u"BAANDER_KIOSK"_s, u"1"_s);
        missingKwin.insert(u"XDG_SESSION_TYPE"_s, u"wayland"_s);
        KioskObservation noKwin = inspectKiosk(missingKwin, {u"baander"_s});
        QVERIFY(noKwin.boxSession);
        QVERIFY(!noKwin.kwinRunning);

        QProcessEnvironment x11;
        x11.insert(u"BAANDER_KIOSK"_s, u"1"_s);
        x11.insert(u"XDG_SESSION_TYPE"_s, u"x11"_s);
        KioskObservation notWayland = inspectKiosk(x11, {u"kwin_wayland"_s});
        QVERIFY(!notWayland.wayland);

        FakeProbes fake;
        fake.kiosk->observation = good;
        Report report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"kiosk-boot"_s), u"PASS"_s);

        fake.kiosk->observation = desktop;
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"kiosk-boot"_s), u"FAIL"_s);
        QVERIFY(checkDetail(report, u"kiosk-boot"_s).contains(u"plasmashell"_s));

        fake.kiosk->observation = none;
        report = runQualification(fake.set());
        QCOMPARE(checkStatus(report, u"kiosk-boot"_s), u"SKIP"_s);
    }

    void recordedResultRoundTripsThroughJsonAndRejectsMalformedFixtures()
    {
        const Report sample = sampleReport();
        QCOMPARE(sample.checks.size(), 16);
        QCOMPARE(sample.exitCode(), 0);
        QCOMPARE(sample.count(Status::Skip), 1);
        QVERIFY(sample.toText().contains(u"[SKIP] Gamepad"_s));

        QString error;
        const std::optional<Report> parsed = Report::fromJson(sample.toJson(), &error);
        QVERIFY2(parsed.has_value(), qPrintable(error));
        QCOMPARE(parsed->checks.size(), 16);
        QCOMPARE(parsed->toJson(), sample.toJson());
        QCOMPARE(parsed->summaryText(), sample.summaryText());

        QJsonObject missingChecks;
        QVERIFY(!Report::fromJson(missingChecks, &error).has_value());
        QVERIFY(!error.isEmpty());

        QJsonObject badStatus = sample.toJson();
        QJsonArray checks = badStatus.value(u"checks"_s).toArray();
        QJsonObject first = checks.first().toObject();
        first.insert(u"status"_s, u"MAYBE"_s);
        checks.replace(0, first);
        badStatus.insert(u"checks"_s, checks);
        QVERIFY(!Report::fromJson(badStatus, &error).has_value());
        QVERIFY(error.contains(u"PASS, FAIL or SKIP"_s));
    }

    void cliJsonNoWindowAndExitStatusFollowTheReport()
    {
        QProcess process;
        process.start(QStringLiteral(BAANDER_QUALIFY_BINARY), {u"--sample"_s, u"--json"_s});
        QVERIFY2(process.waitForFinished(30000), qPrintable(process.errorString()));
        QCOMPARE(process.exitStatus(), QProcess::NormalExit);
        QCOMPARE(process.exitCode(), 0);
        const QJsonDocument sampleJson = QJsonDocument::fromJson(process.readAllStandardOutput());
        QVERIFY(sampleJson.isObject());
        QCOMPARE(sampleJson.object().value(u"status"_s).toString(), u"pass"_s);
        QCOMPARE(sampleJson.object().value(u"summary"_s).toObject().value(u"total"_s).toInt(), 16);

        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString failingFixture = directory.filePath(u"failing.json"_s);
        QFile fixture(failingFixture);
        QVERIFY(fixture.open(QIODevice::WriteOnly));
        fixture.write(R"({"checks":[{"id":"sample","name":"Recorded failure","status":"FAIL","detail":"Observed state"}]})");
        fixture.close();

        process.start(QStringLiteral(BAANDER_QUALIFY_BINARY), {u"--fixture"_s, failingFixture, u"--json"_s});
        QVERIFY2(process.waitForFinished(30000), qPrintable(process.errorString()));
        QCOMPARE(process.exitStatus(), QProcess::NormalExit);
        QCOMPARE(process.exitCode(), 1);
        const QJsonDocument failureJson = QJsonDocument::fromJson(process.readAllStandardOutput());
        QVERIFY(failureJson.isObject());
        QCOMPARE(failureJson.object().value(u"status"_s).toString(), u"fail"_s);
        QCOMPARE(failureJson.object().value(u"summary"_s).toObject().value(u"fail"_s).toInt(), 1);
        const QJsonObject check = failureJson.object().value(u"checks"_s).toArray().first().toObject();
        QCOMPARE(check.value(u"status"_s).toString(), u"FAIL"_s);
        QCOMPARE(check.value(u"detail"_s).toString(), u"Observed state"_s);

        process.start(QStringLiteral(BAANDER_QUALIFY_BINARY), {u"--fixture"_s, failingFixture, u"--no-window"_s});
        QVERIFY2(process.waitForFinished(30000), qPrintable(process.errorString()));
        QCOMPARE(process.exitCode(), 1);
        const QString text = QString::fromUtf8(process.readAllStandardOutput());
        QVERIFY2(text.contains(u"[FAIL] Recorded failure: Observed state"_s), qPrintable(text));

        const QString badFixture = directory.filePath(u"bad.json"_s);
        QFile bad(badFixture);
        QVERIFY(bad.open(QIODevice::WriteOnly));
        bad.write(R"({"checks":"not-an-array"})");
        bad.close();
        process.start(QStringLiteral(BAANDER_QUALIFY_BINARY), {u"--fixture"_s, badFixture, u"--json"_s});
        QVERIFY2(process.waitForFinished(30000), qPrintable(process.errorString()));
        QCOMPARE(process.exitCode(), 2);
    }

    void systemProbeSetWiresEveryProbe()
    {
        const QualificationProbeSet probes = systemProbeSet();
        QVERIFY(probes.hdr != nullptr);
        QVERIFY(probes.decode != nullptr);
        QVERIFY(probes.passthrough != nullptr);
        QVERIFY(probes.bitPerfect != nullptr);
        QVERIFY(probes.cec != nullptr);
        QVERIFY(probes.gamepad != nullptr);
        QVERIFY(probes.tpm != nullptr);
        QVERIFY(probes.kiosk != nullptr);

        const QByteArray hevc = hevc10QualificationClip();
        const QByteArray av1 = av1QualificationClip();
        QVERIFY(hevc.size() > 1000);
        QVERIFY(av1.size() > 1000);
        QCOMPARE(hevc.mid(4, 4), QByteArrayLiteral("ftyp"));
        QCOMPARE(av1.mid(4, 4), QByteArrayLiteral("ftyp"));
    }
};

QTEST_GUILESS_MAIN(QualifyTest)
#include "tst_qualify.moc"
