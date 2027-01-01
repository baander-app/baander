/* What Kotlin calls: `Native` in Native.kt. */

#include "argon2id.h"
#include "java.h"
#include "platform.h"

#include <algorithm>
#include <array>
#include <iterator>
#include <span>
#include <vector>

using namespace baander::jni;

// The tables, the callbacks and what crosses here are written for this one.
static_assert(BAANDER_CLIENT_INTERFACE == 2);

namespace {

/** Kotlin keeps an address as a number. */
template<class Pointed>
Pointed *pointerOf(jlong address)
{
    return reinterpret_cast<Pointed *>(static_cast<std::intptr_t>(address));
}

jlong addressOf(const void *pointer)
{
    return static_cast<jlong>(reinterpret_cast<std::intptr_t>(pointer));
}

baander_client *clientOf(jlong handle)
{
    return pointerOf<baander_client>(handle);
}

/** The texts of an array of byte arrays, and the bytes of the interface that point to them. */
class Texts
{
public:
    Texts(JNIEnv *env, jobjectArray array)
    {
        const jsize count = env->GetArrayLength(array);
        texts_.reserve(static_cast<std::size_t>(count));
        for (jsize i = 0; i < count; ++i) {
            const auto element = static_cast<jbyteArray>(env->GetObjectArrayElement(array, i));
            texts_.push_back(text(env, element));
            env->DeleteLocalRef(element);
        }
    }

