#include "system_probes.h"
#include "system_probe_factories.h"

#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/tpm_key_store.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QLibrary>
#include <QProcessEnvironment>
#include <QStandardPaths>

#include <algorithm>
#include <memory>

namespace baander::qualify {

namespace {

bool truthy(const QString &value)
{
    const QString lower = value.trimmed().toLower();
    return lower == QStringLiteral("1") || lower == QStringLiteral("true") || lower == QStringLiteral("yes")
        || lower == QStringLiteral("on");
}

class SystemCecProbe final : public CecProbe
{
public:
    explicit SystemCecProbe(QString deviceDirectory = QStringLiteral("/dev"))
        : directory_(std::move(deviceDirectory))
    {
    }

    CecObservation inspect() override
    {
        CecObservation observation;
        const QDir directory(directory_);
        const QStringList entries = directory.exists()
            ? directory.entryList({QStringLiteral("cec*")}, QDir::System | QDir::Files | QDir::Readable)
            : QStringList{};
        if (entries.isEmpty()) {
            observation.available = false;
            observation.unavailableReason = QStringLiteral("No HDMI-CEC device (/dev/cec*) found.");
            return observation;
        }
        observation.available = true;
        observation.device = directory.filePath(entries.first());
        const QString detail = QStringLiteral("HDMI-CEC device %1 found; the input layer CEC probe is not attached.")
                                   .arg(observation.device);
        observation.keys.status = Status::Skip;
        observation.keys.detail = detail;
        observation.wake.status = Status::Skip;
        observation.wake.detail = detail;
        return observation;
    }

private:
    QString directory_;
};

class SystemGamepadProbe final : public GamepadProbe
{
public:
    GamepadObservation inspect() override
    {
        GamepadObservation observation;
        const QDir input(QStringLiteral("/dev/input"));
        const QStringList events = input.exists()
            ? input.entryList({QStringLiteral("event*")}, QDir::System | QDir::Files)
            : QStringList{};
        if (events.isEmpty()) {
            observation.available = false;
            observation.skipReason = QStringLiteral("No gamepad detected (no /dev/input/event* devices).");
            return observation;
        }

        QLibrary sdl(QStringLiteral("SDL3"));
        if (!sdl.load()) {
            sdl.setFileName(QStringLiteral("libSDL3.so.0"));
            if (!sdl.load()) {
                observation.available = false;
                observation.skipReason = QStringLiteral("No gamepad detected (SDL3 gamepad probe is unavailable).");
                return observation;
            }
        }
        using InitFunction = bool (*)(unsigned int);
        using QuitFunction = void (*)();
        using GetGamepadsFunction = void *(*)(int *);
        using FreeFunction = void (*)(void *);
        using ErrorFunction = const char *(*)();
        const auto init = reinterpret_cast<InitFunction>(sdl.resolve("SDL_Init"));
        const auto quit = reinterpret_cast<QuitFunction>(sdl.resolve("SDL_Quit"));
        const auto getGamepads = reinterpret_cast<GetGamepadsFunction>(sdl.resolve("SDL_GetGamepads"));
        const auto freeMemory = reinterpret_cast<FreeFunction>(sdl.resolve("SDL_free"));
        const auto errorText = reinterpret_cast<ErrorFunction>(sdl.resolve("SDL_GetError"));
        if (init == nullptr || quit == nullptr || getGamepads == nullptr || freeMemory == nullptr) {
            observation.available = false;
            observation.skipReason = QStringLiteral("No gamepad detected (SDL3 gamepad API is unavailable).");
            return observation;
        }
        // SDL_INIT_GAMEPAD in SDL3.
        if (!init(0x00002000u)) {
            const QString detail = errorText != nullptr ? QString::fromUtf8(errorText()) : QString();
            observation.available = false;
            observation.skipReason = QStringLiteral("No gamepad detected (SDL3 init failed%1).")
                                         .arg(detail.isEmpty() ? QString() : QStringLiteral(": ") + detail);
            return observation;
        }
        int count = 0;
        void *ids = getGamepads(&count);
        if (ids != nullptr) freeMemory(ids);
        quit();
        observation.available = true;
        observation.detected = count > 0;
        if (!observation.detected) {
            observation.skipReason = QStringLiteral("No SDL3 gamepad is connected.");
            return observation;
        }
        observation.device = count == 1 ? QStringLiteral("1 SDL3 gamepad")
                                        : QStringLiteral("%1 SDL3 gamepads").arg(count);
        observation.detail = QStringLiteral("SDL_GetGamepads reported %1 connected.").arg(count);
        observation.metrics.insert(QStringLiteral("gamepadCount"), count);
        return observation;
    }
};

class SystemTpmProbe final : public TpmProbe
{
public:
    TpmObservation inspect() override
    {
        core::FileKeyStore fileStore;
        core::TpmKeyStore tpmStore;
        core::KeyStorage storage(fileStore, tpmStore);
        const core::KeyStorageStatus status = storage.status();
        TpmObservation observation;
        observation.result = status.tpm;
        observation.summary = status.summary;
        observation.metrics.insert(QStringLiteral("summary"), status.summary);
        return observation;
    }
};

class SystemKioskProbe final : public KioskProbe
{
public:
    KioskObservation inspect() override
    {
        return inspectKiosk(QProcessEnvironment::systemEnvironment(), readProcessNames());
    }
};

} // namespace

QStringList readProcessNames()
{
    QStringList names;
    const QDir proc(QStringLiteral("/proc"));
    if (!proc.exists()) return names;
    for (const QString &entry : proc.entryList(QDir::Dirs | QDir::NoDotAndDotDot)) {
        bool ok = false;
        entry.toInt(&ok);
        if (!ok) continue;
        QFile comm(proc.filePath(entry + QStringLiteral("/comm")));
        if (!comm.open(QIODevice::ReadOnly | QIODevice::Text)) continue;
        const QString name = QString::fromUtf8(comm.readLine()).trimmed();
        if (!name.isEmpty()) names.append(name);
    }
    names.removeDuplicates();
    return names;
}

KioskObservation inspectKiosk(const QProcessEnvironment &environment, const QStringList &processNames)
{
    KioskObservation observation;
    QString marker;
    const QStringList markerKeys = {QStringLiteral("XDG_SESSION_DESKTOP"), QStringLiteral("DESKTOP_SESSION")};
    for (const QString &key : markerKeys) {
        const QString value = environment.value(key);
        if (value.contains(QStringLiteral("baander"), Qt::CaseInsensitive)
            || value.contains(QStringLiteral("kiosk"), Qt::CaseInsensitive)) {
            marker = QStringLiteral("%1=%2").arg(key, value);
            break;
        }
    }
    if (marker.isEmpty() && truthy(environment.value(QStringLiteral("BAANDER_KIOSK")))) {
        marker = QStringLiteral("BAANDER_KIOSK=%1").arg(environment.value(QStringLiteral("BAANDER_KIOSK")));
    }
    if (marker.isEmpty() && truthy(environment.value(QStringLiteral("BAANDER_TV_KIOSK")))) {
        marker = QStringLiteral("BAANDER_TV_KIOSK=%1").arg(environment.value(QStringLiteral("BAANDER_TV_KIOSK")));
    }
    if (marker.isEmpty()) {
        observation.boxSession = false;
        observation.skipReason = QStringLiteral("Not booted into the Bånder TV kiosk session (no baander session marker).");
        return observation;
    }

    observation.boxSession = true;
    observation.sessionMarker = marker;
    observation.wayland = environment.value(QStringLiteral("XDG_SESSION_TYPE")).compare(
                              QStringLiteral("wayland"), Qt::CaseInsensitive) == 0
        || !environment.value(QStringLiteral("WAYLAND_DISPLAY")).isEmpty();
    const bool kwinProcess = std::any_of(processNames.cbegin(), processNames.cend(), [](const QString &name) {
        return name == QStringLiteral("kwin_wayland");
    });
    observation.kwinRunning = kwinProcess
        || (processNames.isEmpty() && !environment.value(QStringLiteral("KDE_FULL_SESSION")).isEmpty());
    observation.plasmashellRunning = std::any_of(processNames.cbegin(), processNames.cend(),
                                                 [](const QString &name) { return name == QStringLiteral("plasmashell"); });
    return observation;
}

std::shared_ptr<CecProbe> makeSystemCecProbe()
{
    return std::make_shared<SystemCecProbe>();
}

std::shared_ptr<GamepadProbe> makeSystemGamepadProbe()
{
    return std::make_shared<SystemGamepadProbe>();
}

std::shared_ptr<TpmProbe> makeSystemTpmProbe()
{
    return std::make_shared<SystemTpmProbe>();
}

std::shared_ptr<KioskProbe> makeSystemKioskProbe()
{
    return std::make_shared<SystemKioskProbe>();
}

} // namespace baander::qualify
