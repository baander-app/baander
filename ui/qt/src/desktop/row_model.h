#pragma once

#include <QAbstractListModel>
#include <QHash>
#include <QJSValue>
#include <QList>
#include <QQmlParserStatus>
#include <QStringList>
#include <QVariantMap>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::desktop {

/**
 * Model of a `Repeater` or a list view over a server list. A new list keeps the delegate of every item it still holds,
 * with its focus, open menu and artwork, and changes only the delegates whose item changed. A delegate takes its item
 * from the `json` role: `JSON.parse(model.json)`. An item becomes text when a delegate first asks for it, so a long list
 * costs what is shown of it.
 */
class RowModel : public QAbstractListModel, public QQmlParserStatus
{
    Q_OBJECT
    Q_INTERFACES(QQmlParserStatus)
    QML_NAMED_ELEMENT(DesktopRowModel)
    /** A list of objects. One that is changed in place is not looked at again. */
    Q_PROPERTY(QJSValue items READ items WRITE setItems NOTIFY itemsChanged)
    /** The field that names an item; items that share a name are told apart by their order. */
    Q_PROPERTY(QString keyField READ keyField WRITE setKeyField NOTIFY keyFieldChanged)
    Q_PROPERTY(int count READ count NOTIFY countChanged)

public:
    explicit RowModel(QObject *parent = nullptr);

    QJSValue items() const { return items_; }
    void setItems(const QJSValue &items);
    QString keyField() const { return keyField_; }
    void setKeyField(const QString &field);
    int count() const { return static_cast<int>(rows_.size()); }

    int rowCount(const QModelIndex &parent = {}) const override;
    QVariant data(const QModelIndex &index, int role) const override;
    QHash<int, QByteArray> roleNames() const override;

    /** What names each of `items` among the rows. */
    Q_INVOKABLE QStringList keysOf(const QJSValue &items) const;
    /** Shows `rows`, each with a `key` from `keysOf` and its item as `json`, for a view that picks them from a longer list. */
    Q_INVOKABLE void show(const QJSValue &rows);
    /** The `key` and the `json` of a row. */
    Q_INVOKABLE QVariantMap get(int row) const;

    void classBegin() override {}
    void componentComplete() override;

signals:
    void itemsChanged();
    void keyFieldChanged();
    void countChanged();

private:
    enum Role { JsonRole = Qt::UserRole + 1, KeyRole };

    struct Row
    {
        /** What `keyField` has, which other rows can have too. */
        QString name;
        QString key;
        /** Undefined for a row whose text was given. */
        QJSValue item;
        /** The text that a delegate has; null until one has asked. */
        QString json;
    };

    void sync();
    void replace(QList<Row> next);
    void update(int row, Row next);
    QString textOf(const Row &row) const;

    QJSValue items_;
    QString keyField_ = QStringLiteral("publicId");
    mutable QList<Row> rows_;
    mutable QJSValue stringify_;
    bool complete_ = false;
    /** Rows are changing, and a delegate that hears of it may set other items. */
    bool replacing_ = false;
    bool syncAgain_ = false;
};

} // namespace baander::desktop
