package app.baander.books

import java.io.IOException
import java.nio.ByteBuffer
import java.util.concurrent.CompletableFuture
import java.util.concurrent.ExecutionException
import java.util.concurrent.TimeUnit.MILLISECONDS
import java.util.concurrent.TimeUnit.SECONDS
import java.util.concurrent.TimeoutException
import kotlin.time.Duration.Companion.milliseconds
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/** Which pictures of a section may hold a thread of the browser view while their bytes do not come. */
class PictureLineTest {
    private val line = PictureLine(grace = 200.milliseconds)

    private inner class Picture(name: String, section: String = "2.xhtml") {
        val picture = SectionPicture(name, section)
        val file = ArrivingFile(isText = false, { line.patienceOf(it, picture) }, line::holds).also { file -> file.onClose { line.leave(file) } }
        val reading: CompletableFuture<Int> = CompletableFuture.supplyAsync { file.read(ByteArray(10)) }

        fun arrive() {
            file.take(ByteBuffer.wrap(byteArrayOf(1, 2, 3)))
            file.end(hasFailed = false) { line.leave(file) }
        }
        fun assertGivenUp() {
            assertTrue(assertThrows(ExecutionException::class.java) { reading.get(5, SECONDS) }.cause is IOException)
        }
    }

    /** Three that wait, begun one after the other. */
    private fun three(section: String = "2.xhtml") = List(3) { number -> Picture("$number.png", section).also { Thread.sleep(30) } }
    private fun answer(sections: Set<String>, vararg left: Picture) = PictureLine.Turn.Answer(sections, left.map { it.picture }.toSet())

    @Test
    fun threePicturesWaitForAsLongAsItTakesAndTheOthersMakeWay() {
        val patient = three()
        val others = List(4) { Picture("other $it.png") }
        others.forEach { it.assertGivenUp() }
        assertTrue(patient.none { it.reading.isDone })
        val turn = line.next()!!
        assertEquals(others.map { it.picture }.toSet(), turn.line.toSet())
        assertNull("One question at a time", line.next())
        line.settle(turn, answer = null)

        // Whoever comes now makes way at once, so that nobody waits behind them.
        val begun = System.nanoTime()
        Picture("late.png").assertGivenUp()
        assertTrue(System.nanoTime() - begun < 150_000_000)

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
            val rest = CompletableFuture.supplyAsync {
                one.reading.get(5, SECONDS)
                one.file.read()
            }
            one.file.end(hasFailed = false) { line.leave(one.file) }
            assertEquals(-1, rest.get(5, SECONDS))
        }
        val patient = three()
        Picture("other.png").assertGivenUp()
        assertTrue("There was room for each of them.", patient.none { it.reading.isDone })
        patient.first().arrive()
        assertEquals("And one of them has left.", 1, line.next()!!.asked.size)
    }

    @Test
    fun aPageIsNotCompleteBeforeItHasAskedForThoseInLine() {
        val patient = three()
        val others = List(5) { Picture("other $it.png").also(Picture::assertGivenUp) }
        for (one in patient) {
            one.arrive()
            assertEquals(3, one.reading.get(5, SECONDS))
        }
        assertEquals("Those before the last end at once.", -1, patient.first().file.read())
        val end = CompletableFuture.supplyAsync { patient.last().file.read() }
        assertThrows(TimeoutException::class.java) { end.get(60, MILLISECONDS) }

        val turn = line.next()!!
        assertEquals("Nobody waits, so all of them are asked for.", others.map { it.picture }.toSet(), turn.asked.toSet())
        line.settle(turn, answer(setOf("2.xhtml")))
        assertEquals(-1, end.get(60, MILLISECONDS))
    }

    /** Otherwise a section beside the one in sight would be complete without any of its pictures. */
    @Test
    fun everySectionWithPicturesInLineHasOneThatWaits() {
        val here = three()
        val beside = List(3) { Picture("$it.png", "3.xhtml").also { Thread.sleep(30) } }
        beside.drop(1).forEach { it.assertGivenUp() }
        val more = Picture("more.png").also { it.assertGivenUp() }
        assertFalse(beside.first().reading.isDone)

        beside.first().arrive()
        assertEquals(3, beside.first().reading.get(5, SECONDS))
        val turn = line.next()!!
        assertEquals("The next one of the same section", listOf(beside[1].picture), turn.asked)
        assertEquals(setOf(beside[2].picture, more.picture), turn.others.toSet())
        assertTrue(here.none { it.reading.isDone })
    }

    @Test
    fun thePageHasALittleTimeToAskForThoseInLine() {
        val patient = three()
        Picture("other.png").assertGivenUp()
        for (one in patient) one.arrive()
        patient.last().reading.get(5, SECONDS)
        assertEquals("It ends also when nobody answers.", -1, CompletableFuture.supplyAsync { patient.last().file.read() }.get(1, SECONDS))
    }

    @Test
    fun aPictureThatComesInTimeIsNeverGivenUp() {
        three()
        val other = Picture("other.png")
        Thread.sleep(50)
        other.arrive()
        assertEquals(3, other.reading.get(5, SECONDS))
        assertNull(line.next())
    }

    @Test
    fun onlyWhatThePageStillShowsIsWaitedFor() {
        val abandoned = three(section = "1.xhtml")
        val waiting = Picture("waiting.png")
        Thread.sleep(30)
        val wanted = Picture("other.png")
        val gone = Picture("gone.png")
        wanted.assertGivenUp()
        gone.assertGivenUp()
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
        val late = Picture("late.png")
        wanted.let { Picture("other.png") }.assertGivenUp()
        late.assertGivenUp()
        line.settle(next, answer(setOf("2.xhtml")))
        assertEquals(setOf(wanted.picture, late.picture), line.next()!!.line.toSet())
        assertFalse(patient.any { it.reading.isDone })
    }
}
