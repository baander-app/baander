#pragma once

#include <QAccessible>
#include <QMetaEnum>
#include <QObject>
#include <QQuickItem>
#include <QVariantMap>

#include <utility>

namespace baander::desktop::test {

/** What a screen reader gets from an item, and what the app has asked it to say. */
class ScreenReader : public QObject
{
    Q_OBJECT

public:
    explicit ScreenReader(QObject *parent = nullptr)
        : QObject(parent)
    {
        spoken_.clear();
        QAccessible::setActive(true);
        QAccessible::installUpdateHandler([](QAccessibleEvent *event) {
            if (event->type() == QAccessible::Announcement)
                spoken_ += static_cast<QAccessibleAnnouncementEvent *>(event)->message();
        });
    }
    ~ScreenReader() override { QAccessible::installUpdateHandler(nullptr); }

    /** Its `role`, `name`, `description`, `value` or entered text, and the names of the states that are on. A role "NoRole" means that nothing is exposed. */
    Q_INVOKABLE static QVariantMap read(QQuickItem *item)
    {
        QAccessibleInterface *interface = QAccessible::queryAccessibleInterface(item);
        if (!interface) return {{"role", "NoRole"}, {"name", ""}, {"description", ""}, {"value", ""}, {"states", QStringList()}};
        const QAccessible::State state = interface->state();
        QStringList states;
        if (state.focusable) states += "focusable";
        if (state.checkable) states += "checkable";
        if (state.checked) states += "checked";
        if (state.selectable) states += "selectable";
        if (state.selected) states += "selected";
        if (state.expandable) states += "expandable";
        if (state.expanded) states += "expanded";
        if (state.passwordEdit) states += "password";
        if (state.disabled) states += "disabled";
        return {
            {"role", QMetaEnum::fromType<QAccessible::Role>().valueToKey(interface->role())},
            {"name", interface->text(QAccessible::Name)},
            {"description", interface->text(QAccessible::Description)},
            {"value", interface->textInterface() ? interface->textInterface()->text(0, interface->textInterface()->characterCount())
                                                 : interface->text(QAccessible::Value)},
            {"states", states},
        };
    }

    /** The names of what a reader finds inside it. */
    Q_INVOKABLE static QStringList children(QQuickItem *item)
    {
        QAccessibleInterface *interface = QAccessible::queryAccessibleInterface(item);
        QStringList names;
        for (int i = 0; interface && i < interface->childCount(); ++i) names += interface->child(i)->text(QAccessible::Name);
        return names;
    }

    /** Runs an action such as "Press" the way a reader does. */
    Q_INVOKABLE static bool act(QQuickItem *item, const QString &action)
    {
        QAccessibleInterface *interface = QAccessible::queryAccessibleInterface(item);
        QAccessibleActionInterface *actions = interface ? interface->actionInterface() : nullptr;
        if (!actions || !actions->actionNames().contains(action)) return false;
        actions->doAction(action);
        return true;
    }

    /** The announcements since the last call. */
    Q_INVOKABLE static QStringList spoken() { return std::exchange(spoken_, {}); }

private:
    static inline QStringList spoken_;
};

} // namespace baander::desktop::test
