#include "desktop/row_model.h"

#include <QQmlEngine>
#include <QSet>

#include <algorithm>
#include <utility>

namespace baander::desktop {

namespace {

/** Numbers the items that share a name. */
class Keys
{
public:
    QString of(const QString &name) { return name + QLatin1Char('#') + QString::number(++seen_[name]); }

private:
    QHash<QString, int> seen_;
};

quint32 lengthOf(const QJSValue &list)
{
    return list.isObject() ? list.property(QStringLiteral("length")).toUInt() : 0;
}

} // namespace

RowModel::RowModel(QObject *parent) : QAbstractListModel(parent) {}

void RowModel::componentComplete()
{
    complete_ = true;
    sync();
}

void RowModel::setItems(const QJSValue &items)
{
    if (items_.strictlyEquals(items)) return;
    items_ = items;
    if (complete_) sync();
    emit itemsChanged();
}

void RowModel::setKeyField(const QString &field)
{
    if (keyField_ == field) return;
    keyField_ = field;
    // The names of the rows are those of the other field.
    for (Row &row : rows_) row.item = {};
    if (complete_) sync();
    emit keyFieldChanged();
}

int RowModel::rowCount(const QModelIndex &parent) const
{
    return parent.isValid() ? 0 : count();
}

QHash<int, QByteArray> RowModel::roleNames() const
{
    return {{JsonRole, "json"}, {KeyRole, "key"}};
}

QVariant RowModel::data(const QModelIndex &index, int role) const
{
    if (!checkIndex(index, CheckIndexOption::IndexIsValid)) return {};
    Row &row = rows_[index.row()];
    if (role == KeyRole) return row.key;
    if (role != JsonRole) return {};
    if (row.json.isNull()) row.json = textOf(row);
    return row.json;
}

QStringList RowModel::keysOf(const QJSValue &items) const
{
    QStringList result;
    Keys keys;
    const quint32 length = lengthOf(items);
    result.reserve(length);
    for (quint32 i = 0; i < length; ++i) result.append(keys.of(items.property(i).property(keyField_).toString()));
    return result;
}

void RowModel::show(const QJSValue &rows)
{
    QList<Row> next;
    const quint32 length = lengthOf(rows);
    next.reserve(length);
    for (quint32 i = 0; i < length; ++i) {
        const QJSValue row = rows.property(i);
        next.append({.key = row.property(QStringLiteral("key")).toString(), .json = row.property(QStringLiteral("json")).toString()});
    }
    replace(std::move(next));
}

QVariantMap RowModel::get(int row) const
{
    const QModelIndex at = index(row);
    return at.isValid() ? QVariantMap{{QStringLiteral("key"), data(at, KeyRole)}, {QStringLiteral("json"), data(at, JsonRole)}} : QVariantMap();
}

QString RowModel::textOf(const Row &row) const
{
    if (stringify_.isUndefined()) {
        QJSEngine *engine = qjsEngine(this);
        if (engine == nullptr) return QStringLiteral("null");
        stringify_ = engine->globalObject().property(QStringLiteral("JSON")).property(QStringLiteral("stringify"));
    }
    return stringify_.call({row.item}).toString();
}

void RowModel::sync()
{
    if (replacing_) {
        syncAgain_ = true;
        return;
    }
    QList<Row> next;
    Keys keys;
    const quint32 length = lengthOf(items_);
    next.reserve(length);
    for (quint32 i = 0; i < length; ++i) {
        const QJSValue item = items_.property(i);
        const bool known = i < rows_.size() && rows_[i].item.isObject() && rows_[i].item.strictlyEquals(item);
        const QString name = known ? rows_[i].name : item.property(keyField_).toString();
        next.append({.name = name, .key = keys.of(name), .item = item});
    }
    replacing_ = true;
    replace(std::move(next));
    replacing_ = false;
    if (std::exchange(syncAgain_, false)) sync();
}

void RowModel::replace(QList<Row> next)
{
    const int before = count();
    const int shorter = static_cast<int>(std::min(rows_.size(), next.size()));
    int front = 0;
    while (front < shorter && rows_[front].key == next[front].key) ++front;
    int back = 0;
    while (back < shorter - front && rows_[rows_.size() - 1 - back].key == next[next.size() - 1 - back].key) ++back;
    const auto end = [&] { return count() - back; };

    QSet<QString> wanted;
    for (int i = front; i < next.size() - back; ++i) wanted.insert(next[i].key);
    QSet<QString> held;
    for (int last = end() - 1; last >= front; --last) {
        if (wanted.contains(rows_[last].key)) {
            held.insert(rows_[last].key);
            continue;
        }
        int first = last;
        while (first > front && !wanted.contains(rows_[first - 1].key)) --first;
        beginRemoveRows({}, first, last);
        rows_.remove(first, last - first + 1);
        endRemoveRows();
        last = first;
    }

    for (int i = front; i < next.size() - back; ++i) {
        if (held.contains(next[i].key)) {
            int from = i;
            while (rows_[from].key != next[i].key) ++from;
            if (from == i) continue;
            beginMoveRows({}, from, from, {}, i);
            rows_.move(from, i);
            endMoveRows();
            continue;
        }
        int last = i;
        while (last + 1 < next.size() - back && !held.contains(next[last + 1].key)) ++last;
        beginInsertRows({}, i, last);
        rows_.insert(i, last - i + 1, Row());
        std::copy(next.begin() + i, next.begin() + last + 1, rows_.begin() + i);
        endInsertRows();
        i = last;
    }

    for (int i = 0; i < next.size(); ++i) update(i, std::move(next[i]));
    if (count() != before) emit countChanged();
}

void RowModel::update(int row, Row next)
{
    Row &shown = rows_[row];
    if (next.item.isObject() && shown.item.strictlyEquals(next.item)) return;
    // Without a text no delegate has the item.
    if (!shown.json.isNull() && next.json.isNull()) next.json = textOf(next);
    const bool changed = !shown.json.isNull() && shown.json != next.json;
    shown = std::move(next);
    if (changed) emit dataChanged(index(row), index(row), {JsonRole});
}

} // namespace baander::desktop
