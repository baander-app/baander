#include "app/start_check.h"

#include "desktop/book_view_loader.h"
#include "input/gamepad.h"
#include "playback/output_capabilities.h"

#include <QCoreApplication>
#include <QDir>
#include <QFile>
#include <QFontDatabase>
#include <QQuickWindow>
#include <QSettings>
#include <QStandardPaths>
#include <QTimer>

#include <algorithm>
#include <chrono>

using namespace Qt::StringLiterals;
using namespace std::chrono_literals;

namespace baander::app {

namespace {

constexpr auto kOption = "--check-start";
constexpr auto kLongestStart = 60s;

QString gamepadProblem()
{
    input::SdlGamepadSource source;
    const bool started = source.start([](input::GamepadButton, bool) {});
    source.stop();
    return started ? QString() : u"SDL is missing or does not start"_s;
}

QString bookProblem()
{
    const auto module = desktop::bookViewModule();
    return module ? QString() : module.error();
}

} // namespace

std::optional<QString> StartCheck::takeArgument(int &argc, char *argv[])
{
    const auto end = argv + argc;
    const auto option = std::find_if(argv + 1, end, [](const char *argument) { return qstrcmp(argument, kOption) == 0; });
    if (option == end || option + 1 == end) return std::nullopt;
    const QString report = QString::fromLocal8Bit(option[1]);
    std::move(option + 2, end, option);
    argc -= 2;
    argv[argc] = nullptr;
    return report;
}

StartCheck::StartCheck(QString report) : report_(std::move(report))
{
    QStandardPaths::setTestModeEnabled(true);
    QSettings::setPath(QSettings::IniFormat, QSettings::UserScope, settings_.path());
    qputenv("BAANDER_KEY_STORAGE", "file");
    qputenv("BAANDER_BOX_CONFIG", QFile::encodeName(settings_.filePath(u"box.conf"_s)));
}

StartCheck::~StartCheck()
{
    // In test mode these are folders of their own.
    for (const auto location : {QStandardPaths::AppDataLocation, QStandardPaths::AppLocalDataLocation, QStandardPaths::CacheLocation}) {
        QDir(QStandardPaths::writableLocation(location)).removeRecursively();
    }
}

void StartCheck::watch(QQuickWindow *window)
{
    QTimer::singleShot(kLongestStart, this, [this] { finish(u"no frame of the first screen was drawn"_s); });
    if (window == nullptr) {
        QMetaObject::invokeMethod(this, [this] { finish(u"the window was not made"_s); }, Qt::QueuedConnection);
        return;
    }
    // The thread that draws sends the signal.
    connect(window, &QQuickWindow::frameSwapped, this, [this, window] {
        if (window->findChild<QObject *>(u"desktopAuthRoot"_s) != nullptr) finish({});
    }, Qt::QueuedConnection);
}

void StartCheck::finish(const QString &windowProblem)
{
    if (std::exchange(finished_, true)) return;
    const QList<Part> parts{
        {u"window"_s, windowProblem},
        {u"fonts"_s, QFontDatabase::hasFamily(u"Geist"_s) ? QString() : u"those of the app were not loaded"_s},
        {u"libmpv"_s, playback::mpvDecoderCodecs().isEmpty() ? u"it is missing or does not start"_s : QString()},
        {u"books"_s, bookProblem()},
        {u"gamepads"_s, gamepadProblem()},
    };
    bool works = true;
    QFile file(report_);
    const bool open = file.open(QIODevice::WriteOnly | QIODevice::Text);
    if (!open) qCritical().noquote() << "The report" << report_ << "cannot be written:" << file.errorString();
    for (const Part &part : parts) {
        works = works && part.problem.isEmpty();
        if (open) file.write((part.name + u": "_s + (part.problem.isEmpty() ? u"ok"_s : part.problem) + u'\n').toUtf8());
    }
    QCoreApplication::exit(works && open ? EXIT_SUCCESS : EXIT_FAILURE);
}

} // namespace baander::app
