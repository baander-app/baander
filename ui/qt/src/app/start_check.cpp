#include "app/start_check.h"

#include "desktop/book_view_loader.h"
#include "input/gamepad.h"
#include "playback/output_capabilities.h"
#include "typography/fonts.h"

#include <QCoreApplication>
#include <QDir>
#include <QFile>
#include <QFontDatabase>
#include <QJsonDocument>
#include <QJsonObject>
#include <QQmlEngine>
#include <QQuickItem>
#include <QQuickWindow>
#include <QSettings>
#include <QStandardPaths>
#include <QTimer>

#include <algorithm>
#include <chrono>
#include <functional>

using namespace Qt::StringLiterals;
using namespace std::chrono_literals;

namespace baander::app {

namespace {

constexpr auto kOption = "--check-start";
constexpr auto kLongestStart = 60s;
/** Where the app keeps something. The last one belongs to other programs as well. */
QStringList foldersInUse()
{
    QStringList folders;
    for (const auto location : {QStandardPaths::AppDataLocation, QStandardPaths::AppLocalDataLocation, QStandardPaths::CacheLocation,
                                QStandardPaths::GenericConfigLocation}) {
        folders.append(QStandardPaths::writableLocation(location));
    }
    return folders;
}

QString gamepadProblem()
{
    input::SdlGamepadSource source;
    const bool started = source.start([](input::GamepadButton, bool) {});
    source.stop();
    return started ? QString() : u"SDL is missing or does not start"_s;
}

} // namespace

/** Serves the view for books without a book, and hears whether its engine runs. */
class StartCheck::BookHost final : public books::ViewHost
{
public:
    explicit BookHost(std::function<void(const QString &problem)> done) : done_(std::move(done)) {}

    void hear(const QString &event) override
    {
        if (QJsonDocument::fromJson(event.toUtf8()).object()[u"type"_s] == u"ready"_s) done_({});
    }
    std::function<void()> fetch(const QString &, std::shared_ptr<books::FileReceiver> receiver) override
    {
        receiver->fail();
        return [] {};
    }
    QByteArray fontRules() const override { return typography::bundledFontRules("fonts/") + typography::readingFontRules("fonts/"); }
    void takeKeys() override {}
    void giveUp() override { done_(u"its browser has stopped several times"_s); }

private:
    std::function<void(const QString &)> done_;
};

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
    const QStringList ofTheUser = foldersInUse();
    QStandardPaths::setTestModeEnabled(true);
    QStringList own = foldersInUse();
    if (std::ranges::none_of(own, [&](const QString &folder) { return folder.isEmpty() || ofTheUser.contains(folder); })) {
        own.removeLast();
        folders_ = own;
    }
    QSettings::setPath(QSettings::IniFormat, QSettings::UserScope, settings_.path());
    qputenv("BAANDER_KEY_STORAGE", "file");
    qputenv("BAANDER_BOX_CONFIG", QFile::encodeName(settings_.filePath(u"box.conf"_s)));
}

StartCheck::~StartCheck()
{
    for (const QString &folder : std::as_const(folders_)) QDir(folder).removeRecursively();
}

void StartCheck::watch(QQuickWindow *window)
{
    QTimer::singleShot(kLongestStart, this, [this] {
        finish(windowDrawn_ ? QString() : u"no frame of the first screen was drawn"_s, u"its browser did not load the engine in time"_s);
    });
    if (window == nullptr) {
        QMetaObject::invokeMethod(this, [this] { finish(u"the window was not made"_s, u"it needs the window"_s); }, Qt::QueuedConnection);
        return;
    }
    // The thread that draws sends the signal.
    connect(window, &QQuickWindow::frameSwapped, this, [this, window] {
        if (!windowDrawn_ && window->findChild<QObject *>(u"desktopAuthRoot"_s) != nullptr) {
            windowDrawn_ = true;
            openBooks(window);
        }
    }, Qt::QueuedConnection);
}

void StartCheck::openBooks(QQuickWindow *window)
{
    const auto module = desktop::bookViewModule();
    if (!module) return finish({}, module.error());
    bookHost_ = std::make_unique<BookHost>([this](const QString &problem) { finish({}, problem); });
    QQuickItem *const view = (*module)->createView(qmlEngine(window), bookHost_.get());
    if (view == nullptr) return finish({}, u"its view was not made"_s);
    // It goes with the window, before its host.
    view->setParent(window->contentItem());
    view->setParentItem(window->contentItem());
    view->setSize(window->size());
}

void StartCheck::finish(const QString &windowProblem, const QString &bookProblem)
{
    if (std::exchange(finished_, true)) return;
    const QList<Part> parts{
        {u"window"_s, windowProblem},
        {u"fonts"_s, QFontDatabase::hasFamily(u"Geist"_s) ? QString() : u"those of the app were not loaded"_s},
        {u"libmpv"_s, playback::mpvDecoderCodecs().isEmpty() ? u"it is missing or does not start"_s : QString()},
        {u"books"_s, bookProblem},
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
