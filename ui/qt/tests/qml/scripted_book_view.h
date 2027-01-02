#pragma once

#include "books/book_view_module.h"
#include "desktop/book_view_loader.h"

#include <QColor>
#include <QJsonDocument>
#include <QJsonObject>
#include <QQuickItem>
#include <QVariantList>
#include <QVariantMap>

#include <memory>
#include <utility>

namespace baander::desktop::test {

/** Stands in for the browser view of a book: a QML test reads the `commands` that it got and `tell`s events of the engine. */
class ScriptedPages : public QQuickItem
{
    Q_OBJECT
    Q_PROPERTY(QVariantList commands MEMBER commands_ NOTIFY commandsChanged)
    Q_PROPERTY(QColor backgroundColor MEMBER backgroundColor_)

public:
    explicit ScriptedPages(books::ViewHost *host) : host_(host) {}

    Q_INVOKABLE void send(const QString &command)
    {
        commands_.append(QJsonDocument::fromJson(command.toUtf8()).toVariant());
        emit commandsChanged();
    }
    Q_INVOKABLE void tell(const QVariantMap &event)
    {
        host_->hear(QString::fromUtf8(QJsonDocument(QJsonObject::fromVariantMap(event)).toJson(QJsonDocument::Compact)));
    }
    /** As a press on the pages does. */
    Q_INVOKABLE void press()
    {
        forceActiveFocus();
        host_->takeKeys();
    }
    Q_INVOKABLE void end() { host_->giveUp(); }
    Q_INVOKABLE QString fontRules() const { return QString::fromUtf8(host_->fontRules()); }

signals:
    void commandsChanged();

private:
    books::ViewHost *host_;
    QVariantList commands_;
    QColor backgroundColor_;
};

/** Gives the pages of books to `BookView` in the place of Qt WebEngine while it is there. */
class ScriptedBookView : public QObject, private books::ViewModule
{
    Q_OBJECT
    /** Those that were made last, or null. */
    Q_PROPERTY(QQuickItem *pages READ pages NOTIFY pagesChanged)
    /** False for an installation without the module. */
    Q_PROPERTY(bool installed READ installed WRITE setInstalled NOTIFY installedChanged)

public:
    explicit ScriptedBookView(QObject *parent = nullptr) : QObject(parent) { setInstalled(true); }
    ~ScriptedBookView() override { setBookViewModule(std::nullopt); }

    QQuickItem *pages() const { return pages_; }
    bool installed() const { return installed_; }
    void setInstalled(bool installed)
    {
        if (std::exchange(installed_, installed) == installed) return;
        books::ViewModule *const module = installed ? this : nullptr;
        setBookViewModule(module);
        emit installedChanged();
    }

signals:
    void pagesChanged();
    void installedChanged();

private:
    QQuickItem *createView(QQmlEngine *, books::ViewHost *host) override
    {
        pages_ = new ScriptedPages(host);
        connect(pages_, &QObject::destroyed, this, [this, made = pages_] {
            if (pages_ == made) pages_ = nullptr;
        });
        emit pagesChanged();
        return pages_;
    }

    ScriptedPages *pages_ = nullptr;
    bool installed_ = false;
};

} // namespace baander::desktop::test
