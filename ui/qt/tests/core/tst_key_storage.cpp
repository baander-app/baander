#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/signature_format.h"
#include "core/tpm_key_store.h"

#include <QFile>
#include <QFileInfo>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

#include <openssl/ec.h>
#include <openssl/evp.h>
#include <openssl/obj_mac.h>

#include <cstring>
#include <sys/stat.h>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

class FakeKey final : public DpopKey
{
public:
    explicit FakeKey(KeyBackend backend)
        : backend_(backend)
    {
    }

    KeyBackend backend() const override { return backend_; }
    QString algorithm() const override { return backend_ == KeyBackend::Tpm ? u"ES256"_s : u"EdDSA"_s; }
    QJsonObject publicJwk() const override { return QJsonObject{{u"kty"_s, u"fake"_s}}; }
    QByteArray sign(QByteArrayView input, QString *) override
    {
        return QByteArrayLiteral("signed:") + QByteArray(input.data(), input.size());
    }

private:
    KeyBackend backend_;
};

class FakeStore final : public KeyStore
{
public:
    explicit FakeStore(KeyBackend backend)
        : backend_(backend)
    {
    }

    KeyBackend backend() const override { return backend_; }

    std::shared_ptr<DpopKey> create(const QString &keyId, QString *error) override
    {
        if (keys_.contains(keyId)) {
            if (error != nullptr) *error = u"exists"_s;
            return nullptr;
        }
        auto key = std::make_shared<FakeKey>(backend_);
        keys_.insert(keyId, key);
        return key;
    }

    std::shared_ptr<DpopKey> load(const QString &keyId, QString *error) override
    {
        if (!keys_.contains(keyId)) {
            if (error != nullptr) *error = u"missing"_s;
            return nullptr;
        }
        return keys_.value(keyId);
    }

    bool remove(const QString &keyId, QString *) override
    {
        return keys_.remove(keyId) > 0;
    }

    bool contains(const QString &keyId) const override
    {
        return keys_.contains(keyId);
    }

private:
    KeyBackend backend_;
    QHash<QString, std::shared_ptr<DpopKey>> keys_;
};

} // namespace

class KeyStorageTest : public QObject
{
    Q_OBJECT

private slots:
    void fileBackendWritesPrivateKeyWith0600AndLoadsIt()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        QString error;
        const auto key = store.create(u"member-a"_s, &error);
        QVERIFY2(key != nullptr, qPrintable(error));
        QCOMPARE(key->backend(), KeyBackend::File);
        QCOMPARE(key->algorithm(), u"EdDSA"_s);

        const QString path = store.keyFilePath(u"member-a"_s);
        struct stat st {};
        QCOMPARE(::stat(QFile::encodeName(path).constData(), &st), 0);
        QCOMPARE(st.st_mode & 07777, 0600);
        QVERIFY(store.contains(u"member-a"_s));

        const QJsonObject jwk = key->publicJwk();
        QCOMPARE(jwk.value(u"kty"_s).toString(), u"OKP"_s);
        QCOMPARE(jwk.value(u"crv"_s).toString(), u"Ed25519"_s);
        QVERIFY(!jwk.value(u"x"_s).toString().isEmpty());

        const auto loaded = store.load(u"member-a"_s, &error);
        QVERIFY2(loaded != nullptr, qPrintable(error));
        QCOMPARE(loaded->publicJwk(), jwk);
        const QByteArray signature = loaded->sign("signing-input");
        QCOMPARE(signature.size(), 64);
        QCOMPARE(loaded->sign("signing-input"), signature);
        QCOMPARE(key->sign("signing-input"), signature);

