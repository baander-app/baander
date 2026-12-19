#include "core/keychain_key_storage.h"

#include "core/ed25519_key.h"

#include <QByteArray>
#include <QString>

#if defined(Q_OS_MACOS)

#include <CoreFoundation/CoreFoundation.h>
#include <Security/Security.h>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

template <typename T>
class CfRef
{
public:
    explicit CfRef(T ref = nullptr)
        : ref_(ref)
    {
    }
    ~CfRef()
    {
        if (ref_ != nullptr) CFRelease(ref_);
    }
    CfRef(const CfRef &) = delete;
    CfRef &operator=(const CfRef &) = delete;
    T get() const { return ref_; }
    explicit operator bool() const { return ref_ != nullptr; }

private:
    T ref_;
};

QString osStatusMessage(OSStatus status)
{
    if (CFStringRef message = SecCopyErrorMessageString(status, nullptr)) {
        const CFIndex length = CFStringGetLength(message);
        const CFIndex capacity = CFStringGetMaximumSizeForEncoding(length, kCFStringEncodingUTF8) + 1;
        QByteArray buffer(static_cast<qsizetype>(qMax<CFIndex>(1, capacity)), '\0');
        QString text;
        if (CFStringGetCString(message, buffer.data(), static_cast<CFIndex>(buffer.size()),
                               kCFStringEncodingUTF8)) {
            text = QString::fromUtf8(buffer.constData());
        }
        CFRelease(message);
        if (!text.isEmpty()) return text;
    }
    return QStringLiteral("OSStatus %1").arg(static_cast<qint64>(status));
}

CfRef<CFStringRef> makeString(const QString &text)
{
    const QByteArray utf8 = text.toUtf8();
    return CfRef<CFStringRef>(CFStringCreateWithBytes(
        kCFAllocatorDefault, reinterpret_cast<const UInt8 *>(utf8.constData()),
        utf8.size(), kCFStringEncodingUTF8, false));
}

CfRef<CFDataRef> makeData(const QByteArray &bytes)
{
    return CfRef<CFDataRef>(CFDataCreate(
        kCFAllocatorDefault, reinterpret_cast<const UInt8 *>(bytes.constData()), bytes.size()));
}

CfRef<CFDictionaryRef> baseQuery(const QString &service, const QString &keyId, QString *error)
{
    CfRef<CFStringRef> serviceRef = makeString(service);
    CfRef<CFStringRef> accountRef = makeString(keyId);
    if (!serviceRef || !accountRef) {
        setError(error, QStringLiteral("Could not encode the Keychain item identifiers."));
        return CfRef<CFDictionaryRef>();
    }
    CFMutableDictionaryRef dictionary = CFDictionaryCreateMutable(
        kCFAllocatorDefault, 0, &kCFTypeDictionaryKeyCallBacks, &kCFTypeDictionaryValueCallBacks);
    if (dictionary == nullptr) {
        setError(error, QStringLiteral("Could not allocate a Keychain query."));
        return CfRef<CFDictionaryRef>();
    }
    CFDictionarySetValue(dictionary, kSecClass, kSecClassGenericPassword);
    CFDictionarySetValue(dictionary, kSecAttrService, serviceRef.get());
    CFDictionarySetValue(dictionary, kSecAttrAccount, accountRef.get());
    CFDictionarySetValue(dictionary, kSecAttrSynchronizable, kCFBooleanFalse);
    return CfRef<CFDictionaryRef>(dictionary);
}

