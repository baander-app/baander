#include "core/base64url.h"
#include "core/dpop_proof.h"
#include "core/ed25519_key.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/keychain_key_storage.h"
#include "core/signature_format.h"
#include "core/tpm_key_store.h"
#include "core/wincred_key_storage.h"

#include <QFile>
#include <QFileInfo>
#include <QJsonDocument>
#include <QJsonObject>
#include <QScopeGuard>
#include <QTemporaryDir>
#include <QTest>
#include <QUrl>
#include <QUuid>

#include <openssl/ec.h>
#include <openssl/evp.h>
#include <openssl/obj_mac.h>

#include <cstring>
#include <sys/stat.h>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

bool verifyEd25519(const QByteArray &publicRaw, const QByteArray &signingInput, const QByteArray &signature)
{
    EVP_PKEY *key = EVP_PKEY_new_raw_public_key(EVP_PKEY_ED25519, nullptr,
                                                reinterpret_cast<const unsigned char *>(publicRaw.constData()),
                                                static_cast<size_t>(publicRaw.size()));
    if (key == nullptr) return false;
    EVP_MD_CTX *context = EVP_MD_CTX_new();
    const bool ok = context != nullptr
                    && EVP_DigestVerifyInit(context, nullptr, nullptr, nullptr, key) == 1
                    && EVP_DigestVerify(context,
                                        reinterpret_cast<const unsigned char *>(signature.constData()),
                                        static_cast<size_t>(signature.size()),
                                        reinterpret_cast<const unsigned char *>(signingInput.constData()),
                                        static_cast<size_t>(signingInput.size())) == 1;
    if (context != nullptr) EVP_MD_CTX_free(context);
    EVP_PKEY_free(key);
    return ok;
}

bool dpopProofVerifiesAgainstExportedJwk(DpopKey &key)
{
    const QString proof = buildDpopProof(key, "GET", QUrl(u"https://baander.app/api/test"_s));
    const QStringList parts = proof.split(QLatin1Char('.'));
    if (parts.size() != 3) return false;
    const QJsonObject header = QJsonDocument::fromJson(base64UrlDecode(parts.at(0))).object();
    if (header.value(u"alg"_s).toString() != u"EdDSA"_s) return false;
    const QJsonObject jwk = header.value(u"jwk"_s).toObject();
    if (jwk.value(u"kty"_s).toString() != u"OKP"_s
        || jwk.value(u"crv"_s).toString() != u"Ed25519"_s || jwk.contains(u"d"_s)) {
        return false;
    }
    const QByteArray publicRaw = base64UrlDecode(jwk.value(u"x"_s).toString());
    const QByteArray signature = base64UrlDecode(parts.at(2));
    const QByteArray signingInput = (parts.at(0) + QLatin1Char('.') + parts.at(1)).toLatin1();
    return publicRaw.size() == 32 && signature.size() == 64
        && verifyEd25519(publicRaw, signingInput, signature);
}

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
    bool isAvailable(QString *detail) const override
    {
        if (!available) {
            if (detail != nullptr) *detail = unavailableDetail;
            return false;
        }
        return true;
    }

    std::shared_ptr<DpopKey> create(const QString &keyId, QString *error) override
    {
        ++createCalls;
        if (failCreate) {
            if (error != nullptr) *error = u"native store refused"_s;
            return nullptr;
        }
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

    bool available = true;
    QString unavailableDetail = u"backend locked"_s;
    bool failCreate = false;
    int createCalls = 0;

private:
    KeyBackend backend_;
    QHash<QString, std::shared_ptr<DpopKey>> keys_;
};

} // namespace

class KeyStorageTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        savedEnv_ = qgetenv("BAANDER_KEY_STORAGE");
    }

    void init()
    {
        qunsetenv("BAANDER_KEY_STORAGE");
    }

    void cleanupTestCase()
    {
        if (savedEnv_.isNull()) qunsetenv("BAANDER_KEY_STORAGE");
        else qputenv("BAANDER_KEY_STORAGE", savedEnv_);
    }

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

    void ed25519Pkcs8DerAndPemRoundTripVerifyDpopProofs()
    {
        QString error;
        const auto key = Ed25519DpopKey::generate(KeyBackend::Keychain, &error);
        QVERIFY2(key != nullptr, qPrintable(error));
        QCOMPARE(key->algorithm(), u"EdDSA"_s);
        QVERIFY(dpopProofVerifiesAgainstExportedJwk(*key));

        const QByteArray der = key->pkcs8Der(&error);
        QVERIFY2(!der.isEmpty(), qPrintable(error));
        const auto loadedDer = Ed25519DpopKey::fromPkcs8Der(der, KeyBackend::WinCred, &error);
        QVERIFY2(loadedDer != nullptr, qPrintable(error));
        QCOMPARE(loadedDer->backend(), KeyBackend::WinCred);
        QCOMPARE(loadedDer->publicJwk(), key->publicJwk());
        QCOMPARE(loadedDer->sign("input"), key->sign("input"));
        QVERIFY(dpopProofVerifiesAgainstExportedJwk(*loadedDer));

        const QByteArray pem = key->pem(&error);
        QVERIFY2(!pem.isEmpty(), qPrintable(error));
        const auto loadedPem = Ed25519DpopKey::fromPem(pem, KeyBackend::File, &error);
        QVERIFY2(loadedPem != nullptr, qPrintable(error));
        QCOMPARE(loadedPem->publicJwk(), key->publicJwk());

        QVERIFY(Ed25519DpopKey::fromPkcs8Der(QByteArrayLiteral("not a key"), KeyBackend::Keychain, &error) == nullptr);
        QVERIFY(!error.isEmpty());
    }

    void nativeBackendSelectionUsesPlatformStoreAndFallsBackWhenUnavailable()
    {
        FakeStore fileStore(KeyBackend::File);
        FakeStore tpmStore(KeyBackend::Tpm);
        FakeStore keychainStore(KeyBackend::Keychain);
        keychainStore.available = false;
        keychainStore.unavailableDetail = u"macOS Keychain unavailable: interaction not allowed"_s;
        KeyStorage unavailable(fileStore, tpmStore, [] { return TpmProbeResult::missing(); },
                               &keychainStore);
        const KeyStorageStatus lockedStatus = unavailable.probe();
        QVERIFY(lockedStatus.newKeyBackend == KeyBackend::File);
        QVERIFY(lockedStatus.hasError());
        QVERIFY2(lockedStatus.summary.contains(u"interaction not allowed"_s),
                 qPrintable(lockedStatus.summary));

        keychainStore.available = true;
        FakeStore winCredStore(KeyBackend::WinCred);
        KeyStorage keychain(fileStore, tpmStore, [] { return TpmProbeResult::missing(); },
                            &keychainStore);
        const KeyStorageStatus keychainStatus = keychain.probe();
        QVERIFY(keychainStatus.newKeyBackend == KeyBackend::Keychain);
        QVERIFY(!keychainStatus.hasError());
        QCOMPARE(keychainStatus.summary, u"macOS Keychain (Ed25519)"_s);
        QCOMPARE(keyBackendName(KeyBackend::Keychain), u"macos-keychain"_s);

        KeyBackend chosen = KeyBackend::File;
        QString error;
        const auto key = keychain.createKey(u"member-keychain"_s, &chosen, &error);
        QVERIFY2(key != nullptr, qPrintable(error));
        QVERIFY(chosen == KeyBackend::Keychain);
        QVERIFY(key->backend() == KeyBackend::Keychain);
        QVERIFY(keychainStore.contains(u"member-keychain"_s));
        QVERIFY(!fileStore.contains(u"member-keychain"_s));
        QCOMPARE(keychainStore.backendName(), u"macos-keychain"_s);

        KeyStorage wincred(fileStore, tpmStore, [] { return TpmProbeResult::missing(); },
                           &winCredStore);
        const KeyStorageStatus wincredStatus = wincred.probe();
        QVERIFY(wincredStatus.newKeyBackend == KeyBackend::WinCred);
        QCOMPARE(wincredStatus.summary, u"Windows Credential Manager (Ed25519)"_s);
        QCOMPARE(keyBackendName(KeyBackend::WinCred), u"windows-credential-manager"_s);
        QCOMPARE(winCredStore.backendName(), u"windows-credential-manager"_s);

        keychainStore.failCreate = true;
        chosen = KeyBackend::File;
        const auto fallback = keychain.createKey(u"member-fallback"_s, &chosen, &error);
        QVERIFY2(fallback != nullptr, qPrintable(error));
        QVERIFY(error.isEmpty());
        QVERIFY(chosen == KeyBackend::File);
        QVERIFY(fallback->backend() == KeyBackend::File);
        QVERIFY(fileStore.contains(u"member-fallback"_s));
        QVERIFY(keychain.status().newKeyBackend == KeyBackend::File);
        QVERIFY(keychain.status().summary.contains(u"macos-keychain unavailable"_s));
    }

    void environmentOverrideForcesFileBackendWithoutProbingNativeStores()
    {
        const QByteArray previous = qgetenv("BAANDER_KEY_STORAGE");
        qputenv("BAANDER_KEY_STORAGE", "file");
        const auto restore = qScopeGuard([previous] {
            if (previous.isNull()) qunsetenv("BAANDER_KEY_STORAGE");
            else qputenv("BAANDER_KEY_STORAGE", previous);
        });

        FakeStore fileStore(KeyBackend::File);
        FakeStore tpmStore(KeyBackend::Tpm);
        FakeStore keychainStore(KeyBackend::Keychain);
        bool probed = false;
        KeyStorage storage(fileStore, tpmStore,
                           [&probed] { probed = true; return TpmProbeResult::ready(50.0, 40); },
                           &keychainStore);
        const KeyStorageStatus status = storage.probe();
        QVERIFY(status.newKeyBackend == KeyBackend::File);
        QVERIFY(!status.hasError());
        QVERIFY(status.summary.contains(u"BAANDER_KEY_STORAGE"_s));
        QVERIFY(!probed);
        QCOMPARE(keychainStore.createCalls, 0);

        KeyBackend chosen = KeyBackend::Keychain;
        QString error;
        const auto key = storage.createKey(u"member-env-file"_s, &chosen, &error);
        QVERIFY2(key != nullptr, qPrintable(error));
        QVERIFY(chosen == KeyBackend::File);
        QVERIFY(fileStore.contains(u"member-env-file"_s));
        QCOMPARE(keychainStore.createCalls, 0);
    }

    void backendNamesAcceptLegacyPersistenceAliases()
    {
        QCOMPARE(keyBackendName(KeyBackend::Tpm), u"tpm2"_s);
        QCOMPARE(keyBackendName(KeyBackend::File), u"file"_s);
        QCOMPARE(keyBackendFromName(u"tpm"_s).value_or(KeyBackend::File), KeyBackend::Tpm);
        QCOMPARE(keyBackendFromName(u"tpm2"_s).value_or(KeyBackend::File), KeyBackend::Tpm);
        QCOMPARE(keyBackendFromName(u"macos-keychain"_s).value_or(KeyBackend::File), KeyBackend::Keychain);
        QCOMPARE(keyBackendFromName(u"keychain"_s).value_or(KeyBackend::File), KeyBackend::Keychain);
        QCOMPARE(keyBackendFromName(u"windows-credential-manager"_s).value_or(KeyBackend::File),
                 KeyBackend::WinCred);
        QCOMPARE(keyBackendFromName(u"wincred"_s).value_or(KeyBackend::File), KeyBackend::WinCred);
        QVERIFY(!keyBackendFromName(u"unknown"_s).has_value());
    }

