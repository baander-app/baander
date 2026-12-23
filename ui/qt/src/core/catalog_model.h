#pragma once

#include "baander/client/library/catalog.h"
#include "core/api_client.h"

#include <QObject>
#include <QString>

#include <functional>

namespace baander::core {

/** What the pages of the catalog share: the state that their ListState draws, and one read at a time. */
class CatalogModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString state READ state NOTIFY stateChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)

public:
    void setApiClient(ApiClient *api);
    ApiClient *apiClient() const { return api_; }

    QString state() const { return state_; }
    QString errorMessage() const { return errorMessage_; }

signals:
    void stateChanged();
    void errorMessageChanged();

protected:
    using Read = std::function<void(client::Catalog &catalog, client::Catalog::Done done)>;

    CatalogModel(ApiClient *api, QObject *parent, QString state = QStringLiteral("loading"));

    /** Shows the loading state and reads. The answer of a read that another one follows is dropped. */
    void read(const Read &read, client::Catalog::Done done);
    void drop() { ++generation_; }
    void settle(const QString &state, const QString &errorMessage = {});
    void settle(const client::Failure &failure);

private:
    ApiClient *api_ = nullptr;
    QString state_;
    QString errorMessage_;
    quint64 generation_ = 0;
};

} // namespace baander::core
