#pragma once

#include <QHash>
#include <QJSValue>
#include <QObject>
#include <QSet>
#include <QString>
#include <QStringList>
#include <QtQmlIntegration/qqmlintegration.h>

namespace baander::desktop {

/**
 * Which rows of a list are selected, as a file manager has it: `select` takes one row and lets go of the others, `toggle`
 * adds a row or takes it out, and `extendTo` selects everything between the row chosen before and another. A row goes by
 * the key of its item, so that a list that is read again keeps its selection, without the rows that have gone.
 */
class RowSelection : public QObject
{
    Q_OBJECT
    QML_NAMED_ELEMENT(DesktopRowSelection)
    /** All rows, in their order. */
    Q_PROPERTY(QJSValue items READ items WRITE setItems NOTIFY itemsChanged)
    /** The field that names an item. */
    Q_PROPERTY(QString keyField MEMBER keyField_ WRITE setKeyField NOTIFY itemsChanged)
    Q_PROPERTY(int count READ count NOTIFY changed)
    /** The selected items, in the order of the list. */
    Q_PROPERTY(QJSValue chosen READ chosen NOTIFY changed)
    /** Counts the changes. A binding on `holds` reads it, to hear of them. */
    Q_PROPERTY(int revision READ revision NOTIFY changed)

public:
    using QObject::QObject;

    QJSValue items() const { return items_; }
    void setItems(const QJSValue &items);
    void setKeyField(const QString &field);
    int count() const { return static_cast<int>(selected_.size()); }
    QJSValue chosen() const;
    int revision() const { return revision_; }

    Q_INVOKABLE bool holds(const QString &key) const { return selected_.contains(key); }
    Q_INVOKABLE void select(const QString &key);
    Q_INVOKABLE void toggle(const QString &key);
    /** With `adding` what was selected before stays. */
    Q_INVOKABLE void extendTo(const QString &key, bool adding = false);
    /** Selects from where the selection began to the row `step` rows behind `from`, which has the focus. The row that it reaches. */
    Q_INVOKABLE int extendBy(int step, const QString &from);
    Q_INVOKABLE void selectAll();
    Q_INVOKABLE void clear();

signals:
    void itemsChanged();
    void changed();

private:
    void readKeys();
    void show(QSet<QString> selected);

    QJSValue items_;
    QString keyField_ = QStringLiteral("publicId");
    QStringList keys_;
    QHash<QString, int> places_;
    QSet<QString> selected_;
    /** Where a selection of several rows begins. */
    QString anchor_;
    int revision_ = 0;
};

} // namespace baander::desktop
