#pragma once

#include <QByteArray>
#include <QList>
#include <QPair>
#include <QString>
#include <QtPlugin>

#include <functional>
#include <memory>

class QQmlEngine;
class QQuickItem;

namespace baander::books {

/** The address in the browser view below which the app answers with the files of books. */
inline constexpr auto kFilesAddress = "baander-book://view/book/";

/** The resources that hold the fonts of the app, which the view gives out below `baander-book://view/fonts/`. */
inline constexpr auto kFonts = ":/baander/fonts/";

/** Takes one file for the browser view, on the thread of the app. Nothing follows finish() or fail(). */
class FileReceiver
{
public:
    using Headers = QList<QPair<QByteArray, QByteArray>>;

    virtual ~FileReceiver() = default;
    /** Comes once, before the first bytes. */
    virtual void begin(const QByteArray &type, const Headers &headers) = 0;
    virtual void write(const QByteArray &bytes) = 0;
    virtual void finish() = 0;
    virtual void fail() = 0;
};

/** What the app does for a view of the module. */
class ViewHost
{
public:
    virtual ~ViewHost() = default;
    /** An event of the engine for books, as JSON. */
    virtual void hear(const QString &event) = 0;
    /** Gets the file whose path follows kFilesAddress. The function that it returns gives it up. */
    virtual std::function<void()> fetch(const QString &path, std::shared_ptr<FileReceiver> receiver) = 0;
    /** The rules of a style sheet that names the fonts of simple text. Their files are those in kFonts. */
    virtual QByteArray fontRules() const = 0;
    /** A press on the pages has given them the keys, which the app takes back. */
    virtual void takeKeys() = 0;
    /** The browser view has ended more often than it is worth starting it again. */
    virtual void giveUp() = 0;
};

/** The member of the metadata of the library that says which version of Bånder it belongs to. */
inline constexpr auto kVersion = "version";

/**
 * The browser view that shows books, as a library of its own that the app loads with the first book. The app does not link
 * Qt WebEngine: the TV mode is the same program and is installed without it.
 */
class ViewModule
{
public:
    virtual ~ViewModule() = default;
    /**
     * Makes the view, or null with a line in the log. It takes commands of the engine through its method `send(QString)`, and
     * the color behind the pages as its property `backgroundColor`. The host has to outlive it.
     */
    virtual QQuickItem *createView(QQmlEngine *engine, ViewHost *host) = 0;
};

} // namespace baander::books

Q_DECLARE_INTERFACE(baander::books::ViewModule, "app.baander.BookView/1")
