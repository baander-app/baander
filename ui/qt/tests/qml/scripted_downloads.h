#pragma once

#include "baander/client/downloads/local_downloads.h"
#include "baander/client/downloads/requests.h"

#include <QJSValue>
#include <QObject>

#include <vector>

namespace baander::desktop::test {

/**
 * The files of this computer as a QML test writes them. `service` has the properties `online`, `downloads`
 * with what DesktopDownloads::download() gives of each, `folder`, `totalBytes`, `freeBytes`, `deviceId` and
 * `deviceName`; the functions `titleOf(id)`, `rememberTitle(id, title)`, `startTransfer(row, title)`,
 * `resume(id)`, `remove(id)` and `deviceCapabilities()`, where false is a refusal; and the signals
 * `transferProgress(id, receivedBytes, sizeBytes)` and `fetchConfirmed(id)`. A test leaves out what it does not
 * need.
 */
class ScriptedDownloads final : public QObject, public client::LocalDownloads
{
    Q_OBJECT

public:
    explicit ScriptedDownloads(const QJSValue &service);

    client::DownloadDevice device() const;

    bool online() const override { return service_.property(QStringLiteral("online")).toBool(); }
    const std::vector<client::DownloadRow> &rows() const override { return rows_; }
    std::string folder() const override;
    std::int64_t storedBytes() const override;
    std::optional<std::int64_t> freeBytes() const override;
    void rememberTitle(std::string_view downloadId, client::DownloadTitle title) override;
    std::optional<client::DownloadTitle> titleOf(std::string_view downloadId) const override;
    std::expected<void, client::Failure> start(const client::Json &download, std::optional<client::DownloadTitle> title) override;
    std::expected<void, client::Failure> resume(std::string_view downloadId) override;
    std::expected<void, client::Failure> remove(std::string_view downloadId) override;

private slots:
    void readRows();
    void tellAccount() { accountChanged(); }
    void tellFolder() { folderChanged(); }
    void tellStorage() { storageChanged(); }
    void tellProgress(const QString &downloadId, double receivedBytes, double sizeBytes);
    void tellConfirmed(const QString &downloadId);

private:
    QJSValue call(const QString &function, const QJSValueList &arguments = {}) const;
    std::expected<void, client::Failure> act(const QString &function, const QJSValueList &arguments);

    QJSValue service_;
    std::vector<client::DownloadRow> rows_;
};

} // namespace baander::desktop::test
