#pragma once

#include "core/catalog_model.h"

#include <QVariantList>

namespace baander::core {

/**
 * The Music home's four rows from the member's own history and library: recently played, recently added,
 * albums not played in a while and favourites. Rows with no items are left out of rows().
 */
class CatalogHomeModel : public CatalogModel
{
    Q_OBJECT
    Q_PROPERTY(QVariantList rows READ rows NOTIFY rowsChanged)

public:
    explicit CatalogHomeModel(QObject *parent = nullptr);
    explicit CatalogHomeModel(ApiClient *api, QObject *parent = nullptr);

    /** The rows of another member are not to be taken for theirs. */
    void setApiClient(ApiClient *api);

    QVariantList rows() const { return rows_; }

    Q_INVOKABLE void reload();

signals:
    void rowsChanged();

private:
    QVariantList rows_;
};

} // namespace baander::core
