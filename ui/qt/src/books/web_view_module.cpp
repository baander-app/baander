#include "books/web_view_module.h"

#include "books/file_stream.h"

#include <QAccessible>
#include <QBuffer>
#include <QDebug>
#include <QFile>
#include <QMultiMap>
#include <QQmlComponent>
#include <QQmlEngine>
#include <QQuickItem>
#include <QUrl>
#include <QVariantMap>
#include <QWebEngineUrlRequestInterceptor>
#include <QWebEngineUrlRequestJob>
#include <QWebEngineUrlScheme>
#include <QWebEngineUrlSchemeHandler>

#include <utility>

using namespace Qt::StringLiterals;

namespace baander::books {

namespace {

constexpr auto kScheme = "baander-book";
/**
 * RequestWall sees requests alone. A `preconnect` in a book opens a connection without one, and so does WebRTC. The first
 * switch refuses every host, also one that is an address already, and the second keeps WebRTC from sending UDP.
 */
constexpr auto kNoConnections = R"(--host-resolver-rules="MAP * ~NOTFOUND" --force-webrtc-ip-handling-policy=disable_non_proxied_udp)";
const QString kPages = u"/book/"_s;
const QString kFontFolder = u"/fonts/"_s;

/**
 * Adds switches for Chromium, which reads this variable once, when the first profile is made. The programs that the app starts
 * later do not get them.
 */
class ChromiumSwitches
{
public:
    explicit ChromiumSwitches(const char *added) : wasSet_(qEnvironmentVariableIsSet(kName)), before_(qgetenv(kName))
    {
        qputenv(kName, before_.isEmpty() ? QByteArray(added) : before_ + ' ' + added);
    }
    ~ChromiumSwitches()
    {
        if (wasSet_) qputenv(kName, before_);
        else qunsetenv(kName);
    }
    ChromiumSwitches(const ChromiumSwitches &) = delete;
    ChromiumSwitches &operator=(const ChromiumSwitches &) = delete;

private:
    static constexpr auto kName = "QTWEBENGINE_CHROMIUM_FLAGS";

    bool wasSet_;
    QByteArray before_;
};

/** Answers one request of the browser view, for as long as that waits for it. */
class JobReceiver final : public FileReceiver
{
public:
    explicit JobReceiver(QWebEngineUrlRequestJob *job) : job_(job) {}

    void begin(const QByteArray &type, const Headers &headers) override
    {
        if (!job_) return;
        QMultiMap<QByteArray, QByteArray> additional;
        for (const auto &[name, value] : headers) additional.insert(name, value);
        job_->setAdditionalResponseHeaders(additional);
        stream_ = new FileStream(job_);
        job_->reply(type, stream_);
    }
    void write(const QByteArray &bytes) override
    {
        if (stream_) stream_->add(bytes);
    }
    void finish() override
    {
        if (stream_) stream_->finish();
    }
    void fail() override
    {
        if (job_) job_->fail(stream_ ? QWebEngineUrlRequestJob::RequestFailed : QWebEngineUrlRequestJob::UrlNotFound);
    }

private:
    QPointer<QWebEngineUrlRequestJob> job_;
    QPointer<FileStream> stream_;
};

} // namespace

/** Answers with the page of the engine and with the files of the open book, and with nothing else. */
class BookScheme final : public QWebEngineUrlSchemeHandler
{
public:
    /** The host of the view that was made last. */
    void setHost(ViewHost *host, QObject *view)
    {
        host_ = host;
        view_ = view;
    }

    void requestStarted(QWebEngineUrlRequestJob *job) override
    {
        const QString path = job->requestUrl().path();
        if (job->requestMethod() != "GET" || job->requestUrl().host() != "view"_L1) return job->fail(QWebEngineUrlRequestJob::RequestDenied);
        if (path == "/host.html"_L1) return reply(job, u":/baander/books/host.html"_s, "text/html");
        if (path == "/host.js"_L1) return reply(job, u":/baander/books/host.js"_s, "text/javascript");
        if (path.startsWith(kFontFolder)) return reply(job, QLatin1String(kFonts) + path.sliced(kFontFolder.size()), "font/woff2");
        if (!view_) return job->fail(QWebEngineUrlRequestJob::UrlNotFound);
        if (path == "/fonts.css"_L1) return replyWithRules(job);
        if (!path.startsWith(kPages)) return job->fail(QWebEngineUrlRequestJob::UrlNotFound);
        const auto giveUp = host_->fetch(path.sliced(kPages.size()), std::make_shared<JobReceiver>(job));
        // A page that was turned past needs its pictures no more.
        connect(job, &QObject::destroyed, this, giveUp);
    }

private:
    static void reply(QWebEngineUrlRequestJob *job, const QString &resource, const QByteArray &type)
    {
        auto *file = new QFile(resource, job);
        if (file->open(QIODevice::ReadOnly)) job->reply(type, file);
        else job->fail(QWebEngineUrlRequestJob::UrlNotFound);
    }

