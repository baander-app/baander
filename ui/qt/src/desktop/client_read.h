#pragma once

#include "desktop/client_watch.h"

namespace baander::desktop {

/**
 * Data of the server by its name in the client core, one value or a list. It is read at once and again
 * whenever the server tells of a change. What is shown stays until the next answer, also when a read
 * fails.
 */
class ClientRead : public ClientWatch
{
    Q_OBJECT
    QML_ELEMENT
    /** The first answer of these parameters has not come yet. */
    Q_PROPERTY(bool loading READ isLoading NOTIFY loadingChanged)
    /** What the answer says besides its rows, or null. */
    Q_PROPERTY(QJSValue value READ data NOTIFY dataChanged)
    Q_PROPERTY(QJSValue rows READ rows NOTIFY rowsChanged)
    /** The first part of a numbered list. It moves by itself when the last row of the last part has gone. */
    Q_PROPERTY(int page READ page WRITE setPage NOTIFY pageChanged)
    Q_PROPERTY(int pages READ pages NOTIFY progressChanged)
    /** Rows of the whole list on the server. */
    Q_PROPERTY(int total READ total NOTIFY progressChanged)
    /** Nothing follows the shown rows. */
    Q_PROPERTY(bool complete READ isComplete NOTIFY progressChanged)
    Q_PROPERTY(bool loadingMore READ isLoadingMore NOTIFY progressChanged)
    Q_PROPERTY(QString moreError READ moreError NOTIFY progressChanged)
    /** Why there is nothing to show. */
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY failureChanged)
    /** The code of that failure, for a page that shows one of them in another way. */
    Q_PROPERTY(QString failureCode READ failureCode NOTIFY failureChanged)
    /** It is gone, or the account may not see it. */
    Q_PROPERTY(bool notFound READ isNotFound NOTIFY failureChanged)
    Q_PROPERTY(bool denied READ isDenied NOTIFY failureChanged)
    /** The server answered with a list without rows. */
    Q_PROPERTY(bool empty READ isEmpty NOTIFY emptyChanged)
    /** What refresh() asked for has not come yet. */
    Q_PROPERTY(bool refreshing READ isRefreshing NOTIFY progressChanged)
    /** The last read again failed. */
    Q_PROPERTY(bool outdated READ isOutdated NOTIFY progressChanged)
    Q_PROPERTY(QString refreshError READ refreshError NOTIFY progressChanged)
    /** The server has newer data, which only `held` keeps from being read. */
    Q_PROPERTY(bool newerHeld READ isNewerHeld NOTIFY progressChanged)

public:
    explicit ClientRead(QQuickItem *parent = nullptr);

    bool isLoading() const { return loading_; }
    QJSValue data() const;
    QJSValue rows() const;
    int page() const { return page_; }
    void setPage(int page);
    int pages() const { return static_cast<int>(shown_["pages"].integer(1)); }
    int total() const { return static_cast<int>(shown_["total"].integer()); }
    bool isComplete() const { return shown_["complete"].boolean(true); }
    bool isLoadingMore() const { return shown_["loadingMore"].boolean(); }
    QString moreError() const;
    QString errorMessage() const;
    QString failureCode() const;
    bool isNotFound() const { return failure_["status"].integer() == 404; }
    bool isDenied() const { return failure_["status"].integer() == 403; }
    bool isEmpty() const;
    bool isRefreshing() const { return shown_["refreshing"].boolean(); }
    bool isOutdated() const { return shown_["outdated"].boolean(); }
    QString refreshError() const;
    bool isNewerHeld() const { return shown_["newerHeld"].boolean(); }

    /** Reads the next part of the list too. */
    Q_INVOKABLE void more() { tell(client::WatchCommand::More); }

signals:
    void loadingChanged();
    void dataChanged();
    void rowsChanged();
    void pageChanged();
    void progressChanged();
    void failureChanged();
    void emptyChanged();
    /** There is another answer, and every binding on it is up to date. */
    void changed();

protected:
    client::Json coreParameters() const override;
    void opening(bool watches) override;
    void received() override;
    void failed(const client::Json &failure) override;

private:
    void setLoading(bool loading);
    void show(client::Json next);

    bool loading_ = false;
    int page_ = 1;
    /** The last answer, which stays while other parameters load. */
    client::Json shown_;
    client::Json failure_;
    mutable std::optional<QJSValue> data_;
    /** Follows `shown_`: rows that an answer leaves alone stay the same objects, which `DesktopRowModel` need not compare. */
    mutable std::optional<QJSValue> rows_;
};

} // namespace baander::desktop
