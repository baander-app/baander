#include "playback/audio_outputs.h"

#include "playback/audio_settings.h"

#include <QJsonArray>
#include <QJsonDocument>

#include <algorithm>
#include <utility>

namespace baander::playback {

namespace {

QString nameOf(const QVariant &output)
{
    return output.toMap().value(QStringLiteral("name")).toString();
}

QJsonValue dataOf(const core::ApiResponse &response)
{
    return response.json.object().value(QStringLiteral("data"));
}

} // namespace

AudioOutputs::AudioOutputs(AudioSettings *settings, QObject *parent)
    : QObject(parent)
    , settings_(settings)
{
}

void AudioOutputs::setApiClient(core::ApiClient *api)
{
    api_ = api;
    ++requests_;
    assignments_.clear();
    applied_.clear();
}

void AudioOutputs::setDeviceId(const QString &deviceId)
{
    if (deviceId_ == deviceId) return;
    deviceId_ = deviceId;
    emit deviceIdChanged();
    refresh();
}

void AudioOutputs::restore(const QJsonObject &state)
{
    selected_ = state.value(QStringLiteral("name")).toString();
    selectedLabel_ = state.value(QStringLiteral("label")).toString();
    connected_ = false;
    known_ = false;
    missing_ = false;
    emit selectedChanged();
    useAssignment();
    refresh();
}

QJsonObject AudioOutputs::state() const
{
    if (selected_.isEmpty()) return {};
    return {{QStringLiteral("name"), selected_}, {QStringLiteral("label"), selectedLabel_}};
}

void AudioOutputs::setDevices(const QVariantList &devices, const QString &driver)
{
    QVariantList available;
    for (const QVariant &value : devices) {
        const QString name = nameOf(value);
        if (!name.startsWith(driver + QLatin1Char('/'))) continue;
        const QString description = value.toMap().value(QStringLiteral("description")).toString();
        available.append(QVariantMap{{QStringLiteral("name"), name},
                                     {QStringLiteral("label"), description.isEmpty() ? name : description}});
    }
    known_ = true;
    if (std::exchange(available_, available) != available) emit availableChanged();
    if (selected_.isEmpty()) return;
    const bool present = std::ranges::contains(available_, selected_, nameOf);
    if (present == connected_ && missing_ == !present) return;
    connected_ = present;
    const bool returning = std::exchange(missing_, !present) && present;
    emit selectedChanged();
    useAssignment();
    if (!present) emit lost(selectedLabel_);
    else if (returning) emit returned(selectedLabel_);
}

void AudioOutputs::select(const QString &name)
{
    const auto output = std::ranges::find(available_, name, nameOf);
    if (!name.isEmpty() && output == available_.cend()) return;
    selected_ = name;
    selectedLabel_ = name.isEmpty() ? QString() : output->toMap().value(QStringLiteral("label")).toString();
    connected_ = !name.isEmpty();
    missing_ = false;
    emit selectedChanged();
    useAssignment();
    refresh();
}

void AudioOutputs::useAssignment()
{
    const Assignment assignment = assignments_.value(device());
    const QString applying = device().isEmpty() ? QString() : device() + QLatin1Char('\n') + assignment.profileId;
    if (std::exchange(applied_, applying) != applying
        || (!assignment.profileId.isEmpty() && settings_->profileId() == assignment.profileId)) {
        settings_->useProfile(assignment.profileId, assignment.payload);
    }
}

void AudioOutputs::refresh()
{
    if (!api_ || deviceId_.isEmpty() || selected_.isEmpty()) return;
    const auto get = [this, request = ++requests_](const QString &path, std::function<void(const QJsonValue &)> done) {
        api_->get(path, [self = QPointer(this), request, done = std::move(done)](const core::ApiResponse &response) {
            // Without an answer the assignments read before stay in use.
            if (self && request == self->requests_ && response.ok) done(dataOf(response));
        });
    };
    get(QStringLiteral("/api/devices"), [this, get](const QJsonValue &devices) {
        const QJsonArray rows = devices.toArray();
        const auto own = std::ranges::find_if(rows, [this](const QJsonValue &row) {
            return row.toObject().value(QStringLiteral("deviceId")).toString() == deviceId_;
        });
        const QString publicId = own == rows.end() ? QString() : (*own).toObject().value(QStringLiteral("publicId")).toString();
        get(QStringLiteral("/api/user/eq-output-assignments/"), [this, get, publicId](const QJsonValue &answer) {
            const QJsonArray assignments = answer.toObject().value(QStringLiteral("assignments")).toArray();
            get(QStringLiteral("/api/user/eq-profiles/"), [this, publicId, assignments](const QJsonValue &answer) {
                readAssignments(publicId, assignments, answer.toObject().value(QStringLiteral("profiles")).toArray());
            });
        });
    });
}

void AudioOutputs::readAssignments(const QString &devicePublicId, const QJsonArray &assignments, const QJsonArray &profiles)
{
    QHash<QString, QVariantMap> payloads;
    for (const QJsonValue &value : profiles) {
        const QJsonObject profile = value.toObject();
        payloads.insert(profile.value(QStringLiteral("publicId")).toString(),
                        profile.value(QStringLiteral("payload")).toObject().toVariantMap());
    }
    assignments_.clear();
    for (const QJsonValue &value : assignments) {
        const QJsonObject assignment = value.toObject();
        const QString profileId = assignment.value(QStringLiteral("profilePublicId")).toString();
        if (devicePublicId.isEmpty() || assignment.value(QStringLiteral("devicePublicId")).toString() != devicePublicId
            || !payloads.contains(profileId)) {
            continue;
        }
        assignments_.insert(assignment.value(QStringLiteral("outputKey")).toString(), {profileId, payloads.value(profileId)});
    }
    useAssignment();
}

} // namespace baander::playback