    std::size_t size() const { return texts_.size(); }
    baander_bytes operator[](std::size_t index) const { return bytesOf(texts_[index]); }

private:
    std::vector<std::string> texts_;
};

jlong create(JNIEnv *env, jclass, jobject callbacks, jint keyStores, jboolean plays, jint abilities, jbyteArray device,
             jboolean household, jboolean pins, jboolean measures)
{
    const jobject context = env->NewGlobalRef(callbacks);
    const std::string description = text(env, device);
    const baander_player player = playerOf(abilities);
    const baander_pin_hasher hasher = pinHasher();
    baander_platform platform = platformOf(context);
    platform.key_store_count = keyStores;
    platform.player = plays ? &player : nullptr;
    platform.device = bytesOf(description);
    if (!measures) platform.measure_loudness = nullptr;
    baander_client *const client = household ? baander_client_create_for_household(&platform, pins ? &hasher : nullptr)
                                             : baander_client_create(&platform);
    // Without a client nobody releases the context.
    if (client == nullptr) env->DeleteGlobalRef(context);
    return addressOf(client);
}

void destroy(JNIEnv *, jclass, jlong client)
{
    baander_client_destroy(clientOf(client));
}

void run(JNIEnv *, jclass, jlong client)
{
    baander_client_run(clientOf(client));
}

jlong call(JNIEnv *env, jclass, jlong client, jbyteArray name, jbyteArray parameters, jbyteArray body, jbyteArray type)
{
    return baander_client_call_with_body(clientOf(client), bytesOf(text(env, name)), bytesOf(text(env, parameters)),
                                         bytesOf(text(env, body)), bytesOf(text(env, type)));
}

jlong callForFile(JNIEnv *env, jclass, jlong client, jbyteArray name, jbyteArray parameters)
{
    return baander_client_call_for_file(clientOf(client), bytesOf(text(env, name)), bytesOf(text(env, parameters)));
}

jlong watch(JNIEnv *env, jclass, jlong client, jbyteArray name, jbyteArray parameters)
{
    return baander_client_watch(clientOf(client), bytesOf(text(env, name)), bytesOf(text(env, parameters)));
}

void tell(JNIEnv *, jclass, jlong client, jlong id, jint command)
{
    baander_client_watch_tell(clientOf(client), id, command);
}

void cancel(JNIEnv *, jclass, jlong client, jlong id)
{
    baander_client_cancel(clientOf(client), id);
}

void httpHead(JNIEnv *env, jclass, jlong client, jlong request, jint status, jobjectArray namesAndValues)
{
    const Texts texts(env, namesAndValues);
    std::vector<baander_header> headers;
    for (std::size_t i = 0; i < texts.size(); i += 2) headers.push_back({.name = texts[i], .value = texts[i + 1]});
    baander_client_http_head(clientOf(client), request, status, headers.data(), headers.size());
}

void httpBody(JNIEnv *env, jclass, jlong client, jlong request, jbyteArray bytes)
{
    baander_client_http_body(clientOf(client), request, bytesOf(text(env, bytes)));
}

void httpBodyDirect(JNIEnv *env, jclass, jlong client, jlong request, jobject buffer, jint position, jint count)
{
    const auto *const start = static_cast<const char *>(env->GetDirectBufferAddress(buffer));
    baander_client_http_body(clientOf(client), request, {.data = start + position, .size = static_cast<std::size_t>(count)});
}

void httpDone(JNIEnv *env, jclass, jlong client, jlong request, jint error, jbyteArray detail)
{
    baander_client_http_done(clientOf(client), request, error, bytesOf(text(env, detail)));
}

void socketOpened(JNIEnv *, jclass, jlong client, jlong socket)
{
    baander_client_socket_opened(clientOf(client), socket);
}

void socketReceived(JNIEnv *env, jclass, jlong client, jlong socket, jbyteArray message)
{
    baander_client_socket_received(clientOf(client), socket, bytesOf(text(env, message)));
}

void socketEnded(JNIEnv *env, jclass, jlong client, jlong socket, jboolean failed, jbyteArray reason)
{
    baander_client_socket_ended(clientOf(client), socket, failed ? 1 : 0, bytesOf(text(env, reason)));
}

void playerEvent(JNIEnv *, jclass, jlong client, jint event, jlong id, jdouble value)
{
    baander_client_player_event(clientOf(client), event, id, value);
}

void playerOutputs(JNIEnv *env, jclass, jlong client, jobjectArray namesAndLabels)
{
    const Texts texts(env, namesAndLabels);
    std::vector<baander_audio_output> outputs;
    for (std::size_t i = 0; i < texts.size(); i += 2) outputs.push_back({.name = texts[i], .label = texts[i + 1]});
    baander_client_player_outputs(clientOf(client), outputs.data(), outputs.size());
}

/** For each track kind, stream, channels and flags with language, title and codec; for each chapter start and end with its title. */
void playerContents(JNIEnv *env, jclass, jlong client, jlong item, jintArray trackNumbers, jobjectArray trackTexts,
                    jdoubleArray chapterTimes, jobjectArray chapterTitles)
{
    std::vector<jint> numbers(static_cast<std::size_t>(env->GetArrayLength(trackNumbers)));
    env->GetIntArrayRegion(trackNumbers, 0, static_cast<jsize>(numbers.size()), numbers.data());
    std::vector<double> times(static_cast<std::size_t>(env->GetArrayLength(chapterTimes)));
    env->GetDoubleArrayRegion(chapterTimes, 0, static_cast<jsize>(times.size()), times.data());
    const Texts texts(env, trackTexts);
    const Texts titles(env, chapterTitles);

    std::vector<baander_track> tracks;
    for (std::size_t i = 0; i < numbers.size() / 4; ++i) {
        tracks.push_back({
            .kind = numbers[4 * i],
            .stream = numbers[4 * i + 1],
            .language = texts[3 * i],
            .title = texts[3 * i + 1],
            .codec = texts[3 * i + 2],
            .channels = numbers[4 * i + 2],
            .flags = numbers[4 * i + 3],
        });
    }
    std::vector<baander_chapter> chapters;
    for (std::size_t i = 0; i < titles.size(); ++i) chapters.push_back({.start = times[2 * i], .end = times[2 * i + 1], .title = titles[i]});
    baander_client_player_contents(clientOf(client), item, tracks.data(), tracks.size(), chapters.data(), chapters.size());
}

/** The five numbers of a `Loudness` in Loudness.kt, or null. */
void loudnessMeasured(JNIEnv *env, jclass, jlong client, jlong measurement, jdoubleArray numbers)
{
    if (numbers == nullptr) {
        baander_client_loudness_measured(clientOf(client), measurement, nullptr);
        return;
    }
    std::array<double, 5> values{};
    env->GetDoubleArrayRegion(numbers, 0, static_cast<jsize>(values.size()), values.data());
    const baander_loudness loudness{
        .size = sizeof(baander_loudness),
        .integrated_lufs = values[0],
        .sample_peak_dbfs = values[1],
        .true_peak_dbtp = values[2],
        .sample_rate = static_cast<std::int32_t>(values[3]),
        .channels = static_cast<std::int32_t>(values[4]),
    };
    baander_client_loudness_measured(clientOf(client), measurement, &loudness);
}

/** The same numbers, on the thread that calls. Null for a source that could not read all of its media or that threw. */
jdoubleArray measureLoudness(JNIEnv *env, jclass, jint sampleRate, jint channels, jobject source)
{
    struct Asking
    {
        JNIEnv *env;
        jobject source;
    } asking{.env = env, .source = source};
    const auto writeAll = [](void *context, baander_sample_sink *sink) {
        const Asking &asked = *static_cast<Asking *>(context);
        const bool isWhole = asked.env->CallBooleanMethod(asked.source, methods.writeTo, addressOf(sink)) != JNI_FALSE;
        // An exception stays pending, so that it goes on to the caller of measureLoudness.
        return std::int32_t{!asked.env->ExceptionCheck() && isWhole};
    };
    baander_loudness loudness{};
    loudness.size = sizeof(loudness);
    if (baander_measure_loudness(sampleRate, channels, writeAll, &asking, &loudness) != BAANDER_DONE) return nullptr;
    const std::array<double, 5> values{loudness.integrated_lufs, loudness.sample_peak_dbfs, loudness.true_peak_dbtp,
                                       static_cast<double>(loudness.sample_rate), static_cast<double>(loudness.channels)};
    const jdoubleArray numbers = env->NewDoubleArray(static_cast<jsize>(values.size()));
    if (numbers != nullptr) env->SetDoubleArrayRegion(numbers, 0, static_cast<jsize>(values.size()), values.data());
    return numbers;
}

/** The position is in bytes and the count in samples. */
void writeSamples(JNIEnv *env, jclass, jlong sink, jobject buffer, jint position, jint count)
{
    const auto *const start = static_cast<const char *>(env->GetDirectBufferAddress(buffer));
    baander_sample_sink_write(pointerOf<baander_sample_sink>(sink), reinterpret_cast<const float *>(start + position),
                              static_cast<std::size_t>(count));
}

/** Each stage as its kind and its five values, as player.cpp hands them to Kotlin. */
std::vector<baander_sound_stage> soundOf(JNIEnv *env, jdoubleArray numbers)
{
    constexpr std::size_t kNumbers = 1 + std::size(baander_sound_stage{}.values);
    std::vector<double> values(static_cast<std::size_t>(env->GetArrayLength(numbers)));
    env->GetDoubleArrayRegion(numbers, 0, static_cast<jsize>(values.size()), values.data());
    std::vector<baander_sound_stage> sound(values.size() / kNumbers);
    for (std::size_t i = 0; i < sound.size(); ++i) {
        const auto stage = std::span(values).subspan(i * kNumbers, kNumbers);
        sound[i].kind = static_cast<std::int32_t>(stage.front());
        std::ranges::copy(stage.subspan(1), sound[i].values);
    }
    return sound;
}

constexpr std::size_t kMostChannels = 8;
/** The channel on the other side of each one, in Android's order for this many channels. The middle ones are their own. */
constexpr std::uint8_t kOpposite[kMostChannels][kMostChannels] = {
    {0},
    {1, 0},
    {1, 0, 2},
    {1, 0, 3, 2},
    {1, 0, 2, 4, 3},
    {1, 0, 2, 3, 5, 4},
    {1, 0, 2, 3, 5, 4, 6},
    {1, 0, 2, 3, 5, 4, 7, 6},
};

/** At most eight channels. */
jlong createSoundChain(JNIEnv *env, jclass, jdoubleArray sound, jint sampleRate, jint channels)
{
    const std::vector<baander_sound_stage> stages = soundOf(env, sound);
    return addressOf(baander_sound_chain_create(stages.data(), stages.size(), sampleRate, channels, kOpposite[channels - 1]));
}

void destroySoundChain(JNIEnv *, jclass, jlong chain)
{
    baander_sound_chain_destroy(pointerOf<baander_sound_chain>(chain));
}

void changeSound(JNIEnv *env, jclass, jlong chain, jdoubleArray sound)
{
    const std::vector<baander_sound_stage> stages = soundOf(env, sound);
    baander_sound_chain_set(pointerOf<baander_sound_chain>(chain), stages.data(), stages.size());
}

/** In frames. */
jint soundDelay(JNIEnv *, jclass, jlong chain)
{
    return static_cast<jint>(baander_sound_chain_delay(pointerOf<baander_sound_chain>(chain)));
}

/** The samples of a direct buffer from this position in bytes. */
std::int16_t *samplesOf(JNIEnv *env, jobject buffer, jint position)
{
    return reinterpret_cast<std::int16_t *>(static_cast<char *>(env->GetDirectBufferAddress(buffer)) + position);
}

/** The positions are in bytes. */
jint processSound(JNIEnv *env, jclass, jlong chain, jobject input, jint position, jint frames, jobject output, jint outputPosition)
{
    return static_cast<jint>(baander_sound_chain_process_int16(pointerOf<baander_sound_chain>(chain), samplesOf(env, input, position),
                                                               static_cast<std::size_t>(frames), samplesOf(env, output, outputPosition)));
}

jint endSound(JNIEnv *env, jclass, jlong chain, jobject output, jint position)
{
    return static_cast<jint>(baander_sound_chain_end_int16(pointerOf<baander_sound_chain>(chain), samplesOf(env, output, position)));
}

/** The JDK's header has the texts without const. */
template<class Function>
JNINativeMethod native(const char *name, const char *signature, Function *function)
{
    return {const_cast<char *>(name), const_cast<char *>(signature), reinterpret_cast<void *>(function)};
}

} // namespace

