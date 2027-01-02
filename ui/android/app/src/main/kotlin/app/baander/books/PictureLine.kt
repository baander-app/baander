package app.baander.books

import app.baander.core.json
import java.io.Closeable
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds
import kotlin.time.TimeMark
import kotlin.time.TimeSource
import kotlinx.serialization.Serializable

/** A picture by its [address], and the address of the [section] that asks for it. Two sections can have the same one. */
@Serializable
internal data class SectionPicture(val address: String, val section: String)

/**
 * Keeps slow pictures from stopping the browser view. That reads every file on a few threads, as few as six, and asks for the
 * next section on the same ones. A picture whose bytes do not come holds a thread, and nothing takes it away.
 *
 * So only [PATIENT] pictures may wait for as long as it takes. When they all have for the time of [grace], every other one
 * without bytes is given up. It stands in line here until the page can [ask for it again][next].
 *
 * The engine lays a section out for the last time when it is complete, with nothing on its way any more. A section that has
 * pictures in line therefore always has one that waits, whatever the others have.
 */
internal class PictureLine(private val grace: Duration = 1.seconds, private val time: TimeSource = TimeSource.Monotonic) {
    private val patient = mutableMapOf<Closeable, SectionPicture>()
    private var full: TimeMark? = null
    private val line = LinkedHashSet<SectionPicture>()

    /** What the page is asked, until it has answered. */
    private var turn: Turn? = null

    /** The last picture that has waited for its section, while others of that stand in line. */
    private val last = mutableMapOf<String, Pair<Closeable, TimeMark>>()

    /** Runs on any thread when somebody has come into the line, or when there can be room for one of it. */
    var onChange = {}

    /** How long the [file] may still wait for bytes. With nothing left it is given up. */
    fun patienceOf(file: Closeable, picture: SectionPicture): Duration {
        synchronized(this) {
            if (file in patient) return Duration.INFINITE
            if (patient.size < PATIENT || !hasPatient(picture.section) && patient.size < MOST) {
                patient[file] = picture
                if (patient.size == PATIENT) full = time.markNow()
                return Duration.INFINITE
            }
            val left = grace - full!!.elapsedNow()
            if (left > Duration.ZERO) return left
            line += picture
        }
        onChange()
        return Duration.ZERO
    }

    /** All bytes of the [file] have come, or nobody wants them any more. */
    fun leave(file: Closeable) {
        synchronized(this) {
            val section = patient.remove(file)?.section ?: return@synchronized
            val isInLine = (line + turn?.line.orEmpty()).any { it.section == section }
            if (isInLine && !hasPatient(section)) last[section] = file to time.markNow()
        }
        onChange()
    }

    /** Whether the end of the [file] has to wait until the page has asked for the next one of its section, or could have. */
    fun holds(file: Closeable) = synchronized(this) { last.values.any { (held, since) -> held === file && since.elapsedNow() < grace } }

    /**
     * What the page is asked to do about the line, or null while nobody stands in it or it has yet to [answer][settle]. When no
     * picture waits for its bytes, all in line get another try. Those come out of it, since they can be back before the answer.
     */
    fun next(): Turn? = synchronized(this) {
        if (turn != null || line.isEmpty()) return null
        val first = line.groupBy { it.section }.filterKeys { !hasPatient(it) }.map { (_, pictures) -> pictures.first() }
        val room = if (patient.isEmpty()) line.size else maxOf(first.size, PATIENT - patient.size)
        val asked = (first + (line - first.toSet())).take(room)
        Turn(asked, (line - asked.toSet()).toList()).also {
            turn = it
            line.clear()
        }
    }

    /**
     * The page has done what this [turn] asks of it. What it does not show any more is not waited for either. Without an answer
     * everybody goes back to their places. Says whether others have come into the line meanwhile, which the page does not know of.
     */
    fun settle(turn: Turn, answer: Turn.Answer?): Boolean {
        val (abandoned, hasNew) = synchronized(this) {
            this.turn = null
            last.clear()
            val back = line.toList()
            line.clear()
            line += answer?.left ?: turn.line
            line += back
            val abandoned = if (answer == null) emptyList() else patient.filterValues { it.section !in answer.sections }.keys.toList()
            abandoned to back.isNotEmpty()
        }
        for (file in abandoned) file.close()
        return hasNew
    }

    private fun hasPatient(section: String) = patient.values.any { it.section == section }

    /** The page loads the pictures that are [asked] for, while the [others] stay in line. */
    class Turn(val asked: List<SectionPicture>, val others: List<SectionPicture>) {
        val line get() = asked + others

        /** The [sections] that the page has, and those of the others that are [left] for another turn. */
        @Serializable
        class Answer(val sections: Set<String>, val left: Set<SectionPicture>)

        /**
         * For the engine's page. A picture that has failed is loaded again when its address is set, whatever that was before. Until
         * then it has the mark by which the engine takes it for one on its way.
         */
        val script get() = """
            ((asked, others) => {
              const frames = [...document.querySelectorAll('iframe')]
              const addressOf = one => one.src ?? new URL(one.href.baseVal, one.baseURI).href
              const placesOf = ({ address, section }) => frames.filter(frame => frame.src === section)
                .flatMap(frame => [...frame.contentDocument?.querySelectorAll('img, image') ?? []]).filter(one => addressOf(one) === address)
              for (const picture of asked) for (const one of placesOf(picture)) {
                one.removeAttribute('$WAITING')
                one.setAttribute(one.src === undefined ? 'href' : 'src', picture.address)
              }
              const left = others.filter(picture => {
                const places = placesOf(picture)
                for (const one of places) one.setAttribute('$WAITING', '')
                return places.length > 0
              })
              return { sections: frames.map(frame => frame.src), left }
            })(${json.encodeToString(asked)}, ${json.encodeToString(others)})
        """.trimIndent()
    }

    private companion object {
        /** What the engine looks for on a picture that stands in line. */
        const val WAITING = "data-baander-waiting"

        /** The sections in sight and beside them, their styles and fonts have the other threads. */
        const val PATIENT = 3

        /** With one for each of the two sections beside the first. */
        const val MOST = PATIENT + 2
    }
}
