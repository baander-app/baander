#include "desktop/book_view.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_http.h"
#include "desktop/book_view_loader.h"
#include "typography/fonts.h"

#include <QDebug>
#include <QQmlContext>
#include <QQmlEngine>

#include <optional>
#include <utility>

using namespace Qt::StringLiterals;

namespace baander::desktop {

namespace {

/** Passes a file on to the browser view as it arrives from the server. */
class ArrivingFile final : public core::QtHttpSink
{
public:
    ArrivingFile(std::shared_ptr<books::FileReceiver> receiver, QByteArray type, books::FileReceiver::Headers headers)
        : receiver_(std::move(receiver)), type_(std::move(type)), headers_(std::move(headers)) {}

    void write(const QByteArray &bytes) override
    {
        begin();
        receiver_->write(bytes);
    }
    void end(bool isWhole)
    {
        if (!isWhole) return receiver_->fail();
        begin();
        receiver_->finish();
    }

private:
    void begin()
    {
        if (!std::exchange(begun_, true)) receiver_->begin(type_, headers_);
    }

    std::shared_ptr<books::FileReceiver> receiver_;
    QByteArray type_;
    books::FileReceiver::Headers headers_;
    bool begun_ = false;
};

/** What an operation answers within the call. */
std::optional<client::Json> answerOf(const client::Registry &names, std::string_view name, client::Json parameters)
{
    std::optional<client::Json> value;
    [[maybe_unused]] const client::Connection call = names.call(name, {.parameters = std::move(parameters)}, [&value](const client::NamedOutcome &outcome) {
        if (outcome) value = outcome->value;
    });
    return value;
}

} // namespace

BookView::BookView(QQuickItem *parent) : QQuickItem(parent) {}

BookView::~BookView()
{
    // The view still speaks to its host while it goes.
    delete std::exchange(view_, nullptr);
}

QString BookView::address() { return QLatin1String(books::kFilesAddress); }

QString BookView::simpleFont() { return typography::bundledTextFamilies(); }

QVariantMap BookView::typefaces() { return typography::readingTypefaces(); }

void BookView::setClient(QObject *client)
{
    if (client_ == client) return;
    client_ = client;
    emit clientChanged();
}

void BookView::setPageColor(const QColor &color)
{
    if (pageColor_ == color) return;
    pageColor_ = color;
    if (view_ != nullptr) view_->setProperty("backgroundColor", color);
    emit pageColorChanged();
}

void BookView::setProblem(const QString &problem)
{
    if (problem_ == problem) return;
    problem_ = problem;
    emit problemChanged();
}

void BookView::componentComplete()
{
    QQuickItem::componentComplete();
    if (!client_) {
        const QQmlContext *context = qmlContext(this);
        if (context != nullptr) setClient(context->contextProperty(u"desktopClient"_s).value<QObject *>());
    }
    start();
}

void BookView::geometryChange(const QRectF &now, const QRectF &before)
{
    QQuickItem::geometryChange(now, before);
    if (view_ != nullptr) view_->setSize(now.size());
}

void BookView::start()
{
    if (view_ != nullptr) return;
    const auto module = bookViewModule();
    if (!module) return setProblem(module.error());
    view_ = (*module)->createView(qmlEngine(this), this);
    if (view_ == nullptr) return setProblem(u"The view for books could not be started."_s);
    view_->setProperty("backgroundColor", pageColor_);
    view_->setParent(this);
    view_->setParentItem(this);
    view_->setSize(size());
    setProblem({});
}

const client::Registry *BookView::names() const
{
    const auto *names = qobject_cast<ClientNames *>(client_);
    return names == nullptr ? nullptr : &names->registry();
}

void BookView::hear(const QString &event)
{
    const auto parsed = client::Json::parse(core::toCore(event));
    if (!parsed) return;
    if ((*parsed)["type"].string() == "ready") ready_ = event;
    if (names() != nullptr) answerOf(*names(), "books.hear", client::Json::object({{"event", *parsed}}));
}

void BookView::announce()
{
    if (!ready_.isEmpty()) hear(QString(ready_));
}

void BookView::passCommands()
{
    if (view_ == nullptr || names() == nullptr) return;
    const auto commands = answerOf(*names(), "books.takeCommands", client::Json::object());
    if (!commands) return;
    for (const client::Json &command : commands->items()) {
        QMetaObject::invokeMethod(view_, "send", Q_ARG(QString, core::toQt(command.dump())));
    }
}

std::function<void()> BookView::fetch(const QString &path, std::shared_ptr<books::FileReceiver> receiver)
{
    const client::Json parameters = client::Json::object({{"path", core::toCore(path)}});
    const auto head = names() == nullptr ? std::nullopt : answerOf(*names(), "books.fileHead", parameters);
    if (!head) {
        receiver->fail();
        return [] {};
    }
    books::FileReceiver::Headers headers;
    for (const auto &[name, value] : (*head)["headers"].members()) headers.append({QByteArray::fromStdString(name), QByteArray::fromStdString(value.string())});
    const auto file = std::make_shared<ArrivingFile>(std::move(receiver), QByteArray::fromStdString((*head)["type"].string()), std::move(headers));
    const auto call = std::make_shared<client::Connection>();
    *call = names()->call("books.file", {.parameters = parameters, .sink = file}, [file](const client::NamedOutcome &outcome) {
        // Only an answer without a sink has its body here.
        if (outcome && !outcome->body.empty()) file->write(core::bytesToQt(outcome->body));
        file->end(outcome.has_value());
    });
    return [call] { call->disconnect(); };
}

QByteArray BookView::fontRules() const
{
    return typography::bundledFontRules("fonts/") + typography::readingFontRules("fonts/");
}

void BookView::giveUp()
{
    // It is still at work on this.
    if (view_ != nullptr) std::exchange(view_, nullptr)->deleteLater();
    ready_.clear();
    setProblem(u"The view for books has stopped several times. Try again, or open another book."_s);
}

} // namespace baander::desktop
