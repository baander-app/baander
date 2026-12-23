#pragma once

#include "core/catalog_model.h"

#include <QVariantList>

namespace baander::core {

/**
 * Search over the member's catalog. groups() has a row for each kind of item with something found, and
 * results() all of it in one list.
 */
class CatalogSearchModel : public CatalogModel
{
    Q_OBJECT
    Q_PROPERTY(QString query READ query NOTIFY queryChanged)
    Q_PROPERTY(QVariantList groups READ groups NOTIFY resultsChanged)
    Q_PROPERTY(QVariantList results READ results NOTIFY resultsChanged)

public:
    explicit CatalogSearchModel(QObject *parent = nullptr);
    explicit CatalogSearchModel(ApiClient *api, QObject *parent = nullptr);

    QString query() const { return query_; }
    QVariantList groups() const { return groups_; }
    QVariantList results() const { return results_; }

    Q_INVOKABLE void search(const QString &query);
    Q_INVOKABLE void clear();
    Q_INVOKABLE void retry();

signals:
    void queryChanged();
    void resultsChanged();

private:
    void setQuery(const QString &query);
    void show(const QVariantList &groups);

    QString query_;
    QVariantList groups_;
    QVariantList results_;
};

} // namespace baander::core
