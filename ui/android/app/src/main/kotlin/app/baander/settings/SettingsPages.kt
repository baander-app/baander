package app.baander.settings

import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalConfiguration
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import app.baander.Page
import app.baander.R
import app.baander.design.Accent
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.EmptyState
import app.baander.design.ErrorState
import app.baander.design.Mood
import app.baander.design.Notice
import app.baander.design.Question
import app.baander.design.RadioRow
import app.baander.design.SectionTitle
import app.baander.design.SettingRow
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.SwitchRow
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.notifications.NotificationsModel
import app.baander.notifications.unreadText
import java.time.OffsetDateTime
import java.time.ZoneId
import java.time.format.DateTimeFormatter
import java.time.format.DateTimeParseException
import java.time.format.FormatStyle

/** The place of a page of settings over the one that led to it. */
@Composable
private fun SettingsFrame(title: String, onBack: () -> Unit, content: @Composable ColumnScope.() -> Unit) {
    Column(Modifier.fillMaxSize().safeDrawingPadding()) {
        BackBar(title, onBack)
        val margin = BaanderTheme.pageMargin
        Column(
            Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(margin, 4.dp, margin, Space.Xl).widthIn(max = 720.dp),
            content = content,
        )
    }
}

@Composable
private fun Section(@StringRes title: Int) = SectionTitle(stringResource(title), Modifier.padding(top = Space.Md))

@Composable
private fun Explanation(text: String) =
    Text(text, TextRole.Body, Modifier.padding(vertical = Space.Sm), BaanderTheme.colors.mutedForeground)

@Composable
private fun Problem(text: String?) {
    if (text != null) Notice(text, Modifier.padding(vertical = Space.Sm), isError = true)
}

@Composable
fun SettingsPage(
    model: SettingsModel,
    notifications: NotificationsModel,
    look: Look,
    server: String,
    onOpen: (Page) -> Unit,
    onAnotherServer: () -> Unit,
    onBack: () -> Unit,
) {
    val limit by model.limit.collectAsStateWithLifecycle()
    val sound by model.sound.collectAsStateWithLifecycle()
    val withoutEffect by model.withoutEffect.collectAsStateWithLifecycle()
    val devices by model.devices.collectAsStateWithLifecycle()
    val unread by notifications.unread.collectAsStateWithLifecycle()
    SettingsFrame(stringResource(R.string.settings), onBack) {
        SettingRow(stringResource(R.string.notifications), { onOpen(Page.Notifications) }, subtitle = unreadText(unread))
        SettingRow(stringResource(R.string.notifications_choose), { onOpen(Page.NotificationKinds) })
        Section(R.string.settings_playback)
        Problem(model.problem ?: sound?.failure?.message)
        limit?.let {
            SwitchRow(
                stringResource(R.string.limit_title),
                it.on,
                { on -> model.changeLimit(on = on) },
                subtitle = stringResource(R.string.limit_summary, it.videoLabel, it.musicLabel),
                onOpen = { onOpen(Page.QualityLimit) },
            )
        }
        val settings = sound?.takeIf { it.loaded }
        SettingRow(stringResource(R.string.equalizer_title), { onOpen(Page.Equalizer) }, subtitle = settings?.let { equalizerSummary(it) })
        SwitchRow(
            stringResource(R.string.normalization_title),
            settings?.isNormalized == true,
            { if (settings != null) model.normalize(it) },
            subtitle = stringResource(R.string.normalization_summary),
        )
        withoutEffect?.takeIf { it.isNotEmpty() }?.let {
            SettingRow(stringResource(R.string.no_effect_title), { onOpen(Page.WithoutEffect) }, subtitle = soundNames(it).joinToString())
        }
        Section(R.string.settings_app)
        SettingRow(stringResource(R.string.appearance_title), { onOpen(Page.Appearance) }, subtitle = lookSummary(look))
        SettingRow(
            stringResource(R.string.devices_title),
            { onOpen(Page.Devices) },
            subtitle = devices?.takeIf { !it.loading && it.failure == null }?.rows?.size?.let { devicesSummary(it) },
        )
        SettingRow(stringResource(R.string.server_title), onAnotherServer, subtitle = server)
        SettingRow(stringResource(R.string.sign_out), model::signOut, opens = false)
    }
    SoundConflict(model, sound)
}

