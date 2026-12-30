package app.baander.playing

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.design.IconButton
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.RadioRow
import app.baander.design.Sheet
import app.baander.design.StepSlider
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.ToggleButton
import app.baander.design.clock
import app.baander.design.rememberStepChoice
import app.baander.library.Ways
import app.baander.library.rowPadding
import app.baander.playback.service.Playback
import java.math.BigDecimal
import java.math.RoundingMode
import kotlin.time.Duration.Companion.seconds

private val MostChosenRates = listOf(1.0, 1.25, 1.5, 1.75, 2.0)

private enum class Tool { Speed, Sleep }

/**
 * Speed, chapters and the sleep timer of a book or an episode, as the content of a row. Speed and the sleep timer open a
 * sheet, and [onChapters] shows or hides the list of chapters. [withValues] also writes the speed and the time that is left.
 */
@Composable
internal fun SpokenTools(playing: Playing, showsChapters: Boolean, onChapters: () -> Unit, withValues: Boolean = false) {
    val spoken = playing.spoken
    val sleep = spoken.sleep
    val rate = rateText(spoken.rate)
    val minutesLeft = sleep?.minutesLeft?.let { stringResource(R.string.minutes_short, it) }
    var open by rememberSaveable { mutableStateOf<Tool?>(null) }
    IconButton(
        Lucide.Gauge, stringResource(R.string.speed_of, rate), { open = Tool.Speed }, on = true.takeIf { spoken.rate != 1.0 }, value = rate.takeIf { withValues },
    )
    if (spoken.chapters.isNotEmpty()) IconButton(Lucide.TableOfContents, stringResource(R.string.chapters), onChapters, on = showsChapters)
    IconButton(Lucide.Moon, sleepText(sleep), { open = Tool.Sleep }, on = true.takeIf { sleep != null }, value = minutesLeft.takeIf { withValues })
    when (open) {
        Tool.Speed -> Sheet(stringResource(R.string.speed), { open = null }) { Speeds(spoken, playing::setRate) }
        Tool.Sleep -> Sheet(stringResource(R.string.sleep_timer), { open = null }) {
            SleepTimes(spoken) { choose ->
                open = null
                choose(playing)
            }
        }
        null -> Unit
    }
}

/** Leads to the page of the book or the episode that plays, with everything that is known of it. */
@Composable
internal fun ToPage(playback: Playback, ways: Ways) = if (playback.episode) {
    IconButton(Lucide.Podcast, stringResource(R.string.open_episode), { ways.open(Page.PodcastEpisode(playback.id)) })
} else {
    IconButton(Lucide.BookHeadphones, stringResource(R.string.open_audiobook), { ways.open(Page.Audiobook(playback.id)) })
}

@Composable
internal fun BackToMusic(playing: Playing) = IconButton(Lucide.ListMusic, stringResource(R.string.back_to_music), playing::returnToMusic)

/** "1.25×" */
internal fun rateText(rate: Double): String = BigDecimal(rate).setScale(2, RoundingMode.HALF_UP).stripTrailingZeros().toPlainString() + "×"

@Composable
private fun sleepText(sleep: Spoken.Sleep?): String {
    val left = sleep?.minutesLeft
    return when {
        sleep == null -> stringResource(R.string.sleep_timer)
        left == null -> stringResource(R.string.sleep_until_chapter_end)
        else -> pluralStringResource(R.plurals.sleep_minutes_left, left, left)
    }
}

@Composable
internal fun ColumnScope.Speeds(spoken: Spoken, onChoose: (Double) -> Unit) {
    val choice = rememberStepChoice(spoken.stepOf(spoken.rate), spoken.rateSteps) { onChoose(spoken.rateOf(it)) }
    val shown = rateText(spoken.rateOf(choice.shown))
    val step = spoken.stepOf(spoken.rate)
    Row(Modifier.fillMaxWidth().padding(end = 12.dp), Arrangement.spacedBy(4.dp), Alignment.CenterVertically) {
        IconButton(Lucide.Minus, stringResource(R.string.slower), { onChoose(spoken.rateOf(step - 1)) }, enabled = step > 1)
        StepSlider(choice, stringResource(R.string.speed), shown, Modifier.weight(1f))
        IconButton(Lucide.Plus, stringResource(R.string.faster), { onChoose(spoken.rateOf(step + 1)) }, enabled = step < spoken.rateSteps)
        Text(shown, TextRole.MonoSm)
    }
    FlowRow(Modifier.align(Alignment.CenterHorizontally).padding(top = 4.dp), Arrangement.spacedBy(4.dp), Arrangement.spacedBy(4.dp)) {
        for (rate in MostChosenRates) ToggleButton(rateText(rate), on = rate == spoken.rate, { onChoose(rate) })
    }
}

@Composable
private fun SleepTimes(spoken: Spoken, onChoose: (Playing.() -> Unit) -> Unit) = Column(Modifier.selectableGroup()) {
    val sleep = spoken.sleep
    RadioRow(stringResource(R.string.off), sleep == null, { onChoose(Playing::stayAwake) })
    for (minutes in spoken.sleepMinutes) {
        RadioRow(pluralStringResource(R.plurals.minutes, minutes, minutes), sleep?.minutes == minutes, { onChoose { sleepAfter(minutes) } })
    }
    if (spoken.chapters.isNotEmpty()) {
        RadioRow(stringResource(R.string.end_of_chapter), sleep != null && sleep.minutes == null, { onChoose(Playing::sleepAtChapterEnd) })
    }
}

/** The chapters of the book or the episode, each with the time at which it begins. A press plays from there. */
@Composable
internal fun ChapterList(playing: Playing) {
    val playback = playing.playback
    key(playback.id) {
        LazyColumn(Modifier.fillMaxSize(), rememberLazyListState(playback.chapterIndex), rowPadding) {
            itemsIndexed(playing.spoken.chapters) { index, chapter ->
                ListRow(chapter.name, { playing.playChapter(index) }, time = clock(chapter.start.seconds), isPlaying = index == playback.chapterIndex)
            }
        }
    }
}
