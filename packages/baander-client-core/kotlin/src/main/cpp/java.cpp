#include "java.h"

#include <utility>

namespace baander::jni {

Methods methods;

namespace {

JavaVM *machine = nullptr;
jclass byteArray = nullptr;

/** More than any callback makes, apart from the elements of its arrays. */
constexpr jint kReferences = 16;

struct Method
{
    jmethodID Methods::*id;
    const char *name;
    const char *signature;
};

constexpr Method kMethods[] = {
    {&Methods::reason, "reason", "(Ljava/lang/Throwable;)[B"},
    {&Methods::event, "event", "(JZ[B[B[B)V"},
    {&Methods::log, "log", "([B)V"},
    {&Methods::monotonicMillis, "monotonicMillis", "()J"},
    {&Methods::wallMillis, "wallMillis", "()J"},
    {&Methods::randomBytes, "randomBytes", "(I)[B"},
    {&Methods::wakeAt, "wakeAt", "(J)V"},
    {&Methods::httpStart, "httpStart", "(J[B[B[[B[BZJJ)V"},
    {&Methods::httpCancel, "httpCancel", "(J)V"},
    {&Methods::httpReceive, "httpReceive", "(JZ)V"},
    {&Methods::socketOpen, "socketOpen", "(J[B[BJ)V"},
    {&Methods::socketSend, "socketSend", "(J[B)Z"},
    {&Methods::socketClose, "socketClose", "(J)V"},
    {&Methods::storageRead, "storageRead", "([B)[B"},
    {&Methods::storageWrite, "storageWrite", "([B[B)V"},
    {&Methods::storageRemove, "storageRemove", "([B)V"},
    {&Methods::storageList, "storageList", "([B)[B"},
    {&Methods::keyStoreState, "keyStoreState", "(I)[B"},
    {&Methods::keyCreate, "keyCreate", "(I[BJ)[B"},
    {&Methods::keyLoad, "keyLoad", "(I[BJ)[B"},
    {&Methods::keySign, "keySign", "(J[B)[B"},
    {&Methods::keyClose, "keyClose", "(J)V"},
    {&Methods::keyRemove, "keyRemove", "(I[B)V"},
    {&Methods::argon2id, "argon2id", "([B[BIIII)[B"},
    {&Methods::measureLoudness, "measureLoudness", "(J[B)V"},
    {&Methods::playerItem, "playerItem", "(J[BJDD[DDZZZ)Lapp/baander/client/PlayerItem;"},
    {&Methods::prepare, "prepare", "()V"},
    {&Methods::open, "open", "(Lapp/baander/client/PlayerItem;Z)V"},
    {&Methods::append, "append", "(Lapp/baander/client/PlayerItem;)Z"},
    {&Methods::dropFollowing, "dropFollowing", "()V"},
    {&Methods::openBeside, "openBeside", "(Lapp/baander/client/PlayerItem;)Z"},
    {&Methods::close, "close", "(J)V"},
    {&Methods::setPaused, "setPaused", "(JZ)V"},
    {&Methods::seek, "seek", "(JD)V"},
    {&Methods::position, "position", "(J)D"},
    {&Methods::setLevel, "setLevel", "(JD)V"},
    {&Methods::setSound, "setSound", "(J[D)V"},
    {&Methods::setAudioDelay, "setAudioDelay", "(JD)V"},
    {&Methods::selectTrack, "selectTrack", "(JIIII[B[BI)Z"},
    {&Methods::showSubtitleFile, "showSubtitleFile", "(J[B[B[B[B[[B)Z"},
    {&Methods::hideSubtitleFile, "hideSubtitleFile", "(J)V"},
    {&Methods::setSubtitleDelay, "setSubtitleDelay", "(JD)V"},
    {&Methods::isExact, "isExact", "(J)Z"},
    {&Methods::setVolume, "setVolume", "(D)V"},
    {&Methods::setMuted, "setMuted", "(Z)V"},
    {&Methods::setSpeed, "setSpeed", "(D)V"},
    {&Methods::setExclusive, "setExclusive", "(Z)V"},
    {&Methods::setOutput, "setOutput", "([B)V"},
    {&Methods::followOutputs, "followOutputs", "()V"},
    {&Methods::endBuffer, "endBuffer", "(JZ)V"},
    {&Methods::dropBuffer, "dropBuffer", "(J)V"},
};

/** Kept for good. Null with an exception pending. */
jclass classNamed(JNIEnv *env, const char *name)
{
    const jclass found = env->FindClass(name);
    return found == nullptr ? nullptr : static_cast<jclass>(env->NewGlobalRef(found));
}

} // namespace

bool load(JavaVM *vm, JNIEnv *env)
{
    machine = vm;
    byteArray = classNamed(env, "[B");
    // The reference keeps the class loaded, and with it the ids of its methods.
    const jclass callbacks = byteArray == nullptr ? nullptr : classNamed(env, "app/baander/client/Callbacks");
    if (callbacks == nullptr) return false;
    for (const auto &[id, name, signature] : kMethods) {
        methods.*id = env->GetMethodID(callbacks, name, signature);
        if (methods.*id == nullptr) return false;
    }
    const jclass source = classNamed(env, "app/baander/client/SampleSource");
    if (source != nullptr) methods.writeTo = env->GetMethodID(source, "writeTo", "(J)Z");
    return methods.writeTo != nullptr;
}

JNIEnv *environment()
{
    void *env = nullptr;
    machine->GetEnv(&env, JNI_VERSION_1_6);
    return static_cast<JNIEnv *>(env);
}

std::string text(JNIEnv *env, jbyteArray bytes)
{
    const jsize size = env->GetArrayLength(bytes);
    std::string copy(static_cast<std::size_t>(size), '\0');
    env->GetByteArrayRegion(bytes, 0, size, reinterpret_cast<jbyte *>(copy.data()));
    return copy;
}

Call::Call(void *context) : env_(environment()), app_(static_cast<jobject>(context))
{
    if (env_->PushLocalFrame(kReferences) != JNI_OK) env_->FatalError("There is no memory for a call into Kotlin.");
}

jbyteArray Call::bytes(baander_bytes given) const
{
    const auto size = static_cast<jsize>(given.size);
    const jbyteArray made = canCall() ? env_->NewByteArray(size) : nullptr;
    if (made != nullptr && size > 0) env_->SetByteArrayRegion(made, 0, size, static_cast<const jbyte *>(given.data));
    return made;
}

jobjectArray Call::bytes(std::span<const baander_bytes> given) const
{
    const jobjectArray made = canCall() ? env_->NewObjectArray(static_cast<jsize>(given.size()), byteArray, nullptr) : nullptr;
    for (jsize i = 0; std::cmp_less(i, given.size()) && canCall(); ++i) {
        const jbyteArray element = bytes(given[static_cast<std::size_t>(i)]);
        if (element == nullptr) break;
        env_->SetObjectArrayElement(made, i, element);
        env_->DeleteLocalRef(element);
    }
    return made;
}

jdoubleArray Call::numbers(std::span<const double> given) const
{
    const auto size = static_cast<jsize>(given.size());
    const jdoubleArray made = canCall() ? env_->NewDoubleArray(size) : nullptr;
    if (made != nullptr && size > 0) env_->SetDoubleArrayRegion(made, 0, size, given.data());
    return made;
}

std::optional<std::string> Call::thrown() const
{
    const jthrowable what = env_->ExceptionOccurred();
    if (what == nullptr) return std::nullopt;
    env_->ExceptionClear();
    const auto reason = static_cast<jbyteArray>(env_->CallObjectMethod(app_, methods.reason, what));
    if (!env_->ExceptionCheck()) return text(env_, reason);
    env_->ExceptionClear();
    return "The app failed and could not say why.";
}

bool Call::logThrown() const
{
    const auto reason = thrown();
    if (!reason) return false;
    const jbyteArray line = bytes(bytesOf(*reason));
    if (canCall()) env_->CallVoidMethod(app_, methods.log, line);
    // There is no other place to say that the log fails.
    env_->ExceptionClear();
    return true;
}

} // namespace baander::jni