/** Another device has saved other sound settings than those that this one has changed in the meantime. */
@Composable
private fun SoundConflict(model: SettingsModel, sound: SoundSettings?) {
    if (sound?.conflict == null) return
    Question(
        stringResource(R.string.conflict_title),
        stringResource(R.string.conflict_text),
        accept = stringResource(R.string.conflict_keep),
        onAccept = model::keepSound,
        decline = stringResource(R.string.conflict_adopt),
        onDecline = model::adoptSound,
    )
}

@Composable
private fun equalizerSummary(sound: SoundSettings): String {
    if (!sound.isEqualizerOn) return stringResource(R.string.off)
    val curve = sound.preset?.let { stringResource(it.label) } ?: stringResource(R.string.equalizer_own)
    return stringResource(R.string.equalizer_on, curve)
}

@Composable
private fun lookSummary(look: Look): String =
    if (look.followsSystem) stringResource(R.string.appearance_follows) else stringResource((look.mood ?: Mood.Dark).label)

@Composable
private fun devicesSummary(count: Int): String =
    if (count == 0) stringResource(R.string.devices_none) else pluralStringResource(R.plurals.devices_summary, count, count)

@Composable
fun QualityLimitPage(model: SettingsModel, onBack: () -> Unit) {
    val limit by model.limit.collectAsStateWithLifecycle()
    SettingsFrame(stringResource(R.string.limit_title), onBack) {
        val now = limit ?: return@SettingsFrame
        Explanation(stringResource(R.string.limit_text))
        Problem(model.problem)
        SwitchRow(stringResource(R.string.limit_title), now.on, { model.changeLimit(on = it) })
        if (!now.on) return@SettingsFrame
        Section(R.string.limit_video)
        for (choice in now.videoChoices) RadioRow(choice.label, choice.value == now.video, { model.changeLimit(video = choice.value) })
        Section(R.string.limit_music)
        for (choice in now.musicChoices) RadioRow(choice.label, choice.value == now.music, { model.changeLimit(music = choice.value) })
    }
}

@Composable
fun EqualizerPage(model: SettingsModel, onAnotherServer: () -> Unit, onBack: () -> Unit) {
    val sound by model.sound.collectAsStateWithLifecycle()
    var wanted by rememberSaveable { mutableStateOf<Preset?>(null) }
    SettingsFrame(stringResource(R.string.equalizer_title), onBack) {
        val settings = sound
        if (settings == null || !settings.loaded) {
            return@SettingsFrame Unread(settings?.failure?.message, model::readSoundAgain, onAnotherServer)
        }
        Explanation(stringResource(R.string.equalizer_text))
        Problem(model.problem ?: settings.failure?.message)
        SwitchRow(stringResource(R.string.equalizer_title), settings.isEqualizerOn, model::switchEqualizer)
        Section(R.string.equalizer_curve)
        if (settings.preset == null) RadioRow(stringResource(R.string.equalizer_own), true, {})
        for (preset in Preset.entries) {
            val onChoose = { if (settings.preset == null) wanted = preset else model.choose(preset) }
            RadioRow(stringResource(preset.label), preset == settings.preset, onChoose)
        }
    }
    wanted?.let { preset ->
        Question(
            stringResource(R.string.equalizer_replace_title),
            stringResource(R.string.equalizer_replace_text, stringResource(preset.label)),
            accept = stringResource(R.string.equalizer_replace),
            onAccept = {
                model.choose(preset)
                wanted = null
            },
            decline = stringResource(R.string.not_now),
            onDecline = { wanted = null },
        )
    }
    SoundConflict(model, sound)
}

/** A page of settings that are being read, or cannot be. */
@Composable
private fun Unread(problem: String?, onRetry: () -> Unit, onAnotherServer: () -> Unit) {
    if (problem == null) return Skeleton(Modifier.padding(vertical = Space.Sm))
    ErrorState(
        problem,
        stringResource(R.string.try_again),
        onRetry,
        Modifier.fillMaxWidth().padding(top = Space.Xl3),
        otherAction = stringResource(R.string.another_server),
        onOtherAction = onAnotherServer,
    )
}

@Composable
fun WithoutEffectPage(model: SettingsModel, onBack: () -> Unit) {
    val settings by model.withoutEffect.collectAsStateWithLifecycle()
    SettingsFrame(stringResource(R.string.no_effect_title), onBack) {
        Explanation(stringResource(R.string.no_effect_text))
        for (name in soundNames(settings.orEmpty())) Text(name, TextRole.Body, Modifier.padding(Space.Sm, 12.dp))
    }
}