#if defined(Q_OS_MACOS)
    void keychainBackendRoundTripsRotatesAndDeletes()
    {
        const QString service = u"app.baander.dpop.test."_s
            + QUuid::createUuid().toString(QUuid::WithoutBraces);
        KeychainKeyStorage store(service);
        QString detail;
        if (!store.isAvailable(&detail)) QSKIP(qPrintable(detail));
        QCOMPARE(store.backend(), KeyBackend::Keychain);
        QCOMPARE(store.backendName(), u"macos-keychain"_s);
        const QString keyId = u"test-"_s + QUuid::createUuid().toString(QUuid::WithoutBraces);
        const auto cleanup = qScopeGuard([&store, &keyId] { store.remove(keyId); });

        QString error;
        const auto key = store.generateKey(keyId, &error);
        QVERIFY2(key != nullptr, qPrintable(error));
        QCOMPARE(key->backend(), KeyBackend::Keychain);
        QCOMPARE(key->algorithm(), u"EdDSA"_s);
        QVERIFY(dpopProofVerifiesAgainstExportedJwk(*key));
        QVERIFY(store.contains(keyId));

        KeychainKeyStorage second(service);
        const auto loaded = second.loadKey(keyId, &error);
        QVERIFY2(loaded != nullptr, qPrintable(error));
        QCOMPARE(loaded->publicJwk(), key->publicJwk());
        QCOMPARE(loaded->sign("same-input"), key->sign("same-input"));
        QVERIFY(dpopProofVerifiesAgainstExportedJwk(*loaded));

        const auto rotated = store.generateKey(keyId, &error);
        QVERIFY2(rotated != nullptr, qPrintable(error));
        QVERIFY(rotated->publicJwk() != key->publicJwk());
        const auto reloaded = second.loadKey(keyId, &error);
        QVERIFY2(reloaded != nullptr, qPrintable(error));
        QCOMPARE(reloaded->publicJwk(), rotated->publicJwk());

        QVERIFY2(store.deleteKey(keyId, &error), qPrintable(error));
        QVERIFY(!store.contains(keyId));
        QVERIFY(store.loadKey(keyId, &error) == nullptr);
    }
