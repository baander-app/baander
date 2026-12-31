#pragma once

#include "books/book_view_module.h"

#include <QObject>
#include <QPointer>
#include <QtWebEngineQuick/QQuickWebEngineProfile>

#include <memory>

namespace baander::books {

class BookScheme;
class RequestWall;

/** Carries the messages between the page of the engine and the app. */
class Bridge : public QObject
{
    Q_OBJECT

public:
    explicit Bridge(ViewHost *host, QObject *parent = nullptr) : QObject(parent), host_(host) {}

    /** An event of the engine. */
    Q_INVOKABLE void tell(const QString &event) { host_->hear(event); }

    // For the view itself; the page has no use for them.
    Q_INVOKABLE void giveKeysBack() { host_->takeKeys(); }
    Q_INVOKABLE void giveUp() { host_->giveUp(); }
    /** The page is there. */
    Q_INVOKABLE void loaded();

signals:
    /** A command for the engine. */
    void command(const QString &command);

private:
    ViewHost *host_;
};

/** Shows books with Qt WebEngine. */
class WebViewModule final : public QObject, public ViewModule
{
    Q_OBJECT
    Q_PLUGIN_METADATA(IID "app.baander.BookView/1" FILE "book_view_module.json")
    Q_INTERFACES(baander::books::ViewModule)

public:
    WebViewModule();
    ~WebViewModule() override;

    QQuickItem *createView(QQmlEngine *engine, ViewHost *host) override;

private:
    /** One for all books, which keeps nothing on the disk. It goes with the QML engine, before the application does. */
    QQuickWebEngineProfile *profileFor(QQmlEngine *engine);

    std::unique_ptr<BookScheme> scheme_;
    std::unique_ptr<RequestWall> wall_;
    QPointer<QQuickWebEngineProfile> profile_;
};

} // namespace baander::books