@Composable
fun AppearancePage(model: AppearanceModel, shown: Mood, onBack: () -> Unit) {
    val look = model.look
    SettingsFrame(stringResource(R.string.appearance_title), onBack) {
        Problem(model.problem)
        SwitchRow(
            stringResource(R.string.appearance_follow),
            look.followsSystem,
            model::followSystem,
            subtitle = stringResource(R.string.appearance_follow_text),
        )
        Section(R.string.appearance_theme)
        for (mood in Mood.entries) RadioRow(stringResource(mood.label), mood == shown, { model.choose(mood) })
        Section(R.string.appearance_accent)
        for (accent in Accent.entries) {
            RadioRow(stringResource(accent.label), accent == look.accent, { model.choose(accent) }, swatch = accent.color)
        }
    }
}

@Composable
fun DevicesPage(model: SettingsModel, onAnotherServer: () -> Unit, onBack: () -> Unit) {
    val devices by model.devices.collectAsStateWithLifecycle()
    var open by rememberSaveable { mutableStateOf<String?>(null) }
    val rows = devices?.rows.orEmpty()
    SettingsFrame(stringResource(R.string.devices_title), onBack) {
        Explanation(stringResource(R.string.devices_text))
        Problem(model.problem)
        when {
            rows.isNotEmpty() -> for (device in rows) SettingRow(device.deviceName, { open = device.chainId }, subtitle = lastUsed(device))
            devices == null || devices?.loading == true || devices?.failure != null ->
                Unread(devices?.failure?.message, model::readDevicesAgain, onAnotherServer)
            else -> EmptyState(stringResource(R.string.devices_none), Modifier.padding(vertical = Space.Sm))
        }
    }
    val device = rows.firstOrNull { it.chainId == open } ?: return
    Question(
        stringResource(R.string.devices_sign_out_title, device.deviceName),
        stringResource(R.string.devices_sign_out_text),
        accept = stringResource(R.string.sign_out),
        onAccept = {
            model.signOut(device)
            open = null
        },
        decline = stringResource(R.string.not_now),
        onDecline = { open = null },
    )
}

@Composable
private fun lastUsed(device: SignedInDevice): String {
    val locale = LocalConfiguration.current.locales[0]
    val date = try {
        device.lastUsedAt?.let(OffsetDateTime::parse)?.atZoneSameInstant(ZoneId.systemDefault())
            ?.format(DateTimeFormatter.ofLocalizedDate(FormatStyle.MEDIUM).withLocale(locale))
    } catch (_: DateTimeParseException) {
        null
    }
    val used = if (date == null) stringResource(R.string.devices_unused) else stringResource(R.string.devices_last_used, date)
    return listOf(device.clientName, used).filter { it.isNotEmpty() && it != device.deviceName }.joinToString(" · ")
}

/** What the app calls the sound settings that the client core names. */
@Composable
fun soundNames(settings: List<String>): List<String> = settings.map { name ->
    when (name) {
        "eq" -> stringResource(R.string.equalizer_title)
        "compressor" -> stringResource(R.string.sound_compressor)
        "stereo" -> stringResource(R.string.sound_stereo)
        "crossfeed" -> stringResource(R.string.sound_crossfeed)
        "loudness" -> stringResource(R.string.sound_loudness)
        "normalization" -> stringResource(R.string.normalization_title)
        "crossfade" -> stringResource(R.string.sound_crossfade)
        else -> name
    }
}

private val Mood.label
    @StringRes get() = when (this) {
        Mood.Dark -> R.string.mood_dark
        Mood.Warm -> R.string.mood_warm
        Mood.Cool -> R.string.mood_cool
        Mood.Balanced -> R.string.mood_balanced
    }

private val Accent.label
    @StringRes get() = when (this) {
        Accent.White -> R.string.accent_white
        Accent.Blue -> R.string.accent_blue
        Accent.Violet -> R.string.accent_violet
        Accent.Rose -> R.string.accent_rose
        Accent.Amber -> R.string.accent_amber
        Accent.Emerald -> R.string.accent_emerald
        Accent.Cyan -> R.string.accent_cyan
        Accent.Pink -> R.string.accent_pink
    }

private val Preset.label
    @StringRes get() = when (this) {
        Preset.Flat -> R.string.preset_flat
        Preset.Rock -> R.string.preset_rock
        Preset.Pop -> R.string.preset_pop
        Preset.Jazz -> R.string.preset_jazz
        Preset.Classical -> R.string.preset_classical
        Preset.Bass -> R.string.preset_bass
        Preset.Treble -> R.string.preset_treble
        Preset.Vocal -> R.string.preset_vocal
        Preset.Loudness -> R.string.preset_loudness
    }