#endif

#if defined(Q_OS_WIN)
    void winCredentialManagerBackendRoundTripsRotatesAndDeletes()
    {
        WinCredKeyStorage store(u"app.baander.dpop.test."_s
                                + QUuid::createUuid().toString(QUuid::WithoutBraces));
        QString detail;
        if (!store.isAvailable(&detail)) QSKIP(qPrintable(detail));
        QCOMPARE(store.backend(), KeyBackend::WinCred);
        QCOMPARE(store.backendName(), u"windows-credential-manager"_s);
        const QString keyId = u"test-"_s + QUuid::createUuid().toString(QUuid::WithoutBraces);
        const auto cleanup = qScopeGuard([&store, &keyId] { store.remove(keyId); });

        QString error;
        const auto key = store.generateKey(keyId, &error);
        QVERIFY2(key != nullptr, qPrintable(error));
        QCOMPARE(key->backend(), KeyBackend::WinCred);
        QCOMPARE(key->algorithm(), u"EdDSA"_s);
        QVERIFY(dpopProofVerifiesAgainstExportedJwk(*key));
        QVERIFY(store.contains(keyId));

        WinCredKeyStorage second;
        const auto loaded = second.loadKey(keyId, &error);
        QVERIFY2(loaded != nullptr, qPrintable(error));
        QCOMPARE(loaded->publicJwk(), key->publicJwk());
        QCOMPARE(loaded->sign("same-input"), key->sign("same-input"));
        QVERIFY(dpopProofVerifiesAgainstExportedJwk(*loaded));

        const auto rotated = store.generateKey(keyId, &error);
        QVERIFY2(rotated != nullptr, qPrintable(error));
        QVERIFY(rotated->publicJwk() != key->publicJwk());
        const auto reloaded = second.loadKey(keyId, &error);
        QVERIFY2(reloaded != nullptr, qPrintable(error));
        QCOMPARE(reloaded->publicJwk(), rotated->publicJwk());

        QVERIFY2(store.deleteKey(keyId, &error), qPrintable(error));
        QVERIFY(!store.contains(keyId));
        QVERIFY(store.loadKey(keyId, &error) == nullptr);
    }
#endif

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

private:
    QByteArray savedEnv_;
};

QTEST_GUILESS_MAIN(KeyStorageTest)
#include "tst_key_storage.moc"
