package app.baander.books

import java.io.IOException
import java.nio.ByteBuffer
import java.util.concurrent.CompletableFuture
import java.util.concurrent.CountDownLatch
import java.util.concurrent.ExecutionException
import java.util.concurrent.TimeUnit.MILLISECONDS
import java.util.concurrent.TimeUnit.SECONDS
import java.util.concurrent.TimeoutException
import kotlin.time.Duration.Companion.seconds
import kotlin.time.TestTimeSource
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/** Which pictures of a section may hold a thread of the browser view while their bytes do not come. */
class PictureLineTest {
    /** Stands still but for [pass], however slow the machine is. */
    private val time = TestTimeSource()
    private val line = PictureLine(GRACE, time)

    private inner class Picture(name: String, section: String = "2.xhtml") {
        val picture = SectionPicture(name, section)
        private val waits = CountDownLatch(1)
        val file = ArrivingFile(isText = false, { file -> line.patienceOf(file, picture).also { waits.countDown() } }, line::holds)
            .also { file -> file.onClose { line.leave(file) } }
        val reading: CompletableFuture<Int> = elsewhere { file.read(ByteArray(10)) }

        /** Its reader has come, so that the next one is behind it. */
        fun begun() = also { assertTrue(waits.await(5, SECONDS)) }
        fun arrive() {
            file.take(ByteBuffer.wrap(byteArrayOf(1, 2, 3)))
            file.end(hasFailed = false) { line.leave(file) }
        }
        fun assertGivenUp() {
            assertTrue(assertThrows(ExecutionException::class.java) { reading.get(5, SECONDS) }.cause is IOException)
        }
    }

    private fun three(section: String = "2.xhtml") = List(3) { Picture("$it.png", section).begun() }
    private fun pass() { time += GRACE }
    private fun answer(sections: Set<String>, vararg left: Picture) = PictureLine.Turn.Answer(sections, left.map { it.picture }.toSet())

    @Test
    fun threePicturesWaitForAsLongAsItTakesAndTheOthersMakeWay() {
        val patient = three()
        val others = List(4) { Picture("other $it.png").begun() }
        assertTrue("Everybody has a little time.", others.none { it.reading.isDone })
        pass()
        others.forEach { it.assertGivenUp() }
        assertTrue(patient.none { it.reading.isDone })
        val turn = line.next()!!
        assertEquals(others.map { it.picture }.toSet(), turn.line.toSet())
        assertNull("One question at a time", line.next())
        line.settle(turn, answer = null)

        // Whoever comes now makes way at once, so that nobody waits behind them.
        Picture("late.png").assertGivenUp()

        patient.first().arrive()
        assertEquals(3, patient.first().reading.get(5, SECONDS))
        assertEquals("As many as there is room for", 1, line.next()!!.asked.size)
    }

    /** The reader comes back for more just when the last bytes are there. */
    @Test
    fun aPictureThatHasEndedKeepsNoPlace() {
        repeat(300) {
            val one = Picture("$it.png")
            one.file.take(ByteBuffer.wrap(byteArrayOf(1)))
            val rest = elsewhere {
                one.reading.get(5, SECONDS)
                one.file.read()
            }
            one.file.end(hasFailed = false) { line.leave(one.file) }
            assertEquals(-1, rest.get(5, SECONDS))
        }
        val patient = three()
        pass()
        Picture("other.png").assertGivenUp()
        assertTrue("There was room for each of them.", patient.none { it.reading.isDone })
        patient.first().arrive()
        assertEquals("And one of them has left.", 1, line.next()!!.asked.size)
    }

    @Test
    fun aPageIsNotCompleteBeforeItHasAskedForThoseInLine() {
        val patient = three()
        pass()
        val others = List(5) { Picture("other $it.png").also(Picture::assertGivenUp) }
        for (one in patient) {
            one.arrive()
            assertEquals(3, one.reading.get(5, SECONDS))
        }
        assertEquals("Those before the last end at once.", -1, patient.first().file.read())
        val end = elsewhere { patient.last().file.read() }
        assertThrows(TimeoutException::class.java) { end.get(60, MILLISECONDS) }

        val turn = line.next()!!
        assertEquals("Nobody waits, so all of them are asked for.", others.map { it.picture }.toSet(), turn.asked.toSet())
        assertFalse("Nobody has come meanwhile.", line.settle(turn, answer(setOf("2.xhtml"))))
        assertEquals(-1, end.get(5, SECONDS))
    }

    /** Otherwise a section beside the one in sight would be complete without any of its pictures. */
    @Test
    fun everySectionWithPicturesInLineHasOneThatWaits() {
        val here = three()
        val beside = Picture("0.png", "3.xhtml").begun()
        pass()
        val (next, last, more) = listOf(Picture("1.png", "3.xhtml"), Picture("2.png", "3.xhtml"), Picture("more.png")).onEach { it.assertGivenUp() }
        assertFalse(beside.reading.isDone)

        beside.arrive()
        assertEquals(3, beside.reading.get(5, SECONDS))
        val turn = line.next()!!
        assertEquals("One of the same section", 1, turn.asked.size)
        assertTrue(turn.asked.single() in setOf(next.picture, last.picture))
        assertEquals(setOf(next.picture, last.picture, more.picture), turn.line.toSet())
        assertTrue(here.none { it.reading.isDone })
    }

    @Test
    fun thePageHasALittleTimeToAskForThoseInLine() {
        val patient = three()
        pass()
        Picture("other.png").assertGivenUp()
        for (one in patient) one.arrive()
        patient.last().reading.get(5, SECONDS)
        val end = elsewhere { patient.last().file.read() }
        assertThrows(TimeoutException::class.java) { end.get(60, MILLISECONDS) }
        pass()
        assertEquals("It ends also when nobody answers.", -1, end.get(5, SECONDS))
    }

    @Test
    fun aPictureThatComesInTimeIsNeverGivenUp() {
        three()
        val other = Picture("other.png").begun()
        other.arrive()
        assertEquals(3, other.reading.get(5, SECONDS))
        pass()
        assertNull(line.next())
    }

    @Test
    fun onlyWhatThePageStillShowsIsWaitedFor() {
        val abandoned = three(section = "1.xhtml")
        val waiting = Picture("waiting.png").begun()
        pass()
        val wanted = Picture("other.png")
        wanted.assertGivenUp()
        Picture("gone.png").assertGivenUp()
        var changes = 0
        line.onChange = { changes++ }
        line.settle(line.next()!!, answer(setOf("2.xhtml"), wanted))
        for (one in abandoned) assertEquals("Its thread is free.", -1, one.reading.get(5, SECONDS))
        assertEquals(3, changes)
        waiting.arrive()
        waiting.reading.get(5, SECONDS)
        val next = line.next()!!
        assertEquals(listOf(wanted.picture), next.asked)

        // The page has asked for it again, and it is given up again before the page can say so.
        val patient = three()
        pass()
        val late = Picture("late.png")
        Picture("other.png").assertGivenUp()
        late.assertGivenUp()
        assertTrue("The page has yet to mark those that have come meanwhile.", line.settle(next, answer(setOf("2.xhtml"))))
        assertEquals(setOf(wanted.picture, late.picture), line.next()!!.line.toSet())
        assertFalse(patient.any { it.reading.isDone })
    }

    private companion object {
        val GRACE = 1.seconds
    }
}
