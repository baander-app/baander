#pragma once

#include "baander/client/app/registry.h"

#include <QObject>

namespace baander::desktop {

/** The client core's operations and states by name. The QML elements take one as their `client`. */
class ClientNames : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

    const client::Registry &registry() const { return registry_; }

signals:
    /** The API client behind the names is about to go. A subclass emits this first in its destructor. */
    void ending();

protected:
    client::Registry registry_;
};

} // namespace baander::desktop