CfRef<CFDictionaryRef> addItemDictionary(const QString &service, const QString &keyId,
                                         const QByteArray &der, QString *error)
{
    CfRef<CFStringRef> serviceRef = makeString(service);
    CfRef<CFStringRef> accountRef = makeString(keyId);
    CfRef<CFDataRef> dataRef = makeData(der);
    if (!serviceRef || !accountRef || !dataRef) {
        setError(error, QStringLiteral("Could not encode the Keychain item data."));
        return CfRef<CFDictionaryRef>();
    }
    CFMutableDictionaryRef dictionary = CFDictionaryCreateMutable(
        kCFAllocatorDefault, 0, &kCFTypeDictionaryKeyCallBacks, &kCFTypeDictionaryValueCallBacks);
    if (dictionary == nullptr) {
        setError(error, QStringLiteral("Could not allocate a Keychain item."));
        return CfRef<CFDictionaryRef>();
    }
    CFDictionarySetValue(dictionary, kSecClass, kSecClassGenericPassword);
    CFDictionarySetValue(dictionary, kSecAttrService, serviceRef.get());
    CFDictionarySetValue(dictionary, kSecAttrAccount, accountRef.get());
    CFDictionarySetValue(dictionary, kSecAttrAccessible,
                         kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly);
    CFDictionarySetValue(dictionary, kSecAttrSynchronizable, kCFBooleanFalse);
    CFDictionarySetValue(dictionary, kSecValueData, dataRef.get());
    return CfRef<CFDictionaryRef>(dictionary);
}

CfRef<CFDictionaryRef> updateItemDictionary(const QByteArray &der, QString *error)
{
    CfRef<CFDataRef> dataRef = makeData(der);
    if (!dataRef) {
        setError(error, QStringLiteral("Could not encode the Keychain item data."));
        return CfRef<CFDictionaryRef>();
    }
    CFMutableDictionaryRef dictionary = CFDictionaryCreateMutable(
        kCFAllocatorDefault, 0, &kCFTypeDictionaryKeyCallBacks, &kCFTypeDictionaryValueCallBacks);
    if (dictionary == nullptr) {
        setError(error, QStringLiteral("Could not allocate a Keychain update."));
        return CfRef<CFDictionaryRef>();
    }
    CFDictionarySetValue(dictionary, kSecAttrAccessible,
                         kSecAttrAccessibleAfterFirstUnlockThisDeviceOnly);
    CFDictionarySetValue(dictionary, kSecAttrSynchronizable, kCFBooleanFalse);
    CFDictionarySetValue(dictionary, kSecValueData, dataRef.get());
    return CfRef<CFDictionaryRef>(dictionary);
}

} // namespace

KeychainKeyStorage::KeychainKeyStorage(QString service)
    : service_(service.isEmpty()
                   ? qEnvironmentVariable("BAANDER_KEYCHAIN_SERVICE",
                                          QStringLiteral("app.baander.dpop"))
                   : std::move(service))
{
    if (service_.isEmpty()) service_ = QStringLiteral("app.baander.dpop");
}

KeyBackend KeychainKeyStorage::backend() const
{
    return KeyBackend::Keychain;
}

bool KeychainKeyStorage::isAvailable(QString *detail) const
{
    QString error;
    CfRef<CFDictionaryRef> query = baseQuery(service_, QStringLiteral("__baander_probe__"), &error);
    if (!query) {
        setError(detail, error);
        return false;
    }
    CFDictionarySetValue(const_cast<CFMutableDictionaryRef>(
                             static_cast<CFDictionaryRef>(query.get())),
                         kSecReturnAttributes, kCFBooleanTrue);
    CFDictionarySetValue(const_cast<CFMutableDictionaryRef>(
                             static_cast<CFDictionaryRef>(query.get())),
                         kSecMatchLimit, kSecMatchLimitOne);
    CFTypeRef result = nullptr;
    const OSStatus status = SecItemCopyMatching(query.get(), &result);
    if (result != nullptr) CFRelease(result);
    if (status == errSecSuccess || status == errSecItemNotFound) return true;
    if (detail != nullptr) {
        *detail = QStringLiteral("macOS Keychain unavailable: %1").arg(osStatusMessage(status));
    }
    return false;
}

