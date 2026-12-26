#pragma once

#include "baander_client.h"

#include <jni.h>

#include <cstdint>
#include <optional>
#include <span>
#include <string>
#include <string_view>

namespace baander::jni {

/** The methods of `Callbacks` in Callbacks.kt, and the one of `SampleSource` in Loudness.kt. */
struct Methods
{
    jmethodID reason, event, log, monotonicMillis, wallMillis, randomBytes, wakeAt;
    jmethodID httpStart, httpCancel, httpReceive, socketOpen, socketSend, socketClose;
    jmethodID storageRead, storageWrite, storageRemove, storageList;
    jmethodID keyStoreState, keyCreate, keyLoad, keySign, keyClose, keyRemove, argon2id, measureLoudness;
    jmethodID playerItem, prepare, open, append, dropFollowing, openBeside, close, setPaused, seek, position, setLevel, setSound,
        setAudioDelay, selectTrack, showSubtitleFile, hideSubtitleFile, setSubtitleDelay, isExact, setVolume, setMuted, setSpeed,
        setExclusive, setOutput, followOutputs, endBuffer, dropBuffer;
    jmethodID writeTo;
};

extern Methods methods;

/** Finds the classes and methods, which stay valid as long as the library is loaded. False with an exception pending. */
bool load(JavaVM *vm, JNIEnv *env);

/** That of the calling thread, which Java has started: a client runs on its looper's thread only. */
JNIEnv *environment();

/** Text crosses as UTF-8 bytes, because the strings of JNI have a form of their own for emoji and zeros. */
std::string text(JNIEnv *env, jbyteArray bytes);

inline baander_bytes bytesOf(std::string_view text)
{
    return {.data = text.data(), .size = text.size()};
}

/**
 * One call from the core into Kotlin. It takes what the method throws, since the core goes on and may not do so
 * with an exception pending, and frees the references it made.
 */
class Call
{
public:
    /** The context of the core's callbacks: a global reference to the client's `Callbacks`. */
    explicit Call(void *context);
    ~Call() { env_->PopLocalFrame(nullptr); }
    Call(const Call &) = delete;
    Call &operator=(const Call &) = delete;

    JNIEnv *env() const { return env_; }

    jbyteArray bytes(baander_bytes given) const;
    jobjectArray bytes(std::span<const baander_bytes> given) const;
    jdoubleArray numbers(std::span<const double> given) const;

    /** Writes what the method returns, or why it failed. Null is BAANDER_MISSING. */
    template<class... Arguments>
    std::int32_t answer(baander_output *output, jmethodID method, Arguments... arguments) const
    {
        const auto returned = static_cast<jbyteArray>(object(method, arguments...));
        if (const auto reason = thrown()) return write(output, *reason), BAANDER_FAILED;
        if (returned == nullptr) return BAANDER_MISSING;
        return write(output, text(env_, returned)), BAANDER_DONE;
    }

    /** The same for a method that returns nothing. */
    template<class... Arguments>
    std::int32_t carryOut(baander_output *output, jmethodID method, Arguments... arguments) const
    {
        if (canCall()) env_->CallVoidMethod(app_, method, arguments...);
        if (const auto reason = thrown()) return write(output, *reason), BAANDER_FAILED;
        return BAANDER_DONE;
    }

    // The core has no use for a failure of these, so it goes to the app's log.

    template<class... Arguments>
    void tell(jmethodID method, Arguments... arguments) const
    {
        if (canCall()) env_->CallVoidMethod(app_, method, arguments...);
        logThrown();
    }

    template<class... Arguments>
    jobject get(jmethodID method, Arguments... arguments) const
    {
        const jobject returned = object(method, arguments...);
        return logThrown() ? nullptr : returned;
    }

    template<class... Arguments>
    bool ask(jmethodID method, Arguments... arguments) const
    {
        const bool answer = canCall() && env_->CallBooleanMethod(app_, method, arguments...) != JNI_FALSE;
        return !logThrown() && answer;
    }

    template<class... Arguments>
    std::int64_t integer(jmethodID method, Arguments... arguments) const
    {
        const std::int64_t answer = canCall() ? env_->CallLongMethod(app_, method, arguments...) : 0;
        return logThrown() ? 0 : answer;
    }

    template<class... Arguments>
    double number(jmethodID method, Arguments... arguments) const
    {
        const double answer = canCall() ? env_->CallDoubleMethod(app_, method, arguments...) : 0;
        return logThrown() ? 0 : answer;
    }

private:
    /** False when there was no memory for an argument. Its exception is still pending then. */
    bool canCall() const { return !env_->ExceptionCheck(); }

    template<class... Arguments>
    jobject object(jmethodID method, Arguments... arguments) const
    {
        return canCall() ? env_->CallObjectMethod(app_, method, arguments...) : nullptr;
    }

    /** Takes the pending exception and gives its reason. */
    std::optional<std::string> thrown() const;
    bool logThrown() const;
    static void write(baander_output *output, std::string_view text) { baander_output_write(output, bytesOf(text)); }

    JNIEnv *env_;
    jobject app_;
};

} // namespace baander::jni
