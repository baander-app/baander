#include "desktop/client_read.h"

#include "core/bridge/convert.h"
#include "desktop/client_script.h"

namespace baander::desktop {

ClientRead::ClientRead(QQuickItem *parent) : ClientWatch(parent) {}

QJSValue ClientRead::data() const
{
    if (!data_) data_ = scriptOf(this, shown_["value"]);
    return *data_;
}

QJSValue ClientRead::rows() const
{
    if (!rows_) rows_ = scriptOf(this, shown_["rows"].isArray() ? shown_["rows"] : client::Json::array());
    return *rows_;
}

void ClientRead::setPage(int page)
{
    if (page_ == page) return;
    page_ = page;
    emit pageChanged();
    reopen();
}

QString ClientRead::moreError() const
{
    return failureText(shown_["moreFailure"]);
}

QString ClientRead::refreshError() const
{
    return failureText(shown_["refreshFailure"]);
}

QString ClientRead::errorMessage() const
{
    return failureText(failure_);
}

QString ClientRead::failureCode() const
{
    return core::toQt(failure_["code"].string());
}

bool ClientRead::isEmpty() const
{
    return !loading_ && failure_.isNull() && shown_["rows"].isArray() && shown_["rows"].items().empty();
}

client::Json ClientRead::coreParameters() const
{
    client::Json parameters = ClientWatch::coreParameters();
    if (page_ != 1) parameters.set("page", page_);
    return parameters;
}

void ClientRead::opening(bool watches)
{
    if (watches) return setLoading(true);
    show({});
    setLoading(false);
}

void ClientRead::received()
{
    // While the first answer of a new watch is on its way, that of the one before stays.
    if (value()["loading"].boolean()) return setLoading(true);
    show(value());
    setLoading(false);
}

void ClientRead::failed(const client::Json &failure)
{
    show(client::Json::object({{"failure", failure}}));
    setLoading(false);
}

void ClientRead::setLoading(bool loading)
{
    if (loading && !failure_.isNull()) {
        failure_ = {};
        emit failureChanged();
    }
    if (loading_ == loading) return;
    const bool empty = isEmpty();
    loading_ = loading;
    emit loadingChanged();
    if (isEmpty() != empty) emit emptyChanged();
}

void ClientRead::show(client::Json next)
{
    const QPointer guard(this);
    const bool empty = isEmpty();
    const client::Json before = std::exchange(shown_, std::move(next));
    const client::Json failureBefore = std::exchange(failure_, shown_["failure"]);
    const bool otherData = !(before["value"] == shown_["value"]);
    const bool otherRows = !(before["rows"] == shown_["rows"]);
    if (otherData) data_.reset();
    if (otherRows) rows_.reset();
    const int page = static_cast<int>(shown_["page"].integer(page_));
    const bool otherPage = std::exchange(page_, page) != page;

    if (otherData) emit dataChanged();
    if (guard && otherRows) emit rowsChanged();
    if (guard && otherPage) emit pageChanged();
    if (guard) emit progressChanged();
    if (guard && !(failureBefore == failure_)) emit failureChanged();
    if (guard && isEmpty() != empty) emit emptyChanged();
    if (guard && (otherData || otherRows)) emit changed();
}

} // namespace baander::desktop