std::shared_ptr<DpopKey> KeychainKeyStorage::create(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return nullptr;
    }
    const auto key = Ed25519DpopKey::generate(KeyBackend::Keychain, error);
    if (!key) return nullptr;
    const QByteArray der = key->pkcs8Der(error);
    if (der.isEmpty()) return nullptr;

    CfRef<CFDictionaryRef> add = addItemDictionary(service_, keyId, der, error);
    if (!add) return nullptr;
    OSStatus status = SecItemAdd(add.get(), nullptr);
    if (status == errSecDuplicateItem) {
        QString updateError;
        CfRef<CFDictionaryRef> query = baseQuery(service_, keyId, &updateError);
        CfRef<CFDictionaryRef> update = updateItemDictionary(der, &updateError);
        if (!query || !update) {
            setError(error, updateError);
            return nullptr;
        }
        status = SecItemUpdate(query.get(), update.get());
        if (status == errSecItemNotFound) status = SecItemAdd(add.get(), nullptr);
    }
    if (status != errSecSuccess) {
        setError(error, QStringLiteral("Could not store the key in the macOS Keychain: %1")
                            .arg(osStatusMessage(status)));
        return nullptr;
    }
    return key;
}

std::shared_ptr<DpopKey> KeychainKeyStorage::load(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return nullptr;
    }
    CfRef<CFDictionaryRef> query = baseQuery(service_, keyId, error);
    if (!query) return nullptr;
    CFDictionarySetValue(const_cast<CFMutableDictionaryRef>(
                             static_cast<CFDictionaryRef>(query.get())),
                         kSecReturnData, kCFBooleanTrue);
    CFDictionarySetValue(const_cast<CFMutableDictionaryRef>(
                             static_cast<CFDictionaryRef>(query.get())),
                         kSecMatchLimit, kSecMatchLimitOne);
    CFTypeRef result = nullptr;
    const OSStatus status = SecItemCopyMatching(query.get(), &result);
    if (status == errSecItemNotFound) {
        setError(error, QStringLiteral("No Keychain key exists for this id."));
        return nullptr;
    }
    if (status == errSecInteractionNotAllowed) {
        setError(error, QStringLiteral("The macOS Keychain is locked or unavailable."));
        return nullptr;
    }
    if (status != errSecSuccess || result == nullptr) {
        if (result != nullptr) CFRelease(result);
        setError(error, QStringLiteral("Could not load the key from the macOS Keychain: %1")
                            .arg(osStatusMessage(status)));
        return nullptr;
    }
    CfRef<CFTypeRef> holder(result);
    if (CFGetTypeID(result) != CFDataGetTypeID()) {
        setError(error, QStringLiteral("The macOS Keychain item did not hold key data."));
        return nullptr;
    }
    const CFDataRef data = static_cast<CFDataRef>(result);
    const QByteArray der(reinterpret_cast<const char *>(CFDataGetBytePtr(data)),
                         static_cast<qsizetype>(CFDataGetLength(data)));
    return Ed25519DpopKey::fromPkcs8Der(der, KeyBackend::Keychain, error);
}

bool KeychainKeyStorage::remove(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return false;
    }
    CfRef<CFDictionaryRef> query = baseQuery(service_, keyId, error);
    if (!query) return false;
    const OSStatus status = SecItemDelete(query.get());
    if (status == errSecSuccess || status == errSecItemNotFound) return true;
    setError(error, QStringLiteral("Could not remove the key from the macOS Keychain: %1")
                        .arg(osStatusMessage(status)));
    return false;
}

bool KeychainKeyStorage::contains(const QString &keyId) const
{
    if (keyId.isEmpty()) return false;
    QString error;
    CfRef<CFDictionaryRef> query = baseQuery(service_, keyId, &error);
    if (!query) return false;
    CFDictionarySetValue(const_cast<CFMutableDictionaryRef>(
                             static_cast<CFDictionaryRef>(query.get())),
                         kSecReturnAttributes, kCFBooleanTrue);
    CFDictionarySetValue(const_cast<CFMutableDictionaryRef>(
                             static_cast<CFDictionaryRef>(query.get())),
                         kSecMatchLimit, kSecMatchLimitOne);
    CFTypeRef result = nullptr;
    const OSStatus status = SecItemCopyMatching(query.get(), &result);
    if (result != nullptr) CFRelease(result);
    return status == errSecSuccess;
}

} // namespace baander::core

#endif // Q_OS_MACOS
