#include "desktop/row_selection.h"

#include <QQmlEngine>

#include <algorithm>
#include <utility>

namespace baander::desktop {

void RowSelection::setItems(const QJSValue &items)
{
    if (items_.strictlyEquals(items)) return;
    items_ = items;
    readKeys();
}

void RowSelection::setKeyField(const QString &field)
{
    if (keyField_ == field) return;
    keyField_ = field;
    readKeys();
}

void RowSelection::readKeys()
{
    keys_.clear();
    places_.clear();
    const quint32 length = items_.isObject() ? items_.property(QStringLiteral("length")).toUInt() : 0;
    keys_.reserve(length);
    for (quint32 i = 0; i < length; ++i) {
        keys_.append(items_.property(i).property(keyField_).toString());
        places_.tryEmplace(keys_.last(), static_cast<int>(i));
    }
    if (!places_.contains(anchor_)) anchor_.clear();
    emit itemsChanged();
    QSet<QString> left = selected_;
    left.removeIf([this](const QString &key) { return !places_.contains(key); });
    show(std::move(left));
}

QJSValue RowSelection::chosen() const
{
    QJSEngine *engine = qjsEngine(this);
    if (engine == nullptr) return {};
    QList<int> places;
    for (const QString &key : selected_) places.append(places_.value(key));
    std::ranges::sort(places);
    QJSValue list = engine->newArray(places.size());
    for (int i = 0; i < places.size(); ++i) list.setProperty(i, items_.property(places[i]));
    return list;
}

void RowSelection::select(const QString &key)
{
    if (!places_.contains(key)) return;
    anchor_ = key;
    show({key});
}

void RowSelection::toggle(const QString &key)
{
    if (!places_.contains(key)) return;
    anchor_ = key;
    QSet<QString> next = selected_;
    if (!next.remove(key)) next.insert(key);
    show(std::move(next));
}

void RowSelection::extendTo(const QString &key, bool adding)
{
    if (!places_.contains(key)) return;
    if (anchor_.isEmpty()) anchor_ = key;
    const auto [first, last] = std::minmax({places_.value(anchor_), places_.value(key)});
    QSet<QString> next = adding ? selected_ : QSet<QString>();
    for (int i = first; i <= last; ++i) next.insert(keys_[i]);
    show(std::move(next));
}

int RowSelection::extendBy(int step, const QString &from)
{
    if (!places_.contains(from)) return -1;
    if (!holds(from) || anchor_.isEmpty()) anchor_ = from;
    const int row = std::clamp(places_.value(from) + step, 0, static_cast<int>(keys_.size()) - 1);
    extendTo(keys_[row]);
    return row;
}

void RowSelection::selectAll()
{
    if (keys_.isEmpty()) return;
    anchor_ = keys_.first();
    show(QSet<QString>(keys_.begin(), keys_.end()));
}

void RowSelection::clear()
{
    anchor_.clear();
    show({});
}

void RowSelection::show(QSet<QString> selected)
{
    if (selected_ == selected) return;
    selected_ = std::move(selected);
    ++revision_;
    emit changed();
}

} // namespace baander::desktop