    void replyWithRules(QWebEngineUrlRequestJob *job) const
    {
        auto *rules = new QBuffer(job);
        rules->setData(host_->fontRules());
        rules->open(QIODevice::ReadOnly);
        job->reply("text/css", rules);
    }

    ViewHost *host_ = nullptr;
    QPointer<QObject> view_;
};

/** Refuses every address but those that BookScheme answers. */
class RequestWall final : public QWebEngineUrlRequestInterceptor
{
public:
    void interceptRequest(QWebEngineUrlRequestInfo &info) override
    {
        if (info.requestUrl().scheme() == QLatin1String(kScheme)) return;
        qWarning() << "A book asked for" << info.requestUrl().toDisplayString() << "and was refused.";
        info.block(true);
    }
};

void Bridge::loaded()
{
    // The engine notices a screen reader that starts after it, and this module is loaded long after most of them.
    if (QAccessible::isActive()) QAccessible::setActive(true);
}

WebViewModule::WebViewModule() : scheme_(std::make_unique<BookScheme>()), wall_(std::make_unique<RequestWall>())
{
    QWebEngineUrlScheme scheme(kScheme);
    scheme.setSyntax(QWebEngineUrlScheme::Syntax::Host);
    // Without the second flag the pages get none of their fonts.
    scheme.setFlags(QWebEngineUrlScheme::SecureScheme | QWebEngineUrlScheme::CorsEnabled);
    QWebEngineUrlScheme::registerScheme(scheme);
}

WebViewModule::~WebViewModule() = default;

QQuickWebEngineProfile *WebViewModule::profileFor(QQmlEngine *engine)
{
    if (!profile_) {
        const ChromiumSwitches noConnections(kNoConnections);
        QQmlComponent component(engine);
        component.setData("import QtWebEngine\nWebEngineProfilePrototype {}", QUrl());
        std::unique_ptr<QObject> prototype(component.create());
        QQuickWebEngineProfile *made = nullptr;
        // Without a name for its storage a profile keeps nothing.
        if (prototype) QMetaObject::invokeMethod(prototype.get(), "instance", Q_RETURN_ARG(QQuickWebEngineProfile *, made));
        if (made == nullptr || !made->isOffTheRecord()) {
            qWarning().noquote() << "The profile of the browser view could not be made:" << component.errorString();
            return nullptr;
        }
        // The profile belongs to its prototype and goes with it.
        QQmlEngine::setObjectOwnership(prototype.get(), QQmlEngine::CppOwnership);
        prototype.release()->setParent(engine);
        made->installUrlSchemeHandler(kScheme, scheme_.get());
        made->setUrlRequestInterceptor(wall_.get());
        profile_ = made;
    }
    return profile_;
}

QQuickItem *WebViewModule::createView(QQmlEngine *engine, ViewHost *host)
{
    QQuickWebEngineProfile *const profile = profileFor(engine);
    if (profile == nullptr) return nullptr;
    QQmlComponent component(engine, QUrl(u"qrc:/baander/books/BookWebView.qml"_s));
    auto bridge = std::make_unique<Bridge>(host);
    auto *view = qobject_cast<QQuickItem *>(component.createWithInitialProperties(
        {{u"bridge"_s, QVariant::fromValue<QObject *>(bridge.get())}, {u"profile"_s, QVariant::fromValue(profile)}}));
    if (view == nullptr) {
        qWarning().noquote() << "The browser view could not be made:" << component.errorString();
        return nullptr;
    }
    bridge.release()->setParent(view);
    QQmlEngine::setObjectOwnership(view, QQmlEngine::CppOwnership);
    scheme_->setHost(host, view);
    return view;
}

} // namespace baander::books