extern "C" JNIEXPORT jint JNI_OnLoad(JavaVM *vm, void *)
{
    void *found = nullptr;
    if (vm->GetEnv(&found, JNI_VERSION_1_6) != JNI_OK) return JNI_ERR;
    auto *const env = static_cast<JNIEnv *>(found);
    const JNINativeMethod natives[] = {
        native("create", "(Lapp/baander/client/Callbacks;IZI[BZZZ)J", create),
        native("destroy", "(J)V", destroy),
        native("run", "(J)V", run),
        native("call", "(J[B[B[B[B)J", call),
        native("callForFile", "(J[B[B)J", callForFile),
        native("watch", "(J[B[B)J", watch),
        native("tell", "(JJI)V", tell),
        native("cancel", "(JJ)V", cancel),
        native("httpHead", "(JJI[[B)V", httpHead),
        native("httpBody", "(JJ[B)V", httpBody),
        native("httpBodyDirect", "(JJLjava/nio/ByteBuffer;II)V", httpBodyDirect),
        native("httpDone", "(JJI[B)V", httpDone),
        native("socketOpened", "(JJ)V", socketOpened),
        native("socketReceived", "(JJ[B)V", socketReceived),
        native("socketEnded", "(JJZ[B)V", socketEnded),
        native("playerEvent", "(JIJD)V", playerEvent),
        native("playerOutputs", "(J[[B)V", playerOutputs),
        native("playerContents", "(JJ[I[[B[D[[B)V", playerContents),
        native("loudnessMeasured", "(JJ[D)V", loudnessMeasured),
        native("measureLoudness", "(IILapp/baander/client/SampleSource;)[D", measureLoudness),
        native("writeSamples", "(JLjava/nio/ByteBuffer;II)V", writeSamples),
        native("createSoundChain", "([DII)J", createSoundChain),
        native("destroySoundChain", "(J)V", destroySoundChain),
        native("changeSound", "(J[D)V", changeSound),
        native("soundDelay", "(J)I", soundDelay),
        native("processSound", "(JLjava/nio/ByteBuffer;IILjava/nio/ByteBuffer;I)I", processSound),
        native("endSound", "(JLjava/nio/ByteBuffer;I)I", endSound),
    };
    const jclass kotlin = env->FindClass("app/baander/client/Native");
    if (kotlin == nullptr || env->RegisterNatives(kotlin, natives, static_cast<jint>(std::size(natives))) != JNI_OK) return JNI_ERR;
    return registerArgon2(env) && load(vm, env) ? JNI_VERSION_1_6 : JNI_ERR;
}