        QVERIFY(store.create(u"member-a"_s, &error) == nullptr);
        QVERIFY(!error.isEmpty());
    }

    void fileBackendRefusesWiderPermissions()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        const auto key = store.create(u"member-b"_s);
        QVERIFY(key != nullptr);
        const QString path = store.keyFilePath(u"member-b"_s);
        QCOMPARE(::chmod(QFile::encodeName(path).constData(), 0644), 0);

        QString error;
        const auto loaded = store.load(u"member-b"_s, &error);
        QVERIFY(loaded == nullptr);
        QVERIFY2(error.contains(u"0600"_s), qPrintable(error));
        QVERIFY2(error.contains(u"permissions"_s), qPrintable(error));
    }

    void ecdsaDerSignatureConvertsToRawRS()
    {
        QByteArray r(32, '\0');
        r[0] = static_cast<char>(0x80);
        for (int i = 1; i < 32; ++i) r[i] = static_cast<char>(i);
        QByteArray der;
        der.append(char(0x30));
        der.append(char(38));
        der.append(char(0x02));
        der.append(char(33));
        der.append(char(0x00));
        der.append(r);
        der.append(char(0x02));
        der.append(char(0x01));
        der.append(char(0x01));

        QString error;
        const auto raw = ecdsaDerToRaw(der, 32, &error);
        QVERIFY2(raw.has_value(), qPrintable(error));
        QCOMPARE(raw->size(), 64);
        QCOMPARE(raw->left(32), r);
        QByteArray expectedS(32, '\0');
        expectedS[31] = '\1';
        QCOMPARE(raw->mid(32), expectedS);

        const auto converted = ecdsaDerToRaw(der + QByteArrayLiteral("\0"), 32, &error);
        QVERIFY(!converted.has_value());
        QVERIFY(!error.isEmpty());
    }

    void ecdsaOpenSslSignatureConvertsToRawRS()
    {
        std::unique_ptr<EVP_PKEY_CTX, decltype(&EVP_PKEY_CTX_free)> keyContext(
            EVP_PKEY_CTX_new_id(EVP_PKEY_EC, nullptr), &EVP_PKEY_CTX_free);
        QVERIFY(keyContext != nullptr);
        QCOMPARE(EVP_PKEY_keygen_init(keyContext.get()), 1);
        QCOMPARE(EVP_PKEY_CTX_set_ec_paramgen_curve_nid(keyContext.get(), NID_X9_62_prime256v1), 1);
        EVP_PKEY *rawKey = nullptr;
        QCOMPARE(EVP_PKEY_keygen(keyContext.get(), &rawKey), 1);
        std::unique_ptr<EVP_PKEY, decltype(&EVP_PKEY_free)> key(rawKey, &EVP_PKEY_free);

        std::unique_ptr<EVP_MD_CTX, decltype(&EVP_MD_CTX_free)> context(EVP_MD_CTX_new(), &EVP_MD_CTX_free);
        QVERIFY(context != nullptr);
        QCOMPARE(EVP_DigestSignInit(context.get(), nullptr, EVP_sha256(), nullptr, key.get()), 1);
        const QByteArray message = "a signing input";
        QCOMPARE(EVP_DigestSignUpdate(context.get(), message.constData(), static_cast<size_t>(message.size())), 1);
        size_t length = 0;
        QCOMPARE(EVP_DigestSignFinal(context.get(), nullptr, &length), 1);
        QByteArray der(static_cast<qsizetype>(length), '\0');
        QCOMPARE(EVP_DigestSignFinal(context.get(), reinterpret_cast<unsigned char *>(der.data()), &length), 1);
        der.resize(static_cast<qsizetype>(length));

        QString error;
        const auto raw = ecdsaDerToRaw(der, 32, &error);
        QVERIFY2(raw.has_value(), qPrintable(error));
        QCOMPARE(raw->size(), 64);
        QVERIFY(*raw != QByteArray(64, '\0'));
    }

    void backendSelectionUsesFileWhenNoTpmExists()
    {
        FakeStore fileStore(KeyBackend::File);
        FakeStore tpmStore(KeyBackend::Tpm);
        KeyStorage storage(fileStore, tpmStore, [] { return TpmProbeResult::missing(); });
        const KeyStorageStatus status = storage.probe();
        QVERIFY(status.newKeyBackend == KeyBackend::File);
        QVERIFY(status.tpm.state == TpmProbeState::Missing);
        QVERIFY(!status.hasError());
        QVERIFY(status.summary.contains(u"no TPM"_s));
        QVERIFY(status.summary.contains(u"Files"_s));

        KeyBackend chosen = KeyBackend::Tpm;
        QString error;
        const auto key = storage.createKey(u"member-c"_s, &chosen, &error);
        QVERIFY2(key != nullptr, qPrintable(error));
        QVERIFY(chosen == KeyBackend::File);
        QVERIFY(key->backend() == KeyBackend::File);
        QVERIFY(fileStore.contains(u"member-c"_s));
        QVERIFY(!tpmStore.contains(u"member-c"_s));
    }

    void backendSelectionUsesTpmWhenProbeIsFast()
    {
        FakeStore fileStore(KeyBackend::File);
        FakeStore tpmStore(KeyBackend::Tpm);
        KeyStorage storage(fileStore, tpmStore, [] { return TpmProbeResult::ready(120.0, 40); });
        const KeyStorageStatus status = storage.probe();
        QVERIFY(status.newKeyBackend == KeyBackend::Tpm);
        QVERIFY(status.tpm.state == TpmProbeState::Ready);
        QVERIFY(!status.hasError());
        QVERIFY(status.summary.contains(u"TPM"_s));
        QVERIFY(status.summary.contains(u"120.0"_s));

        KeyBackend chosen = KeyBackend::File;
        const auto key = storage.createKey(u"member-d"_s, &chosen);
        QVERIFY(key != nullptr);
        QVERIFY(chosen == KeyBackend::Tpm);
        QVERIFY(key->backend() == KeyBackend::Tpm);
        QVERIFY(tpmStore.contains(u"member-d"_s));
        QVERIFY(!fileStore.contains(u"member-d"_s));
    }

    void backendSelectionUsesFileWhenTpmIsTooSlow()
    {
        FakeStore fileStore(KeyBackend::File);
        FakeStore tpmStore(KeyBackend::Tpm);
        KeyStorage storage(fileStore, tpmStore, [] { return TpmProbeResult::tooSlow(800.0, 40); });
        const KeyStorageStatus status = storage.probe();
        QVERIFY(status.newKeyBackend == KeyBackend::File);
        QVERIFY(status.tpm.state == TpmProbeState::TooSlow);
        QVERIFY(!status.hasError());
        QVERIFY(status.summary.contains(u"too slow"_s));
        QVERIFY(status.summary.contains(u"800.0"_s));
        QVERIFY(status.summary.contains(u"Files"_s));
    }

    void unopenableTpmIsReportedAsErrorNotAsMissing()
    {
        FakeStore fileStore(KeyBackend::File);
        FakeStore tpmStore(KeyBackend::Tpm);
        KeyStorage storage(fileStore, tpmStore, [] { return TpmProbeResult::unopenable(u"Permission denied"_s); });
        const KeyStorageStatus status = storage.probe();
        QVERIFY(status.newKeyBackend == KeyBackend::File);
        QVERIFY(status.tpm.state == TpmProbeState::Unopenable);
        QVERIFY(status.hasError());
        QVERIFY(status.summary.contains(u"could not be opened"_s));
        QVERIFY(status.summary.contains(u"Permission denied"_s));
        QVERIFY(!status.summary.contains(u"no TPM"_s));
    }

    void failedProbeStillLoadsAnExistingTpmKey()
    {
        FakeStore fileStore(KeyBackend::File);
        FakeStore tpmStore(KeyBackend::Tpm);
        const auto existing = tpmStore.create(u"existing-member"_s, nullptr);
        QVERIFY(existing != nullptr);

        KeyStorage storage(fileStore, tpmStore, [] { return TpmProbeResult::tooSlow(900.0, 40); });
        const KeyStorageStatus status = storage.probe();
        QVERIFY(status.newKeyBackend == KeyBackend::File);

        QString error;
        const auto loaded = storage.loadKey(u"existing-member"_s, KeyBackend::Tpm, &error);
        QVERIFY2(loaded != nullptr, qPrintable(error));
        QVERIFY(loaded->backend() == KeyBackend::Tpm);
        QVERIFY(loaded->sign("request").startsWith("signed:"));

        KeyBackend chosen = KeyBackend::Tpm;
        const auto fresh = storage.createKey(u"new-member"_s, &chosen);
        QVERIFY(fresh != nullptr);
        QVERIFY(chosen == KeyBackend::File);
        QVERIFY(fileStore.contains(u"new-member"_s));
    }

    void realProbeDistinguishesMissingFromUnopenable()
    {
        const bool hasDevice = QFile::exists(u"/dev/tpmrm0"_s) || QFile::exists(u"/dev/tpm0"_s);
        const TpmProbeResult result = TpmKeyStore::probeSigning();
        if (!hasDevice) {
            QVERIFY(result.state == TpmProbeState::Missing);
            QVERIFY(!result.usable());
            return;
        }
        QVERIFY(result.state != TpmProbeState::Missing);
        if (!TpmKeyStore::compiledWithTpm()) {
            QVERIFY(result.state == TpmProbeState::Unopenable);
            QVERIFY(result.isError());
            QVERIFY(!result.detail.isEmpty());
        }
    }
};

QTEST_GUILESS_MAIN(KeyStorageTest)
#include "tst_key_storage.moc"
